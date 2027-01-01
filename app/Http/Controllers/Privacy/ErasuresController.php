<?php

declare(strict_types=1);

namespace App\Http\Controllers\Privacy;

use App\Domain\Audit\Holds\HoldMatcher;
use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Privacy\Erasure\BackupExpiry;
use App\Domain\Privacy\Erasure\ErasurePlanner;
use App\Domain\Privacy\Erasure\ErasureReport;
use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Http\Controllers\Customers\Concerns\ResolvesCustomer;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Documents\PdfDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Doc 17 FR-15, FR-16: erasure requests. Every door needs customers.delete, and a customer
 * outside the caller's scope is not there (C-10).
 *
 * @phpstan-import-type Row from ErasureRequests
 * @phpstan-import-type Report from ErasureReport
 */
final class ErasuresController
{
    use ResolvesCustomer;

    public function __construct(private readonly ErasureRequests $requests, private readonly ErasurePlanner $planner, private readonly ScopedCustomer $customers) {}

    public function index(Request $request): JsonResponse
    {
        /** @var array{state?: string, cursor?: string} $input */
        $input = $request->validate(['state' => ['in:open,closed'], 'cursor' => ['uuid']]);
        $user = $this->user($request);
        $open = ($input['state'] ?? 'open') === 'open';
        /** @var list<Row> $rows */
        $rows = $this->customers->narrow(DB::table('erasure_requests'), $user, 'erasure_requests.customer_id')->whereIn('status', ErasureRequests::OPEN, not: ! $open)
            ->when(isset($input['cursor']), static fn ($q) => $q->where('id', '<', $input['cursor'] ?? ''))->orderByDesc('id')->limit(26)->get($this->requests->columns())->all();

        return new JsonResponse([
            'items' => array_map(fn (object $row): array => $this->summary($row, $user), array_slice($rows, 0, 25)),
            'next' => count($rows) > 25 ? $rows[24]->id : null,
        ]);
    }

    /** What can be chosen when a request is made: the customer's conversations and what stands in the way already. */
    public function subject(string $customerId): JsonResponse
    {
        $customer = $this->customer($customerId);
        $family = $this->planner->family($customer->identifier());
        $conversations = DB::table('conversations AS c')->whereIn('c.customer_id', $family['members'])->orderByDesc('c.last_customer_message_at')->limit(200)
            ->get(['c.id', 'c.channel', DB::raw('(SELECT count(*) FROM messages m WHERE m.conversation_id = c.id) AS messages'), DB::raw("to_char(c.last_customer_message_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last_at"),
                DB::raw("(SELECT string_agg('#' || t.number, ', ' ORDER BY t.number) FROM tickets t WHERE t.conversation_id = c.id) AS tickets")]);

        return new JsonResponse([
            'id' => $customer->identifier(), 'name' => $customer->getAttribute('display_name'), 'state' => ErasureRequests::stateOf($customer->identifier()),
            'open_request' => DB::table('erasure_requests')->where('customer_id', $customer->identifier())->whereIn('status', ErasureRequests::OPEN)->first(['id', 'reference']),
            'conversations' => $conversations,
        ]);
    }

    public function people(Request $request, CustomerPicker $picker): JsonResponse
    {
        return $picker->answer($request, $this->user($request));
    }

