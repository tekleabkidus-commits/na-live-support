<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\RoutingDecisionRecord;
use App\Domain\Routing\Reopen\CourtesyHold;
use App\Domain\Routing\Rescue\HeartbeatRescue;
use App\Domain\Routing\Rescue\RescueTimers;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Jobs\Routing\AvailabilityConsumer;
use App\Jobs\Routing\RescueConsumer;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Doc 01 T-03 + Doc 11 FR-12/FR-17/FS-02/FS-04 — ROUTING ON A REAL WORKER
|--------------------------------------------------------------------------
| A queue worker has NO surrounding transaction. The rest of the suite runs inside the
| harness transaction, which hides a publish() that relies on one. Every case here commits
| its fixtures first and asserts transactionLevel() === 0 before the job runs, and runs the
| job through its own middleware (dispatchSync), as a worker does.
*/

/** @return array{tenant: string, payments: string, queue: string, general: string, admin: User, agent: User} */
function workerRoutingScene(): array
{
    $tenantId = createTenant()->identifier();
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $queue = (string) DB::table('departments')->where('id', $payments)->value('default_queue_id');
    $admin = ticketActor(['org.queues.manage', 'tickets.view', 'tickets.assign', 'tickets.status.change'], 'Fixture Worker Admin');
    $agent = ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Worker Agent');
    app(QueueWriter::class)->addMember($queue, $agent->identifier(), $admin->identifier());

    return [
        'tenant' => $tenantId, 'payments' => $payments, 'queue' => $queue,
        'general' => (string) DB::table('departments')->where('slug', 'general')->value('default_queue_id'),
        'admin' => $admin, 'agent' => $agent,
    ];
}

function workerRoutingTicket(?string $departmentId = null): Ticket
{
    [, $conversation] = conversationFixture();

    return app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $departmentId));
}

/** Commit the fixtures, run the work with no transaction open, and clean up whatever happens. */
function onRealWorker(string $tenantId, callable $work): void
{
    try {
        commitFixtures();
        expect(DB::transactionLevel())->toBe(0, 'a transaction is open — this would not be a worker');
        $work();
        expect(DB::transactionLevel())->toBe(0, 'the work left a transaction open');
    } finally {
        cleanupTenants([$tenantId]);
    }
}

/** @return list<array<string, mixed>> */
function outboxPayloads(string $name): array
{
    return array_values(DB::table('outbox')->where('name', $name)->orderBy('id')->pluck('payload')
        ->map(static fn ($p): array => (array) json_decode((string) $p, true))->all());
}

function parkedAudits(): int
{
    return DB::table('audit_log')->where('action_key', 'routing.engine_error_parked')->count();
}

it('created, nobody online: one `waiting` row and ONE ticket.routed naming it; nothing is parked', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket();
    $eventId = relayOutboxRow('ticket.created');

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        TicketCreatedRouter::dispatchSync($eventId);

        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->outcome)->toBe('waiting');
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1, 'ticket.routed did not reach the outbox exactly once')
            ->and($routed[0]['record_id'])->toBe($rows[0]->id)
            ->and($routed[0]['queue_id'])->toBe($s['general'])
            ->and($routed[0]['assigned_to'])->toBeNull();
        expect(parkedAudits())->toBe(0, 'a healthy routing was audited as an engine error');
    });
});

it('assigned: one `assigned` row, ONE ticket.routed, the waiting set empty (FS-02) — and the ticket STAYS in the queue it was routed to', function () {
    $s = workerRoutingScene();
    app(AgentStatus::class)->set($s['agent'], 'online');
    $ticket = workerRoutingTicket($s['payments']);
    $eventId = relayOutboxRow('ticket.created');

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        TicketCreatedRouter::dispatchSync($eventId);

        $row = DB::table('tickets')->where('id', $ticket->identifier())->first(['assignee_id', 'queue_id']);
        expect($row->assignee_id)->toBe($s['agent']->identifier())
            ->and($row->queue_id)->toBe($s['queue'], 'an assigned ticket was moved to the default queue as if the engine had failed');
        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->outcome)->toBe('assigned');
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1)
            ->and($routed[0]['record_id'])->toBe($rows[0]->id)
            ->and($routed[0]['assigned_to'])->toBe($s['agent']->identifier());
        expect(app(WaitingSets::class)->position($s['queue'], $ticket->identifier()))->toBeNull()
            ->and(parkedAudits())->toBe(0);
    });
});

