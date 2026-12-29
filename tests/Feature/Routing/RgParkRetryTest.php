<?php

declare(strict_types=1);

use App\Domain\Routing\Dispatch\ParkedRetry;
use App\Domain\Routing\Dispatch\QueueDispatcher;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\ParkedWithError;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Models\Ticket;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 11 FS-04 ("never lost") + FR-08 step 5 — a ticket parked after an engine error is tried again
|--------------------------------------------------------------------------
| On an availability run, after the waiting set: at most ParkedRetry::PER_RUN parked tickets of the
| company, the longest-parked first; each at least ParkedRetry::WAIT_MINUTES parked (database time)
| and with fewer than ParkedRetry::STREAK_LIMIT parked runs in a row; through the NORMAL pipeline,
| by the ticket's own data. No schedule (NoPollingLoopTest is untouched).
|
| The wait is database time, which a test cannot move: the "not yet due" case uses the real ten
| minutes on a fresh record; the "due" cases build the retry with a wait of 0 minutes.
|
| Helpers (rgParkScene, rgParkTicket, rgParkBreak, rgParkAgentOnline, rgParkQueueOf) live in RgParkFinalityTest.php.
*/

/** The engine works again; the retry is due at once when $waitMinutes is 0. */
function retryRepair(?int $waitMinutes = null): void
{
    app()->forgetInstance(AssignmentStrategy::class);
    retryWait($waitMinutes);
}

function retryWait(?int $waitMinutes): void
{
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(ParkedRetry::class);
    app()->forgetInstance(QueueDispatcher::class);
    if ($waitMinutes !== null) {
        app()->bind(ParkedRetry::class, static fn ($app): ParkedRetry => new ParkedRetry($app->make(ParkedWithError::class), $app->make(RoutingPipeline::class), $app->make(App\Domain\Routing\Waiting\WaitingSets::class), $waitMinutes));
    }
}

function retryRecords(Ticket $ticket): int
{
    return DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->count();
}

/**
 * The queues whose waiting set (= whose screen) still holds the ticket although it does not lie in them.
 *
 * @param  array<string, mixed>  $s
 * @return list<string>
 */
function retryOtherScreens(array $s, Ticket $ticket): array
{
    $liesIn = rgParkQueueOf($ticket);

    return array_values(array_filter(
        [$s['general'], $s['paymentsQueue'], $s['rg']],
        static fn (string $queue): bool => $queue !== $liesIn && app(App\Domain\Routing\Waiting\WaitingSets::class)->position($queue, $ticket->identifier()) !== null,
    ));
}

/** A ticket waiting in $queue's department, then parked by a run in which every assignment fails. */
function retryParked(array $s, string $queue, bool $rgFlag = false, ?string $departmentId = null): Ticket
{
    $ticket = rgParkTicket($rgFlag);
    expect(app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $departmentId])['outcome'])->toBe('waiting');
    expect(rgParkQueueOf($ticket))->toBe($queue, 'precondition: the ticket waits in the queue the case names');
    rgParkAgentOnline($s, $queue);   // after the ticket waits, so the dispatcher's run is what reaches the broken step
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($queue);
    expect(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeTrue('precondition: the ticket is parked with an error');

    return $ticket;
}

it('a parked ticket is tried again on an availability run of ANOTHER queue once it is due — not before; the record says what it is', function () {
    $s = rgParkScene();
    $ticket = retryParked($s, $s['general']);
    $records = retryRecords($ticket);

    // The engine works again, but the ticket was parked seconds ago: the real ten minutes are not over.
    retryRepair();
    app(QueueDispatcher::class)->run($s['paymentsQueue']);
    expect(retryRecords($ticket))->toBe($records, 'a ticket parked less than ParkedRetry::WAIT_MINUTES ago was tried again')
        ->and(ParkedRetry::WAIT_MINUTES)->toBe(10);

    retryRepair(waitMinutes: 0);
    app(QueueDispatcher::class)->run($s['paymentsQueue']);

    /** @var object{id: string, trigger: string, outcome: string} $newest */
    $newest = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderByDesc('at')->orderByDesc('id')->first(['id', 'trigger', 'outcome']);
    $steps = json_decode((string) DB::table('routing_decisions')->where('id', $newest->id)->value('record'), true)['steps'] ?? [];
    expect(retryRecords($ticket))->toBe($records + 1)
        ->and($newest->trigger)->toBe('availability')
        ->and($newest->outcome)->toBe('assigned')
        ->and($steps[0]['step'] ?? null)->toBe('parked_retry')
        ->and($steps[0]['code'] ?? null)->toBe('parked_retry')
        ->and(__('routing.record.parked_retry'))->toBe('Tried again after an engine error.')
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse();
});

