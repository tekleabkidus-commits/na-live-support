<?php

declare(strict_types=1);

namespace App\Jobs\Tickets;

use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Domain\Routing\Rg\Diversion;
use App\Domain\Routing\Rg\RgFinality;
use App\Domain\Tickets\Assignment\AlreadyClaimed;
use App\Domain\Tickets\Assignment\AssigneeOutOfScope;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\SequenceContention;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Priority\ChangePriority;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Domain\Tickets\Spam\SpamTicket;
use App\Domain\Tickets\Storage\TicketScope;
use App\Domain\Tickets\Tags\TicketTags;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Domain\Tickets\Transitions\IllegalTransition;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Domain\Tickets\Transitions\TransitionNotPermitted;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Domain\Tickets\Transitions\TransitionResult;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantAware;
use Closure;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * FR-25's executor: the queued batch, on the automation family (T-06), each item an
 * INDIVIDUALLY validated operation.
 *
 * SEC-04 IS STRUCTURAL HERE: this job holds NO verdicts. Every item calls the
 * OWNING operation (AssignTicket, TransferTicket, TicketTags, ChangePriority,
 * ResolveTicket, the transition service, SpamTicket), and each of those asks the
 * live CapabilityMapProvider at call time — so "no batch-level privilege averaging"
 * is not a discipline this loop maintains but a property it cannot break: there is
 * no cached verdict to average WITH. EC-12 falls out of the same shape: a permission
 * revoked mid-batch is simply absent when the next item asks.
 *
 * TWO QUESTIONS ARE ASKED HERE, live and per item, because no single operation owns them:
 * is the ticket still inside the requester's scope (Doc 03 FR-03 — the single ticket doors
 * ask it before they call the operation), and would this take a ticket out of the
 * gambling-help queue (Doc 11 BR-02: no "manual bulk action" may; RgFinality decides). The
 * second is asked last, and a refused assign or transfer gives a person who may not know about
 * the flag one reason for every cause, so the reasons do not point at that queue (Doc 08 BR-03).
 *
 * PER-ITEM PARTIAL SUCCESS: each operation runs in its own transaction; a failed
 * item records its stable refusal code (C-04's enum values where one exists) and the
 * loop continues. Re-driving a crashed job resumes at the pending items — completed
 * rows are skipped, which is C-09's idempotency for a batch.
 *
 * PROGRESS is per item over Reverb user.{requester} (T-06/NFR-04), through Doc 04's
 * one door (RealtimePusher — v:1, size ceiling, tenant fence all apply). The batch
 * ends with ONE ticket.bulk_completed {ok, failed[]} (FR-25; name per A-8(ii)) and
 * SEC-03's bulk-summary audit entry referencing the job row.
 *
 * PER-TENANT CONCURRENCY (T-06): WithoutOverlapping keyed on the tenant serializes
 * batches within a tenant (cap = 1 — the smallest honest reading of "per-tenant
 * concurrency caps"; raising it is a tuning decision, not a semantic one) while
 * other tenants' batches proceed — one tenant's 200-item storm cannot monopolise
 * the family's workers.
 */
final class TicketBulkJob implements ShouldQueue
{
    use Queueable, TenantAware {
        middleware as tenantMiddleware;
    }

    public int $tries = 3;

    public function __construct(public readonly string $bulkJobId)
    {
        $this->captureTenant();
        $this->onQueue('automation');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            ...$this->tenantMiddleware(),
            (new WithoutOverlapping('t:'.($this->tenantId ?? 'unbound').':bulk'))->releaseAfter(30),
        ];
    }

    public function handle(
        AssignTicket $assign,
        TransferTicket $transfer,
        TicketTags $tags,
        ChangePriority $priority,
        ResolveTicket $resolve,
        TicketTransitionService $transitions,
        SpamTicket $spam,
        RealtimePusher $realtime,
        EventPublisher $events,
        AuditLogger $audit,
        MoveGuard $guard,
        TicketScope $scope,
        RgFinality $finality,
        CapabilityMapProvider $verdicts,
    ): void {
        /** @var object{id: string, requested_by: string, action: string, params: string|null, total: int, status: string}|null $job */
        $job = DB::table('ticket_bulk_jobs')->where('id', $this->bulkJobId)->first();

        if ($job === null || $job->status === 'completed') {
            // C-09 for the batch itself: a re-delivered job whose batch already
            // finished must not re-run items OR re-publish the summary.
            return;
        }

        /** @var User $actor */
        $actor = User::query()->findOrFail($job->requested_by);

        /** @var array<string, mixed> $params */
        $params = $job->params !== null ? json_decode($job->params, true, 512, JSON_THROW_ON_ERROR) : [];

        $store = app(\App\Domain\Tickets\Bulk\BulkJobStore::class);
        $store->markRunning($job->id);

        // Re-drive resumes at the pending rows (C-09): completed items are history.
        /** @var list<object{id: string, ticket_id: string, position: int}> $items */
        $items = DB::table('ticket_bulk_job_items')
            ->where('bulk_job_id', $job->id)
            ->where('status', 'pending')
            ->orderBy('position')
            ->get()
            ->all();

        $ok = (int) DB::table('ticket_bulk_job_items')->where('bulk_job_id', $job->id)->where('status', 'ok')->count();

        $cancelled = false;

        foreach ($items as $item) {
            // C15's Stop, observed LIVE before each item — the same
            // at-execution posture the permission checks carry (SEC-04): a
            // cancel latched between two items stops before the next one
            // runs. The items that never ran finish failed('cancelled') so
            // the drawer names what happened on every row.
            if (DB::table('ticket_bulk_jobs')->where('id', $job->id)->value('cancel_requested_at') !== null) {
                $cancelled = true;
                break;
            }

            try {
                /** @var Ticket $ticket */
                $ticket = Ticket::query()->findOrFail($item->ticket_id);

                if (! $scope->visible($actor, $ticket->identifier())) {
                    throw new TransitionRefused('target_out_of_scope', 'the ticket left the requester\'s scope before this item ran (Doc 03 FR-03).');
                }

                // THE LIVE CHECK IS INSIDE EACH CALL (SEC-04/EC-12) — see the class
                // docblock. This match holds routing only, never judgement.
                match ($job->action) {
                    // Doc 11 BR-02: a group action names its OWN move — the single reassign's exception does not reach it.
                    // The door asks the guard before it writes; unlessRg() stays as the second look after the move.
                    'assign' => $this->unlessRg($ticket, $finality, fn (): Ticket => $assign->assign($ticket, $this->userParam($params, 'assignee_id'), $actor, move: Move::BulkAssign)),
                    'transfer' => $this->unlessRg($ticket, $finality, fn (): Ticket => $transfer->transfer($ticket, $this->stringParam($params, 'department_id'), $actor, move: Move::BulkTransfer)),
                    'tag' => $tags->add($ticket, $this->listParam($params, 'tags'), $actor),
                    'priority' => $priority->change($ticket, $this->stringParam($params, 'priority'), $actor),
                    // Doc 11 BR-02 (interim ruling): the guard decides whether a group action may end this ticket.
                    'resolve' => $this->guardAnswersLast($guard, $ticket, $actor, fn (): TransitionResult => $resolve->resolve($ticket, $actor, isset($params['note']) && is_string($params['note']) ? $params['note'] : null)),
                    'close' => $this->guardAnswersLast($guard, $ticket, $actor, fn (): TransitionResult => $transitions->transition($ticket, TicketStatus::Closed, TransitionContext::staff($actor))),
                    'spam' => $spam->mark($ticket, $actor, $this->stringParam($params, 'reason')),
                    default => throw new InvalidArgumentException(sprintf('unknown bulk action "%s"', $job->action)),
                };

                $reason = null;
            } catch (TransitionRefused $e) {
                $reason = $e->refusalCode;
            } catch (IllegalTransition) {
                $reason = 'illegal_transition';
            } catch (TransitionNotPermitted) {
                $reason = 'transition_not_permitted';
            } catch (AlreadyClaimed) {
                $reason = 'already_claimed';
            } catch (AssigneeOutOfScope) {
                $reason = 'assignee_out_of_scope';
            } catch (SequenceContention) {
                $reason = 'sequence_contention';
            } catch (DomainException|InvalidArgumentException) {
                $reason = 'operation_refused';
            } catch (Throwable $e) {
                // An unexpected failure is still ONE item's failure (per-item partial
                // success, FR-25) — logged loudly, never re-thrown into the batch.
                Log::error('bulk item failed unexpectedly', [
                    'bulk_job_id' => $job->id,
                    'ticket_id' => $item->ticket_id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
                $reason = 'error';
            }

            // Doc 08 BR-03: only a person who may know about the flag reads WHY a move was refused.
            // Everybody else reads one reason, whatever the cause.
            if ($reason !== null && in_array($job->action, ['assign', 'transfer'], true)
                && ! $verdicts->verdictFor($actor, 'customers.rg_flag.view')->allowed) {
                $reason = 'group_not_changed';
            }
            $this->finishItem($item->id, $reason === null ? 'ok' : 'failed', $reason);
            $ok += $reason === null ? 1 : 0;

            // NFR-04: per-item progress, over the requester's own channel.
            $realtime->toUser($job->requested_by, 'bulk.progress', [
                'tenant_id' => $this->tenantId,
                'bulk_job_id' => $job->id,
                'position' => $item->position,
                'total' => $job->total,
                'ticket_id' => $item->ticket_id,
                'result' => $reason === null ? 'ok' : 'failed',
                'reason' => $reason,
            ]);
        }

        // ONE ACT (Doc 01 T-03): the finished batch, its event and its audit entry commit together.
        // Until they do the batch is not completed, so a retry comes back here with no items left.
        DB::transaction(function () use ($store, $events, $audit, $job, $ok, $cancelled): void {
            if ($cancelled) {
                $store->failPending($job->id, 'cancelled');
            }

            $store->markCompleted($job->id);

            // Failures recorded by EARLIER attempts of a re-driven job belong in the
            // summary too — the event describes the batch, not this process run.
            /** @var list<object{ticket_id: string, failure_reason: string|null}> $allFailed */
            $allFailed = DB::table('ticket_bulk_job_items')
                ->where('bulk_job_id', $job->id)
                ->where('status', 'failed')
                ->orderBy('position')
                ->get(['ticket_id', 'failure_reason'])
                ->all();

            $failedPayload = array_map(
                static fn (object $row): array => ['ticket_id' => $row->ticket_id, 'reason' => $row->failure_reason],
                $allFailed,
            );

            $events->publish('ticket.bulk_completed', [
                'tenant_id' => $this->tenantId,
                'bulk_job_id' => $job->id,
                'action' => $job->action,
                'ok' => $ok,
                'failed' => $failedPayload,
                'requested_by' => $job->requested_by,
            ]);

            // SEC-03: "bulk summaries always audited."
            $audit->record(
                actionKey: 'ticket.bulk_completed',
                entity: 'ticket_bulk_job',
                entityId: $job->id,
                actorType: AuditActor::Staff,
                payload: [
                    'bulk_job_id' => $job->id,
                    'action' => $job->action,
                    'ok' => $ok,
                    'failed_count' => count($failedPayload),
                ],
                actorId: $job->requested_by,
            );
        });
    }

    /**
     * The guard is asked before anything is written and answers LAST: the act's own refusals (permission,
     * "is this status change allowed") come first and read the same for every ticket (Doc 08 BR-03). A guard
     * refusal undoes the act — one transaction.
     *
     * @param  Closure(): TransitionResult  $end
     */
    private function guardAnswersLast(MoveGuard $guard, Ticket $ticket, User $actor, Closure $end): TransitionResult
    {
        $refusal = null;
        try {
            $guard->permit($ticket, Move::BulkEnd, $actor);
        } catch (TicketNotActionable $refused) {
            $refusal = $refused;
        }

        return DB::transaction(function () use ($end, $refusal): TransitionResult {
            $result = $end();
            if ($refusal !== null && $result->changed) {   // a same-state call ends nothing (Doc 06 EC-07): nothing to refuse
                throw $refusal;
            }

            return $result;
        });
    }

    /**
     * The move, then the question, in one transaction: the refusal undoes the move. Asked last, it is
     * reached only where an ordinary ticket would have moved, so it answers no earlier than any other cause.
     *
     * @param  Closure(): Ticket  $move
     */
    private function unlessRg(Ticket $ticket, RgFinality $finality, Closure $move): Ticket
    {
        return DB::transaction(function () use ($ticket, $finality, $move): Ticket {
            $moved = $move();
            $inRgQueue = DB::table('tickets')->join('queues', 'queues.id', '=', 'tickets.queue_id')
                ->where('tickets.id', $ticket->identifier())->where('queues.is_rg', true)->exists();
            if (! $finality->mayDivert($inRgQueue, Diversion::BulkManual)) {
                throw new DomainException('a group action cannot move this ticket (Doc 11 BR-02).');
            }

            return $moved;
        });
    }

    private function finishItem(string $itemId, string $status, ?string $reason): void
    {
        // Bulk-state writes live in BulkJobStore — the NFR-03 constraint: a file
        // holding Ticket context must not also assign a status key, ANY table's.
        app(\App\Domain\Tickets\Bulk\BulkJobStore::class)->finishItem($itemId, $status, $reason);
    }

    /** @param array<string, mixed> $params */
    private function stringParam(array $params, string $key): string
    {
        $value = $params[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('bulk action requires params.%s', $key));
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private function listParam(array $params, string $key): array
    {
        $value = $params[$key] ?? null;

        if (! is_array($value) || $value === []) {
            throw new InvalidArgumentException(sprintf('bulk action requires a non-empty params.%s', $key));
        }

        return array_values(array_map(static function (mixed $v) use ($key): string {
            if (! is_string($v) || trim($v) === '') {
                throw new InvalidArgumentException(sprintf('params.%s must be a list of non-empty strings', $key));
            }

            return $v;
        }, $value));
    }

    /** @param array<string, mixed> $params */
    private function userParam(array $params, string $key): User
    {
        /** @var User $user */
        $user = User::query()->findOrFail($this->stringParam($params, $key));

        return $user;
    }
}