it('starved (N-12): an availability event assigns a ticket past the cap; routing.starvation_boosted and its audit commit together, nothing is parked', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket($s['payments']);
    app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $s['payments']]);   // nobody online → waiting
    app(AgentStatus::class)->set($s['agent'], 'online');
    $eventId = relayOutboxRow('agent.status_changed');

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        // queued_at is a database stamp the app may not write (R-19a): age it on the platform connection.
        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->identifier())
            ->update(['queued_at' => DB::raw("clock_timestamp() - interval '2 hours'")]);

        AvailabilityConsumer::dispatchSync($eventId);

        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBe($s['agent']->identifier(), 'the starved ticket was not assigned');
        expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderBy('at')->pluck('outcome')->all())->toBe(['waiting', 'assigned']);
        expect(outboxPayloads('routing.starvation_boosted'))->toHaveCount(1)
            ->and(DB::table('audit_log')->where('action_key', 'routing.starvation_boosted')->count())->toBe(1)
            ->and(outboxPayloads('ticket.routed'))->toHaveCount(2)
            ->and(parkedAudits())->toBe(0);
    });
});

it('FS-04, no department at all: a REAL engine error parks — one parked_error row, one event, one audit entry — and the job does not fail', function () {
    $tenantId = createTenant()->identifier();
    $ticket = workerRoutingTicket();
    $eventId = relayOutboxRow('ticket.created');

    onRealWorker($tenantId, function () use ($ticket, $eventId): void {
        TicketCreatedRouter::dispatchSync($eventId);

        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->outcome)->toBe('parked_error')->and($rows[0]->queue_id)->toBeNull();
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1)->and($routed[0]['record_id'])->toBe($rows[0]->id);
        expect(parkedAudits())->toBe(1);
    });
});

it('FS-04, a strategy that throws: the ticket parks in the tenant default queue with one row and one event', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket($s['payments']);
    $eventId = relayOutboxRow('ticket.created');
    app()->instance(AssignmentStrategy::class, new class implements AssignmentStrategy
    {
        public function name(): string
        {
            return 'broken';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            throw new LogicException('bad config edge (fixture)');
        }
    });

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        TicketCreatedRouter::dispatchSync($eventId);

        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('queue_id'))->toBe($s['general']);
        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->outcome)->toBe('parked_error');
        expect(outboxPayloads('ticket.routed'))->toHaveCount(1)->and(parkedAudits())->toBe(1);
    });
});

it('T-03: the row and its event commit or vanish TOGETHER — when the outbox insert fails there is no row, and the parked record is still written afterwards', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket();
    $eventId = relayOutboxRow('ticket.created');

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        // The database refuses the FIRST ticket.routed outbox row, once.
        $refusals = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$refusals): void {
            if ($refusals === 0 && str_starts_with($sql, 'insert into "outbox"') && in_array('ticket.routed', $bindings, true)) {
                $refusals++;
                throw new RuntimeException('outbox unavailable (fixture)');
            }
        });

        // Directly: the record alone. Nothing may survive the failed publish, and it can be closed again.
        $record = new RoutingDecisionRecord(app(TenantContext::class), app(EventPublisher::class), $ticket->identifier(), (string) $ticket->conversation_id, 'created');
        expect(fn () => $record->close('waiting', $s['general'], null, null))->toThrow(RuntimeException::class, 'outbox unavailable');
        expect(DB::table('routing_decisions')->where('id', $record->id)->exists())->toBeFalse('a decision row was committed without its event');

        // Through the job: the failed close is a real engine error, so it parks — one truth, not two.
        $refusals = 0;
        TicketCreatedRouter::dispatchSync($eventId);
        expect($refusals)->toBe(1);
        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->get();
        expect($rows)->toHaveCount(1)->and($rows[0]->outcome)->toBe('parked_error');
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1)->and($routed[0]['record_id'])->toBe($rows[0]->id);
        expect(parkedAudits())->toBe(1);
    });
});

it('transferred: a second trigger routes the same way, and a redelivery after the assignment adds nothing (C-09)', function () {
    $s = workerRoutingScene();
    app(AgentStatus::class)->set($s['agent'], 'online');
    $ticket = workerRoutingTicket();
    $eventId = inboxSeedEvent('ticket.transferred', ['tenant_id' => $s['tenant'], 'ticket_id' => $ticket->identifier(), 'new_department_id' => $s['payments']]);
    DB::table('tickets')->where('id', $ticket->identifier())->update(['department_id' => $s['payments']]);

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        TicketTransferredRouter::dispatchSync($eventId);
        TicketTransferredRouter::dispatchSync($eventId);

        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBe($s['agent']->identifier());
        expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->count())->toBe(1)
            ->and(outboxPayloads('ticket.routed'))->toHaveCount(1)
            ->and(parkedAudits())->toBe(0);
    });
});