    public function show(Request $request, string $id, ErasureReport $reports, BackupExpiry $backups): JsonResponse
    {
        $user = $this->user($request);
        $row = $this->visible($user, $id);
        $answer = $this->summary($row, $user) + ['notes' => $row->notes, 'decision_note' => $row->decision_note];
        $answer['hold_decision'] = self::decision($row);
        /** @var list<object{stage: string, status: string, before_counts: string|null, erased: int, error_reference: string|null}> $stages */
        $stages = DB::table('erasure_stages')->where('erasure_request_id', $id)->orderBy('position')->get(['stage', 'status', 'before_counts', 'erased', 'error_reference'])->all();
        $answer['stages'] = array_map(static fn (object $s): array => ['before' => $s->before_counts === null ? null : array_sum((array) json_decode($s->before_counts, true)), 'stage' => $s->stage, 'status' => $s->status, 'erased' => $s->erased, 'reference' => $s->error_reference], $stages);
        $answer['backups'] = ['days' => $backups->days(), 'by' => $backups->fullyExpiredBy(CarbonImmutable::now('UTC'))->toDateString()];
        if ($row->status === 'requested' || $row->status === 'failed') {
            $answer['review'] = $this->live($row);
        } elseif ($row->review !== null) {
            $answer['review'] = json_decode($row->review, true);
        }
        $answer['rest'] = $row->status === 'completed' ? $this->rest($id) : null;
        if ($row->report !== null) {
            /** @var Report $report */
            $report = json_decode($row->report, true);
            $answer['report'] = $reports->withEntries($id, $report);
        }

        return new JsonResponse($answer);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var array{customer_id: string, source: string, scope: string, notes: string, conversations?: list<string>} $input */
        $input = $request->validate([
            'customer_id' => ['required', 'uuid'], 'source' => ['required', 'in:customer_request,regulator,operator_policy'], 'scope' => ['required', 'in:full,conversations'],
            'notes' => ['required', 'string', 'min:5', 'max:2000'], 'conversations' => ['required_if:scope,conversations', 'array', 'min:1', 'max:500'], 'conversations.*' => ['uuid'],
        ]);
        $customer = $this->customers->find($this->user($request), $input['customer_id']);

        return new JsonResponse($this->requests->create($this->user($request), $customer->identifier(), $input), 201);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $this->visible($this->user($request), $id);
        /** @var array{merged_scope?: string, retained?: array<string, string>, hold_decision?: string, hold_note?: string} $input */
        $input = $request->validate([
            'merged_scope' => ['in:record_only,whole_family'], 'retained' => ['array', 'max:20'], 'retained.*' => ['required', 'string', 'min:5', 'max:1000'],
            'hold_decision' => ['in:keep_held,wait'], 'hold_note' => ['required_with:hold_decision', 'string', 'min:10', 'max:2000'],
        ]);
        $this->requests->review($this->user($request), $id, $input);

        return new JsonResponse(['saved' => true]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $this->visible($this->user($request), $id);
        /** @var array{reference: string, note?: string|null, review: string} $input */
        $input = $request->validate(['reference' => ['required', 'string', 'in:'.$this->requests->find($id)->reference], 'note' => ['nullable', 'string', 'max:2000'], 'review' => ['required', 'string', 'size:64']], ['reference.in' => __('privacy.error.reference')]);
        $this->requests->approve($this->user($request), $id, $input['note'] ?? null, $input['review']);

        return new JsonResponse(['status' => 'approved'], 202);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $this->visible($this->user($request), $id);
        $this->requests->reject($this->user($request), $id, $this->reason($request));

        return new JsonResponse(['status' => 'rejected']);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $this->visible($this->user($request), $id);
        $this->requests->cancel($this->user($request), $id, $this->reason($request));

        return new JsonResponse(['status' => 'canceled']);
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        $this->visible($this->user($request), $id);
        $this->requests->retry($this->user($request), $id);

        return new JsonResponse(['status' => 'running'], 202);
    }

    /** The document for the customer or the regulator (FR-15). */
    public function report(Request $request, string $id, ErasureReport $reports, AuditLogger $audit): Response
    {
        $user = $this->user($request);
        $row = $this->visible($user, $id);
        if ($row->report === null) {
            throw new ModelNotFoundException;
        }
        /** @var array{format?: string, annex?: string} $input */
        $input = $request->validate(['format' => ['in:pdf,html,json'], 'annex' => ['in:0,1']]);
        $format = $input['format'] ?? 'pdf';
        /** @var Report $stored */
        $stored = json_decode($row->report, true);
        $report = $reports->withEntries($id, $stored);
        $audit->record('erasure.report_downloaded', 'erasure_request', $id, AuditActor::Staff, ['reference' => $row->reference, 'format' => $format], actorId: $user->identifier());
        $annex = ($input['annex'] ?? '1') === '1';
        [$body, $type] = match ($format) {
            'json' => [json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), 'application/json'],
            'html' => [$reports->html($report, $annex), 'text/html; charset=UTF-8'],
            default => [PdfDocument::fromHtml($reports->html($report, $annex)), 'application/pdf'],
        };

        return new Response($body, 200, ['Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$row->reference}.{$format}\"", 'Cache-Control' => 'no-store']);
    }

    /**
     * What an erasure left out for a legal hold, and whether it can go now (EC-05): the picker does
     * not find an erased customer any more, so the finished request is where the rest is asked for.
     *
     * @return array{conversations: int, held: int}|null
     */
    private function rest(string $id): ?array
    {
        /** @var object{customer_id: string, held: string}|null $row */
        $row = DB::table('erasure_requests')->where('id', $id)->where('scope', 'full')->first(['customer_id', DB::raw("coalesce(plan->'held', '[]')::text AS held")]);
        /** @var list<string> $ids */
        $ids = $row === null ? [] : json_decode($row->held, true);
        if ($ids === [] || DB::table('erasure_requests')->where('customer_id', $row?->customer_id)->whereIn('status', ErasureRequests::OPEN)->exists()) {
            return null;
        }
        /** @var object{conversations: int, held: int} $counts */
        $counts = DB::selectOne('SELECT count(*) AS conversations, count(*) FILTER (WHERE '.HoldMatcher::conversation('c').') AS held FROM conversations c
            WHERE c.id = ANY(?::uuid[]) AND EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id UNION ALL SELECT 1 FROM legal_hold_messages k WHERE k.conversation_id = c.id)', ['{'.implode(',', $ids).'}']);

        return $counts->conversations === 0 ? null : ['conversations' => $counts->conversations, 'held' => $counts->held];
    }

    /**
     * @param  Row  $row
     * @return array<string, mixed>
     */
    private function live(object $row): array
    {
        $plan = $this->planner->plan($row);
        $family = $this->planner->family($row->customer_id);
        $holds = $this->planner->holds($plan);

        return [
            'digest' => $this->planner->digest($row, $plan),
            'counts' => $this->planner->counts($plan), 'kept' => $this->planner->kept($plan, $row->retained), 'open_tickets' => $this->planner->openTickets($plan),
            'holds' => $holds, 'undecided' => count(ErasurePlanner::undecided($holds, $row->hold_decision)), 'profiles' => count($plan['customers']), 'conversations' => count($plan['conversations']),
            'needs_merged_scope' => $this->requests->needsMergedScope($row), 'can_choose_merged' => $row->scope === 'full' && $family['survivor'] !== $row->customer_id, 'family' => count($family['members']),
        ];
    }

    /**
     * @param  Row  $row
     * @return array<string, mixed>
     */
    private function summary(object $row, User $viewer): array
    {
        /** @var object{display_name: string|null, erased_at: string|null}|null $customer */
        $customer = DB::table('customers')->where('id', $row->customer_id)->first(['display_name', 'erased_at']);

        return [
            'id' => $row->id, 'reference' => $row->reference, 'customer' => ['id' => $row->customer_id, 'name' => $customer?->display_name, 'code' => 'C-'.strtoupper(substr($row->customer_id, -8)), 'erased' => $customer?->erased_at !== null],
            'source' => $row->source, 'scope' => $row->scope, 'merged_scope' => $row->merged_scope, 'status' => $row->status,
            'requested_by' => $row->requested_by_label, 'requested_at' => $row->requested_at, 'mine' => $row->requested_by === $viewer->identifier(),
            'decided_by' => $row->decided_by_label, 'decided_at' => $row->decided_at, 'canceled_at' => $row->canceled_at, 'completed_at' => $row->completed_at,
        ];
    }

    /**
     * @param  Row  $row
     * @return array<string, mixed>|null without the addresses that a hold keeps
     */
    private static function decision(object $row): ?array
    {
        if ($row->hold_decision === null) {
            return null;
        }
        /** @var array<string, mixed> $decision */
        $decision = json_decode($row->hold_decision, true);

        return array_diff_key($decision, ['addresses' => true, 'by' => true]);
    }

    /** @return Row */
    private function visible(User $user, string $id): object
    {
        $row = $this->requests->find($id);
        if (! $this->customers->visible($user, $row->customer_id)) {
            throw new ModelNotFoundException;
        }

        return $row;
    }

    private function reason(Request $request): string
    {
        /** @var array{reason: string} $input */
        $input = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);

        return $input['reason'];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