it('the number of records stays BOUNDED: a ticket that always fails is tried three more times and then left for a person', function () {
    $s = rgParkScene();
    $ticket = retryParked($s, $s['general']);
    $first = retryRecords($ticket);
    $auditFirst = followUpParkRows($ticket);

    retryWait(0);   // the engine stays broken
    for ($i = 0; $i < 8; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }

    expect(ParkedRetry::STREAK_LIMIT)->toBe(4)
        ->and(retryRecords($ticket) - $first)->toBe(3, 'the retries of one ticket are not bounded by the streak')
        ->and(followUpParkRows($ticket) - $auditFirst)->toBe(3)
        ->and(app(ParkedWithError::class)->streak($ticket->identifier())['times'])->toBe(4)
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeTrue('it stays parked, for a person');
});

it('the retry routes by the ticket\'s OWN data: a ticket that waited in the payments queue goes back there, whatever queue it lies in', function () {
    $s = rgParkScene();
    $ticket = retryParked($s, $s['paymentsQueue'], departmentId: $s['payments']);
    $liesIn = rgParkQueueOf($ticket);

    retryRepair(waitMinutes: 0);
    app(QueueDispatcher::class)->run($s['general']);   // an event of ANOTHER queue

    expect(rgParkQueueOf($ticket))->toBe($s['paymentsQueue'], "the ticket lay in {$liesIn} and did not come back to its own queue")
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse()
        ->and(retryOtherScreens($s, $ticket))->toBe([], 'the ticket is still in the waiting set of a queue it does not lie in');
});

it('N-11: the retry of an RG ticket can only end in the RG queue', function (string $case) {
    $s = rgParkScene();
    if ($case === 'held in the RG queue') {
        $ticket = retryParked($s, $s['rg'], rgFlag: true);
    } else {
        // Parked as an ordinary ticket; the customer is flagged while it is parked.
        $ticket = retryParked($s, $s['general']);
        DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
    }

    retryRepair(waitMinutes: 0);
    app(QueueDispatcher::class)->run($s['paymentsQueue']);

    expect(rgParkQueueOf($ticket))->toBe($s['rg'])
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse()
        ->and(retryOtherScreens($s, $ticket))->toBe([], 'the ticket is still in the waiting set of a queue it does not lie in');
})->with(['held in the RG queue', 'flagged while parked in an ordinary queue']);