it('FR-16a rescue return (routing.rescue.auto): the visit returns the ticket — rescue record, both events, the note, the audit and the cleared flag', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket($s['payments']);
    app(PlaceInQueue::class)->place($ticket, $s['queue'], null, 'fixture', App\Domain\Tickets\Guards\Move::RoutingRun);
    app(AssignTicket::class)->assign(Ticket::query()->findOrFail($ticket->identifier()), $s['agent'], $s['admin']);
    app(SettingsRepository::class)->set('routing.rescue.auto', true, tenantSurface: false);
    app(AgentStatus::class)->set($s['agent'], 'online');
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $s['tenant'], $s['agent']->identifier()));
    app(AgentStatus::class)->current($s['agent']->identifier());

    onRealWorker($s['tenant'], function () use ($s, $ticket): void {
        expect(app(HeartbeatRescue::class)->visit($s['agent']->identifier()))->toBe(['flagged' => 1, 'returned' => 1, 'outcome' => 'returned']);

        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBeNull();
        $record = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('trigger', 'rescue')->get();
        expect($record)->toHaveCount(1);
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1)->and($routed[0]['record_id'])->toBe($record[0]->id);
        expect(outboxPayloads('rescue.auto_returned'))->toHaveCount(1)
            ->and(DB::table('audit_log')->where('action_key', 'routing.rescue.auto_returned')->count())->toBe(1)
            ->and(DB::table('messages')->where('conversation_id', $ticket->conversation_id)->where('kind', 'system')->count())->toBe(1)
            ->and(DB::table('rescue_flags')->where('ticket_id', $ticket->identifier())->whereNull('cleared_at')->count())->toBe(0);
    });
});

it('a rescue return that fails half way leaves NOTHING behind: the agent keeps the ticket and no record says it was returned', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket($s['payments']);
    app(PlaceInQueue::class)->place($ticket, $s['queue'], null, 'fixture', App\Domain\Tickets\Guards\Move::RoutingRun);
    app(AssignTicket::class)->assign(Ticket::query()->findOrFail($ticket->identifier()), $s['agent'], $s['admin']);

    onRealWorker($s['tenant'], function () use ($s, $ticket): void {
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if (str_starts_with($sql, 'insert into "outbox"') && in_array('rescue.auto_returned', $bindings, true)) {
                throw new RuntimeException('outbox unavailable (fixture)');
            }
        });

        expect(fn () => app(App\Domain\Routing\Rescue\SystemReturn::class)->returnToQueue(Ticket::query()->findOrFail($ticket->identifier()), 'rescue:heartbeat_lost'))
            ->toThrow(RuntimeException::class, 'outbox unavailable');

        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBe($s['agent']->identifier())
            ->and(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->count())->toBe(0)
            ->and(outboxPayloads('ticket.routed'))->toHaveCount(0);
    });
});

it('EC-08 courtesy hold: the reopened consumer writes the hold, its event AND arms the timer', function () {
    $s = workerRoutingScene();
    $ticket = workerRoutingTicket($s['payments']);
    app(AssignTicket::class)->assign($ticket, $s['agent'], $s['admin']);
    app(AgentStatus::class)->set($s['agent'], 'away');
    $eventId = inboxSeedEvent('ticket.reopened', ['tenant_id' => $s['tenant'], 'ticket_id' => $ticket->identifier(), 'assignee_id' => $s['agent']->identifier()]);

    onRealWorker($s['tenant'], function () use ($s, $ticket, $eventId): void {
        RescueConsumer::dispatchSync($eventId);

        $rows = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('trigger', 'reopened')->get();
        expect($rows)->toHaveCount(1);
        $routed = outboxPayloads('ticket.routed');
        expect($routed)->toHaveCount(1)->and($routed[0]['record_id'])->toBe($rows[0]->id);
        $timers = app(RescueTimers::class);
        expect($timers->score($s['tenant'], CourtesyHold::KIND, $rows[0]->id))->not->toBeNull('the hold has no timer: the ticket would wait for ever');
        $timers->disarm($s['tenant'], CourtesyHold::KIND, $rows[0]->id);
    });
});