it('one run tries at most ParkedRetry::PER_RUN parked tickets, the longest-parked first; a ticket somebody took is not touched', function () {
    $s = rgParkScene();
    $tickets = [];
    for ($i = 0; $i < 5; $i++) {
        $tickets[] = $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($s['general']);   // the brake: 3 parked
    app(QueueDispatcher::class)->run($s['general']);   // the other 2
    $ids = array_map(static fn (Ticket $t): string => $t->identifier(), $tickets);
    expect(app(ParkedWithError::class)->among($ids))->toHaveCount(5, 'precondition: all five are parked');
    /** @var list<string> $byAge */
    $byAge = array_map(static fn (object $r): string => $r->ticket_id, DB::select(
        "SELECT ticket_id FROM routing_decisions WHERE outcome = 'parked_error' AND ticket_id IN ('".implode("','", $ids)."') ORDER BY at ASC, id ASC"
    ));
    // Somebody takes the longest-parked one by hand.
    $taken = $byAge[0];
    DB::table('tickets')->where('id', $taken)->update(['assignee_id' => $s['admin']->identifier()]);
    $takenRecords = DB::table('routing_decisions')->where('ticket_id', $taken)->count();

    retryRepair(waitMinutes: 0);
    app(QueueDispatcher::class)->run($s['paymentsQueue']);

    $stillParked = app(ParkedWithError::class)->among($ids);
    sort($stillParked);
    $expected = [$byAge[4]];
    expect(ParkedRetry::PER_RUN)->toBe(3)
        ->and($stillParked)->toBe($expected, 'the three longest-parked free tickets were not the ones tried')
        ->and(DB::table('routing_decisions')->where('ticket_id', $taken)->count())->toBe($takenRecords, 'a ticket with a holder was tried again');
});

it('the brake counts the waiting set and the retries TOGETHER: three engine errors in a row end the run', function () {
    $s = rgParkScene();
    for ($i = 0; $i < 5; $i++) {
        expect(app(RoutingPipeline::class)->route(rgParkTicket(false), 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($s['general']);   // the brake: three parked, two not yet tried
    $members = app(App\Domain\Routing\Waiting\WaitingSets::class)->head($s['general'], 10);
    expect($members)->toHaveCount(5)->and(app(ParkedWithError::class)->among($members))->toHaveCount(3, 'precondition: three parked, two not yet tried');
    $before = DB::table('routing_decisions')->where('outcome', 'parked_error')->count();

    retryWait(0);   // the engine stays broken; the three parked tickets are due
    app(QueueDispatcher::class)->run($s['general']);

    expect(DB::table('routing_decisions')->where('outcome', 'parked_error')->count() - $before)->toBe(QueueDispatcher::PARKED_IN_A_ROW_LIMIT, 'two from the waiting set and ONE retry — then the run stops');
});

it('SKIP LOCKED, on two real database connections: while another session holds the ticket row, the retry skips it WITHOUT waiting; afterwards exactly one retry record is written', function () {
    $s = rgParkScene();
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        $ticket = retryParked($s, $s['general']);
        $records = retryRecords($ticket);
        retryRepair(waitMinutes: 0);
        commitFixtures();   // the other connection must see the ticket

        config(['database.connections.pgsql_other' => config('database.connections.pgsql')]);
        $other = DB::connection('pgsql_other');
        $other->beginTransaction();
        $other->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
        expect($other->select('SELECT id FROM tickets WHERE id = ? FOR UPDATE', [$ticket->identifier()]))->toHaveCount(1, 'precondition: the other session holds the row lock');

        $start = hrtime(true);
        $skipped = app(ParkedRetry::class)->run();
        $milliseconds = (hrtime(true) - $start) / 1e6;
        expect($skipped['tried'])->toBe(0)
            ->and(retryRecords($ticket))->toBe($records, 'a ticket another session holds was tried')
            ->and($milliseconds)->toBeLessThan(2000.0, 'the retry waited for the other session');

        $other->rollBack();
        expect(app(ParkedRetry::class)->run()['tried'])->toBe(1)
            ->and(retryRecords($ticket))->toBe($records + 1)
            ->and(app(ParkedRetry::class)->run()['tried'])->toBe(0, 'a ticket that is no longer parked was tried again');
    } finally {
        DB::purge('pgsql_other');
        cleanupTenants([$tenantId]);
    }
});

it('the ten-minute edge, by database time: 9 minutes 50 seconds after parking the ticket is not touched; at 10 minutes it is tried', function () {
    $s = rgParkScene();
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        $ticket = retryParked($s, $s['general']);
        $records = retryRecords($ticket);
        retryRepair();   // the real ParkedRetry::WAIT_MINUTES
        commitFixtures();
        // `at` is not writable by the application (grant physics): the drill moves the ticket's records back as the owner.
        $owner = DB::connection('pgsql_migrator');
        $owner->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);
        $owner->statement("UPDATE routing_decisions SET at = at - interval '9 minutes 50 seconds' WHERE ticket_id = ?", [$ticket->identifier()]);

        app(QueueDispatcher::class)->run($s['paymentsQueue']);
        expect(retryRecords($ticket))->toBe($records, 'tried before the ten minutes were over');

        $owner->statement("UPDATE routing_decisions SET at = at - interval '10 seconds' WHERE ticket_id = ?", [$ticket->identifier()]);
        app(QueueDispatcher::class)->run($s['paymentsQueue']);
        expect(retryRecords($ticket))->toBe($records + 1)
            ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse();
    } finally {
        cleanupTenants([$tenantId]);
    }
});

/*
 | Faults that are not one ticket's: nothing may be lost, and after the fault ends every ticket is served or waits.
 */
function retryAllAccountedFor(array $s, array $ids): void
{
    $assigned = DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->pluck('id')->all();
    $waiting = array_values(array_intersect($ids, app(App\Domain\Routing\Waiting\WaitingSets::class)->head($s['general'], 100)));
    expect(app(ParkedWithError::class)->among($ids))->toBe([], 'a ticket is still parked after the fault ended')
        ->and(count($assigned))->toBeGreaterThan(0)
        ->and(array_intersect($assigned, $waiting))->toBe([], 'a ticket with a holder is in the waiting set')
        ->and(count($assigned) + count($waiting))->toBe(count($ids), 'a ticket is neither with an agent nor waiting: it was lost');
}

it('ONE fault is enough to test: only the audit store fails — three failed runs lose nothing, and after it heals all 6 tickets are with an agent or waiting', function () {
    $s = rgParkScene();
    $ids = [];
    for ($i = 0; $i < 6; $i++) {
        $ids[] = ($ticket = rgParkTicket(false))->identifier();
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);
    rgParkAgentOnline($s, $s['general']);
    $broken = true;
    DB::listen(static function (Illuminate\Database\Events\QueryExecuted $query) use (&$broken): void {
        if ($broken && str_contains($query->sql, '"audit_log"') && str_starts_with(ltrim($query->sql), 'insert')) {
            throw new RuntimeException('audit store down (fixture)');
        }
    });
    $failedRuns = 0;
    for ($try = 0; $try < 3; $try++) {   // the job's three tries
        try {
            app(QueueDispatcher::class)->run($s['general']);
        } catch (Throwable) {
            $failedRuns++;
        }
    }
    expect($failedRuns)->toBe(3, 'precondition: every try failed')
        ->and(app(App\Domain\Routing\Waiting\WaitingSets::class)->head($s['general'], 100))->toBe($ids, 'the failed tries took tickets out of the waiting set');

    $broken = false;
    retryWait(0);
    for ($i = 0; $i < 8; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }
    retryAllAccountedFor($s, $ids);
});

it('a fault on the way of every ticket (one agent\'s capacity cannot be read, beside a healthy agent): after it heals all 20 tickets are with an agent or waiting', function () {
    $s = rgParkScene();
    $ids = [];
    for ($i = 0; $i < 20; $i++) {
        $ids[] = ($ticket = rgParkTicket(false))->identifier();
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);   // healthy
    rgParkAgentOnline($s, $s['general']);   // its capacity cannot be read
    $bad = (string) DB::table('queue_members')->where('queue_id', $s['general'])->orderByDesc('user_id')->value('user_id');
    $broken = true;
    DB::listen(static function (Illuminate\Database\Events\QueryExecuted $query) use (&$broken, $bad): void {
        if ($broken && str_contains($query->sql, 'agent_assignment_stats') && str_starts_with(ltrim($query->sql), 'select') && in_array($bad, $query->bindings, true)) {
            throw new RuntimeException('capacity row unreadable (fixture)');
        }
    });
    $failedRuns = 0;
    for ($event = 0; $event < 4; $event++) {
        try {
            app(QueueDispatcher::class)->run($s['general']);
        } catch (Throwable) {
            $failedRuns++;   // a run may fail loudly; nothing may be lost
        }
    }
    expect($failedRuns + DB::table('routing_decisions')->where('outcome', 'parked_error')->count())->toBeGreaterThan(0, 'precondition: the fault really hit the runs')
        ->and(DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->count() + count(array_intersect($ids, app(App\Domain\Routing\Waiting\WaitingSets::class)->head($s['general'], 100))))->toBe(20, 'the fault took a ticket out of the waiting set');

    $broken = false;
    retryWait(0);
    for ($i = 0; $i < 12; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }
    retryAllAccountedFor($s, $ids);
});

/*
 | A REAL SQL error (not a PHP exception): the database refuses a statement in the middle of a routing run.
 | The fixtures are committed first, so the code runs as in production, with no test transaction around it.
 */
function retrySqlFault(bool &$on): void
{
    DB::listen(static function (Illuminate\Database\Events\QueryExecuted $query) use (&$on): void {
        if ($on && str_contains($query->sql, '"priority_rules"') && str_starts_with(ltrim($query->sql), 'select')) {
            DB::select('SELECT 1/0');   // a real SQL error on the routing run's own connection
        }
    });
}

it('the NORMAL way after a real SQL error: the dispatcher parks the ticket and the parked record IS saved', function () {
    $s = rgParkScene();
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
        rgParkAgentOnline($s, $s['general']);
        commitFixtures();
        $on = true;
        retrySqlFault($on);

        app(QueueDispatcher::class)->run($s['general']);

        expect(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeTrue('after a real SQL error no parked record was saved')
            ->and(app(ParkedWithError::class)->streak($ticket->identifier())['times'])->toBe(1);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('the RETRY after a real SQL error: the failed try IS recorded, the run goes on to the next due ticket, and a ticket that always fails stops after its three retries', function () {
    $s = rgParkScene();
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        $first = retryParked($s, $s['general']);
        $second = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($second, 'created')['outcome'])->toBe('parked_error');   // the engine is still broken (PHP fault)
        $before = [retryRecords($first), retryRecords($second)];
        retryRepair(waitMinutes: 0);
        commitFixtures();
        $on = true;
        retrySqlFault($on);

        $threw = 0;
        for ($event = 0; $event < 6; $event++) {
            try {
                app(QueueDispatcher::class)->run($s['paymentsQueue']);   // an availability event of another queue
            } catch (Throwable) {
                $threw++;
            }
        }

        expect($threw)->toBe(0, 'a failing retry ended the dispatcher run')
            ->and(retryRecords($first) - $before[0])->toBe(3, 'the first ticket: exactly three recorded retries, then it stays for a person')
            ->and(retryRecords($second) - $before[1])->toBe(3, 'the ticket BEHIND the failing one never got its turn')
            ->and(app(ParkedWithError::class)->streak($first->identifier())['times'])->toBe(ParkedRetry::STREAK_LIMIT)
            ->and(app(ParkedWithError::class)->among([$first->identifier(), $second->identifier()]))->toHaveCount(2);

        // The fault ends: nothing is stuck — a person's event (here: a ticket event) routes it normally.
        $on = false;
        expect(app(RoutingPipeline::class)->route($first->fresh() ?? $first, 'unassigned')['outcome'])->not->toBe('parked_error');
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('a retry whose assignment was saved and then rolled back leaves NO ghost: the agent has no load, nobody is told, the ticket is parked again without an assignee', function (bool $rgFlag) {
    $s = rgParkScene();
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        $queue = $rgFlag ? $s['rg'] : $s['general'];
        $ticket = retryParked($s, $queue, rgFlag: $rgFlag);
        $agent = (string) DB::table('queue_members')->where('queue_id', $queue)->value('user_id');
        retryRepair(waitMinutes: 0);
        commitFixtures();
        $count = static fn (): array => [
            'assigned_events' => DB::table('outbox')->where('name', 'ticket.assigned')->count(),
            'notices' => DB::table('inbox_notifications')->where('ticket_id', $ticket->identifier())->count(),
            'load' => (int) DB::table('agent_assignment_stats')->where('user_id', $agent)->value('open_assigned'),
            'rg_audit' => DB::table('audit_log')->where('action_key', 'routing.rg_routed')->where('entity_id', $ticket->identifier())->count(),
            'jobs' => DB::connection('pgsql_platform')->table('jobs')->count(),
        ];
        $before = $count();
        // The step AFTER the saved assignment fails: the pointer cannot be saved (a real SQL error).
        DB::listen(static function (Illuminate\Database\Events\QueryExecuted $query): void {
            if (str_starts_with(ltrim($query->sql), 'update "queues"') && str_contains($query->sql, 'rr_pointer_user_id')) {
                DB::select('SELECT 1/0');
            }
        });

        app(QueueDispatcher::class)->run($s['paymentsQueue']);   // an availability event of another queue: the retry runs

        $after = $count();
        $newest = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderByDesc('at')->orderByDesc('id')->first(['outcome', 'record']);
        $steps = array_column((array) (json_decode((string) $newest?->record, true)['steps'] ?? []), 'code');
        expect(in_array('assign.ok', $steps, true))->toBeTrue('precondition: this retry did save its assignment before the failure')
            ->and($newest?->outcome)->toBe('parked_error')
            ->and(collect((array) (json_decode((string) $newest?->record, true)['steps'] ?? []))->firstWhere('step', 'engine_error')['input']['assignment_rolled_back'] ?? null)->toBeTrue('the record does not say that its "assigned" step was undone')
            ->and(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBeNull('the rolled-back assignment is still on the ticket')
            ->and($after['load'])->toBe($before['load'], 'the agent carries load for a ticket they do not hold')
            ->and($after['assigned_events'])->toBe($before['assigned_events'], 'a ticket.assigned event left the retry for an assignment that did not happen')
            ->and($after['notices'])->toBe($before['notices'], 'somebody got a notice for a ticket they do not hold')
            ->and($after['rg_audit'])->toBe($before['rg_audit'], 'an RG marker left the retry for a run that was rolled back')
            ->and($after['jobs'])->toBe($before['jobs'], 'a job was queued from inside the rolled-back run')
            ->and(rgParkQueueOf($ticket))->toBe($queue)
            ->and(app(App\Domain\Routing\Waiting\WaitingSets::class)->position($queue, $ticket->identifier()))->not->toBeNull('the parked ticket is not on its queue\'s screen')
            ->and(retryOtherScreens($s, $ticket))->toBe([]);
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['an ordinary queue' => [false], 'the RG queue' => [true]]);
