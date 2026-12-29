<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Dispatch\QueueDispatcher;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\ParkedWithError;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Models\Ticket;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 11 FS-04 ("never lost, never looping … queryable") under N-11 — follow-up to ADR 0036
|--------------------------------------------------------------------------
| 1. A ticket whose routing fails is parked. It STAYS in its queue's waiting set, in its place, so it is on
|    the queue's screen; the dispatcher passes it over and serves the next ticket. It waits for a person.
|    ParkedWithError is the one way to ask "is this ticket parked with an error now".
| 2. Parking reads the default department only when it needs it.
| 3. The record and the audit row say "held" only after the placement has succeeded.
| 4. A deleted queue counts as no queue.
|
| Helpers (rgParkScene, rgParkTicket, rgParkBreak…) live in RgParkFinalityTest.php.
*/

/** The strategy fails for ONE ticket, every time; every other ticket gets the first routable agent. */
function followUpBreakFor(string $badTicketId): void
{
    app()->instance(AssignmentStrategy::class, new class($badTicketId) implements AssignmentStrategy
    {
        public function __construct(private readonly string $bad) {}

        public function name(): string
        {
            return 'fails-for-one';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            if (($ticket['id'] ?? null) === $this->bad) {
                throw new LogicException('assignment step broken for this ticket (fixture)');
            }

            return ['candidates' => array_map(static fn (array $r): string => $r['user_id'], $routable), 'note' => 'fixture'];
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);
}

function followUpParkRows(Ticket $ticket): int
{
    return DB::table('audit_log')->where('action_key', 'routing.engine_error_parked')->where('entity_id', $ticket->identifier())->count();
}

it('FS-04 never looping: a ticket whose routing fails every time is PASSED OVER — it keeps its place in the waiting set (people see it), the next ticket is served, no new error row per event, and the parked state can be asked', function (bool $rgFlag) {
    $s = rgParkScene();
    $queue = $rgFlag ? $s['rg'] : $s['general'];
    $bad = rgParkTicket($rgFlag);
    $good = rgParkTicket($rgFlag);
    foreach ([$bad, $good] as $ticket) {
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    expect(app(WaitingSets::class)->head($queue, 2))->toBe([$bad->identifier(), $good->identifier()], 'precondition: the failing ticket is the head');

    rgParkAgentOnline($s, $queue);
    followUpBreakFor($bad->identifier());
    app(QueueDispatcher::class)->run($queue);

    expect(DB::table('tickets')->where('id', $good->identifier())->value('assignee_id'))->not->toBeNull('the ticket BEHIND the failing one was not served')
        ->and(rgParkQueueOf($bad))->toBe($queue, 'the parked ticket stays in its queue for a person')
        ->and(app(WaitingSets::class)->position($queue, $bad->identifier()))->toBe(1, 'the parked ticket lost its place in the waiting set (it must stay on the queue screen, oldest first)')
        ->and(followUpParkRows($bad))->toBe(1);

    // Later events: the same ticket is not tried again, so nothing more is written.
    app(QueueDispatcher::class)->run($queue);
    app(QueueDispatcher::class)->run($queue);
    expect(followUpParkRows($bad))->toBe(1, 'every event wrote one more error row for the same ticket');

    // The one way to ask.
    $parked = app(ParkedWithError::class);
    expect($parked->streak($bad->identifier())['times'])->toBe(1)
        ->and($parked->streak($bad->identifier())['last_at'])->not->toBeNull()
        ->and($parked->streak($good->identifier()))->toBe(['times' => 0, 'last_at' => null]);
    expect(app(RoutingPipeline::class)->route($bad->fresh() ?? $bad, 'unassigned')['outcome'])->toBe('parked_error');   // a ticket event tries again and fails again
    expect($parked->streak($bad->identifier())['times'])->toBe(2, 'two failed runs in a row');
    expect($parked->isParked($bad->identifier()))->toBeTrue()
        ->and($parked->isParked($good->identifier()))->toBeFalse()
        ->and($parked->among([$good->identifier(), $bad->identifier()]))->toBe([$bad->identifier()]);
})->with(['a ticket in the RG queue' => true, 'an ordinary ticket in the default queue' => false]);

it('the parked state CLEARS by itself: a later routing run that works, or a person taking the ticket', function (string $how) {
    $s = rgParkScene();
    $bad = rgParkTicket(rgFlag: false);
    rgParkAgentOnline($s, $s['general']);
    followUpBreakFor($bad->identifier());
    expect(app(RoutingPipeline::class)->route($bad, 'created')['outcome'])->toBe('parked_error')
        ->and(app(ParkedWithError::class)->isParked($bad->identifier()))->toBeTrue();

    if ($how === 'a later run') {
        followUpBreakFor('none');   // the fault is gone
        expect(app(RoutingPipeline::class)->route($bad->fresh() ?? $bad, 'unassigned')['outcome'])->toBe('assigned');
    } else {
        $person = ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Follow-Up Person');
        app(QueueWriter::class)->addMember($s['general'], $person->identifier(), $s['admin']->identifier());
        app(AgentStatus::class)->set($person, 'online');
        app(App\Domain\Tickets\Assignment\AssignTicket::class)->claim($bad->fresh() ?? $bad, $person);
    }

    expect(app(ParkedWithError::class)->isParked($bad->identifier()))->toBeFalse();
})->with(['a later run', 'a person']);

it('the default department is asked only when needed: its read fails, and a flagged ticket still parks in the RG queue', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    rgParkAgentOnline($s, $s['rg']);
    rgParkBreak('assignment');
    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, "slug = 'general'")) {
            throw new RuntimeException('default department read broken (fixture)');
        }
    });

    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    expect($result['outcome'])->toBe('parked_error')
        ->and(rgParkQueueOf($ticket))->toBe($s['rg'], 'a failing read of the DEFAULT cost an RG ticket its queue');
    $audit = rgParkAudit($ticket);
    expect($audit['rg_held'])->toBeTrue()->and($audit['parked_queue_id'])->toBe($s['rg'])->and($audit['default_queue_id'])->toBeNull();
});

it('"held" is said only after the placement succeeded: when the placement fails, the record and the audit row do not claim it', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with(ltrim($query->sql), 'update "tickets"') && str_contains($query->sql, '"queue_id"')) {
            throw new RuntimeException('placement broken (fixture)');
        }
    });

    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    expect($result['outcome'])->toBe('parked_error')->and(rgParkQueueOf($ticket))->toBeNull('precondition: the placement really failed');
    $audit = rgParkAudit($ticket);
    expect($audit['rg_held'])->toBeFalse('the audit row says "held" for a ticket that was not placed')
        ->and($audit['parked_queue_id'])->toBeNull();
    // The THIRD sentence: true, and the same for an RG ticket and an ordinary one.
    $step = followUpErrorStep($result['record_id']);
    $other = rgParkTicket(rgFlag: false);
    $otherStep = followUpErrorStep(app(RoutingPipeline::class)->route($other, 'created')['record_id']);
    expect($step)->toBe($otherStep)
        ->and($step['code'])->toBe('engine_error_unplaced')
        ->and($step['held'])->toBeFalse()
        ->and($step['outcome'])->not->toContain('parked in the department default');
    foreach (['en', 'am'] as $locale) {
        $text = (string) trans('routing.record.engine_error_unplaced', [], $locale);
        expect($text)->not->toBe('routing.record.engine_error_unplaced')->and($text)->not->toMatch('/\\bRG\\b|responsible|gambl|gaming|ኃላፊነት/iu');
    }
});

it('a DELETED queue counts as no queue: when the RG check fails, the ticket is not kept in it — it goes to the default', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: false);
    expect(app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $s['payments']])['outcome'])->toBe('waiting');
    DB::table('queues')->where('id', $s['paymentsQueue'])->update(['deleted_at' => DB::raw('clock_timestamp()')]);

    rgParkBreakRgCheck();
    $result = app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'availability');

    expect($result['outcome'])->toBe('parked_error')
        ->and(rgParkQueueOf($ticket))->toBe($s['general'], 'the ticket was kept in a deleted queue');
    expect(rgParkAudit($ticket)['rg_check_failed'])->toBeTrue();
});

/** @return array{code: ?string, outcome: string, held: mixed} the engine_error step as stored in the record */
function followUpErrorStep(string $recordId): array
{
    $record = (array) json_decode((string) DB::table('routing_decisions')->where('id', $recordId)->value('record'), true);
    $step = (array) collect($record['steps'])->firstWhere('step', 'engine_error');

    return ['code' => $step['code'] ?? null, 'outcome' => (string) $step['outcome'], 'held' => $step['input']['held'] ?? null];
}

it('ONE code and ONE sentence for both kinds of "not moved" — kept for the RG team, and RG check failed — so the text cannot tell them apart; no ADR number in the stored text', function () {
    $s = rgParkScene();
    // Case A: a flagged ticket, kept in the RG queue.
    $a = rgParkTicket(rgFlag: true);
    rgParkAgentOnline($s, $s['rg']);
    rgParkBreak('assignment');
    $stepA = followUpErrorStep(app(RoutingPipeline::class)->route($a, 'created')['record_id']);

    // Case B: an ordinary ticket that has a queue; the RG check fails.
    $b = rgParkTicket(rgFlag: false);
    app(App\Domain\Tickets\Placement\PlaceInQueue::class)->place($b, $s['paymentsQueue'], null, 'fixture', App\Domain\Tickets\Guards\Move::RoutingRun);
    rgParkBreakRgCheck();
    $stepB = followUpErrorStep(app(RoutingPipeline::class)->route($b->fresh() ?? $b, 'availability', ['explicit_department_id' => $s['payments']])['record_id']);

    expect($stepA)->toBe($stepB)
        ->and($stepA['code'])->toBe('engine_error_held')
        ->and($stepA['held'])->toBeTrue()
        ->and($stepA['outcome'])->not->toMatch('/ADR|\\brg\\b|responsible|gambl|gaming/i')
        ->and($stepA['outcome'])->toContain('not moved to the default queue');
    foreach (['en', 'am'] as $locale) {
        expect((string) trans('routing.record.engine_error_held', [], $locale))->not->toMatch('/fixed for it|ለእሱ በተወሰነው/u');
    }
});

it('a ticket already in the RG queue, and the default read fails too: the record says "not moved", with the real queue — never "parked in the default" with no queue', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    rgParkAgentOnline($s, $s['rg']);
    rgParkBreak('assignment');
    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, "slug = 'general'")) {
            throw new RuntimeException('default department read broken (fixture)');
        }
    });

    $result = app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'availability', ['explicit_queue_id' => $s['rg'], 'explicit_department_id' => $s['rgDepartment']]);

    expect($result['outcome'])->toBe('parked_error')->and($result['queue_id'])->toBe($s['rg'])
        ->and(followUpErrorStep($result['record_id'])['code'])->toBe('engine_error_held');
    expect(rgParkAudit($ticket)['rg_held'])->toBeTrue();
});

it('the three engine-error sentences say only what is true: none claims that somebody was alerted — stored text and both languages', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: false);
    rgParkAgentOnline($s, $s['general']);
    rgParkBreak('assignment');
    $step = followUpErrorStep(app(RoutingPipeline::class)->route($ticket, 'created')['record_id']);
    expect($step['outcome'])->not->toMatch('/alert/i');

    foreach (['en', 'am'] as $locale) {
        foreach (['engine_error', 'engine_error_held', 'engine_error_unplaced'] as $key) {
            $text = (string) trans('routing.record.'.$key, [], $locale);
            expect($text)->not->toBe('routing.record.'.$key)->and($text)->not->toMatch('/alert|ተነግሮታል/iu');
        }
    }
});

it('THE BRAKE: when the routing of every ticket fails, one run parks QueueDispatcher::PARKED_IN_A_ROW_LIMIT tickets and stops — the rest stay waiting', function () {
    $s = rgParkScene();
    $tickets = [];
    for ($i = 0; $i < 6; $i++) {
        $tickets[] = $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);
    app()->instance(AssignmentStrategy::class, new class implements AssignmentStrategy
    {
        public function name(): string
        {
            return 'fails-for-all';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            throw new LogicException('assignment step broken for every ticket (fixture)');
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);

    $result = app(QueueDispatcher::class)->run($s['general']);

    $ids = array_map(static fn (Ticket $t): string => $t->identifier(), $tickets);
    expect(QueueDispatcher::PARKED_IN_A_ROW_LIMIT)->toBe(3)
        ->and($result['skipped'])->toBe(3)
        ->and(app(ParkedWithError::class)->among($ids))->toHaveCount(3)
        ->and(app(ParkedWithError::class)->among($ids))->toEqualCanonicalizing(array_slice($ids, 0, 3), 'the first three are the parked ones')
        ->and(app(WaitingSets::class)->head($s['general'], 10))->toBe($ids, 'every ticket is still in the waiting set, in order — a fault takes nothing out');
});

/*
 | The three review findings (each was run red on the earlier state of this branch).
 */
it('a fault that hits every ticket takes NOTHING out of the waiting set — after the fault every ticket is still there, the parked ones wait for a person, and a ticket event routes one normally', function () {
    $s = rgParkScene();
    $tickets = [];
    for ($i = 0; $i < 6; $i++) {
        $tickets[] = $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    $ids = array_map(static fn (Ticket $t): string => $t->identifier(), $tickets);
    rgParkAgentOnline($s, $s['general']);
    $working = app(AssignmentStrategy::class);
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($s['general']);   // one event during the fault: the brake parks three
    expect(app(WaitingSets::class)->head($s['general'], 10))->toBe($ids, 'the fault took tickets out of the waiting set')
        ->and(app(ParkedWithError::class)->among($ids))->toEqualCanonicalizing(array_slice($ids, 0, 3));

    // The fault ends.
    app()->instance(AssignmentStrategy::class, $working);
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);
    for ($i = 0; $i < 3; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }
    $assigned = DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->pluck('id')->all();
    $inSet = app(WaitingSets::class)->head($s['general'], 10);
    expect(app(ParkedWithError::class)->among($ids))->toEqualCanonicalizing(array_slice($ids, 0, 3), 'the three parked tickets wait for a person: the dispatcher does not try them again by itself')
        ->and(array_intersect($assigned, array_slice($ids, 0, 3)))->toBe([])
        ->and(count($assigned))->toBeGreaterThan(0, 'the tickets behind the parked ones are not served after the fault ended')
        ->and(count($assigned) + count($inSet))->toBe(6, 'a ticket is neither with an agent nor in its set: it was lost')
        ->and(array_slice($inSet, 0, 3))->toBe(array_slice($ids, 0, 3), 'the parked tickets lost their place on the queue screen');

    // A ticket event (here: the same as a person's unassign) routes a parked ticket normally again.
    expect(app(RoutingPipeline::class)->route($tickets[0]->fresh() ?? $tickets[0], 'unassigned')['outcome'])->not->toBe('parked_error')
        ->and(app(ParkedWithError::class)->isParked($ids[0]))->toBeFalse();
});

it('the error record is saved BEFORE the waiting set is touched: when the record cannot be saved, the ticket is still in its set', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    rgParkAgentOnline($s, $s['general']);
    rgParkBreak('assignment');
    // Saving fails at the first write of the parking (the audit row), before the record is closed.
    DB::listen(static function (QueryExecuted $query): void {
        if (str_contains($query->sql, '"audit_log"') && str_starts_with(ltrim($query->sql), 'insert') && in_array('routing.engine_error_parked', $query->bindings, true)) {
            throw new RuntimeException('audit store down (fixture)');
        }
    });

    try {
        app(QueueDispatcher::class)->run($s['general']);
    } catch (Throwable) {
        // the run may fail loudly; what matters is what it left behind
    }

    expect(app(WaitingSets::class)->position($s['general'], $ticket->identifier()))->toBe(1, 'the ticket left the waiting set although no record says why');
});

it('a parked ticket is ON ITS QUEUE SCREEN: one that already waited keeps its place; one that never reached the waiting step is added at the end', function (bool $rgFlag) {
    $s = rgParkScene();
    $queue = $rgFlag ? $s['rg'] : $s['general'];
    $first = rgParkTicket($rgFlag);
    $second = rgParkTicket($rgFlag);
    foreach ([$first, $second] as $ticket) {
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    // A: the head fails on an event — it keeps place 1 (the oldest case first).
    rgParkAgentOnline($s, $queue);
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($queue);
    expect(app(WaitingSets::class)->head($queue, 10))->toBe([$first->identifier(), $second->identifier()], 'a parked ticket lost its place')
        ->and(app(ParkedWithError::class)->among([$first->identifier(), $second->identifier()]))->toHaveCount(2);

    // B: a NEW ticket whose first routing run fails — it never reached the waiting step.
    $new = rgParkTicket($rgFlag);
    expect(app(RoutingPipeline::class)->route($new, 'created')['outcome'])->toBe('parked_error');
    $members = app(WaitingSets::class)->head($queue, 10);
    expect(rgParkQueueOf($new))->toBe($queue)
        ->and($members)->toContain($new->identifier())
        ->and(end($members))->toBe($new->identifier(), 'a ticket that was in no set must go to the END, not jump the line')
        ->and(app(WaitingSets::class)->depth($queue))->toBe(count($members), 'the count is the screen');
})->with(['an ordinary queue' => [false], 'the RG queue' => [true]]);

it('a ticket that parking MOVES to the department default is in the default\'s set and in no other — at once, without a dispatcher run', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $s['payments']])['outcome'])->toBe('waiting');
    expect(app(WaitingSets::class)->position($s['paymentsQueue'], $ticket->identifier()))->toBe(1);

    // A ticket event fails: parking moves it to the default. It leaves the old queue's set AT ONCE (no dispatcher run in between).
    rgParkBreak('position');
    expect(app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'unassigned', ['explicit_department_id' => $s['payments']])['outcome'])->toBe('parked_error');
    expect(rgParkQueueOf($ticket))->toBe($s['general'], 'precondition: parking moved the ticket to the default');

    $in = array_values(array_filter([$s['general'], $s['paymentsQueue'], $s['rg']], static fn (string $q): bool => app(WaitingSets::class)->position($q, $ticket->identifier()) !== null));
    expect($in)->toBe([$s['general']]);
});

it('the bound: the dispatcher looks SCAN_PAGES pages of SCAN_PAGE members for a ticket that is not parked — behind fewer parked tickets the next one is served; behind more it stops with ONE error line', function (int $parkedAhead, bool $served) {
    $s = rgParkScene();
    $bad = [];
    for ($i = 0; $i < $parkedAhead; $i++) {
        $bad[] = $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    $agent = ticketActor(['tickets.view'], 'Fixture Bound Agent');
    app(QueueWriter::class)->addMember($s['general'], $agent->identifier(), $s['admin']->identifier());
    app(AgentStatus::class)->set($agent, 'online');
    rgParkBreak('assignment');
    app(QueueDispatcher::class)->run($s['general']);
    app(QueueDispatcher::class)->run($s['general']);   // the brake parks three per run
    expect(app(ParkedWithError::class)->among(array_map(static fn (Ticket $t): string => $t->identifier(), $bad)))->toHaveCount($parkedAhead, 'precondition');

    // One more ticket arrives behind them while nobody is online; then the engine works again and the agent is back.
    app(AgentStatus::class)->set($agent, 'offline');
    followUpBreakFor('none');
    $good = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($good, 'created')['outcome'])->toBe('waiting');
    app(AgentStatus::class)->set($agent, 'online');
    expect(DB::table('tickets')->where('id', $good->identifier())->whereNull('assignee_id')->exists())->toBeTrue('precondition: not served yet');
    $rows = DB::table('routing_decisions')->count();

    // The dispatcher looks 2 pages of 2 members.
    app()->bind(QueueDispatcher::class, static fn ($app): QueueDispatcher => new QueueDispatcher($app->make(WaitingSets::class), $app->make(RoutingPipeline::class), $app->make(App\Domain\Routing\Eligibility\RoutableAgents::class), $app->make(ParkedWithError::class), 2, 2));
    Illuminate\Support\Facades\Log::spy();
    app(QueueDispatcher::class)->run($s['general']);

    expect(DB::table('tickets')->where('id', $good->identifier())->whereNotNull('assignee_id')->exists())->toBe($served);
    if (! $served) {
        expect(DB::table('routing_decisions')->count())->toBe($rows, 'a parked ticket was tried');
        Illuminate\Support\Facades\Log::shouldHaveReceived('error')->withArgs(static fn (string $m): bool => str_contains($m, 'only tickets parked with an error'))->once();
    }
})->with(['three parked ahead (inside 2 x 2)' => [3, true], 'four parked ahead (all of 2 x 2)' => [4, false]]);

it('at the door: the queue page shows a ticket parked with an error to a MEMBER of the queue, and counts it; a non-member gets the 404 as before', function (bool $rgFlag) {
    $s = rgParkScene();
    $tenant = App\Models\Tenant::query()->findOrFail(app(App\Support\Tenancy\TenantContext::class)->tenantId());
    $queue = $rgFlag ? $s['rg'] : $s['general'];
    $member = ticketActor(['tickets.view', 'views.manage', 'conversations.view'], 'Fixture Park Door Member');
    $stranger = ticketActor(['tickets.view', 'views.manage', 'conversations.view'], 'Fixture Park Door Stranger');
    app(QueueWriter::class)->addMember($queue, $member->identifier(), $s['admin']->identifier());

    // A new ticket whose FIRST routing run fails: it never reached the waiting step.
    rgParkBreak('assignment');
    rgParkAgentOnline($s, $queue);
    $ticket = rgParkTicket($rgFlag);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('parked_error')
        ->and(rgParkQueueOf($ticket))->toBe($queue);
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());   // the read model row the list hydrates

    activateTenant($tenant);
    $page = $this->actingAs($member, 'staff')->getJson('https://localhost/inbox/list?view=queue:'.$queue);
    $page->assertStatus(200);
    bindTenant($tenant);
    expect(array_column((array) $page->json('rows'), 'ticket_id'))->toBe([$ticket->identifier()], 'the parked ticket is not on its queue\'s screen')
        ->and($page->json('total'))->toBe(1);

    $gone = $this->actingAs($stranger, 'staff')->getJson('https://localhost/inbox/list?view=queue:'.$queue);
    $gone->assertStatus(404);
    bindTenant($tenant);
    expect($gone->json('error'))->toBe('queue_view_gone');
})->with(['an ordinary queue' => [false], 'the RG queue' => [true]]);

/*
 | An error AFTER the assignment was saved; no live default department; each place a ticket leaves a waiting set.
 */
it('an error AFTER the assignment was saved is not a parking: the ticket keeps its holder and its queue, is in no waiting set, and the record says so', function (bool $rgFlag) {
    $s = rgParkScene();
    $queue = $rgFlag ? $s['rg'] : $s['general'];
    $ticket = rgParkTicket($rgFlag);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    rgParkAgentOnline($s, $queue);
    // The step after the committed assignment fails: the round-robin pointer cannot be saved.
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with(ltrim($query->sql), 'update "queues"') && str_contains($query->sql, 'rr_pointer_user_id')) {
            throw new RuntimeException('pointer store down (fixture)');
        }
    });

    $result = app(QueueDispatcher::class)->run($queue);

    /** @var object{assignee_id: ?string, queue_id: ?string} $row */
    $row = DB::table('tickets')->where('id', $ticket->identifier())->first(['assignee_id', 'queue_id']);
    $members = DB::table('queue_members')->where('queue_id', $queue)->pluck('user_id')->all();
    $newest = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderByDesc('at')->orderByDesc('id')->first(['id', 'outcome']);
    $step = followUpErrorStep((string) $newest?->id);
    expect($row->assignee_id)->not->toBeNull('precondition: the assignment was saved before the error')
        ->and($members)->toContain($row->assignee_id)
        ->and($row->queue_id)->toBe($queue, 'a ticket WITH a holder was moved to another queue')
        ->and($newest?->outcome)->toBe('assigned')
        ->and($step['code'])->toBe('engine_error_has_holder')
        ->and($step['outcome'])->not->toContain('parked')
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse()
        ->and(followUpParkRows($ticket))->toBe(0, 'an audit row says "parked" for a ticket that has a holder')
        ->and($result['assigned'])->toBe(1);
    foreach ([$s['general'], $s['paymentsQueue'], $s['rg']] as $q) {
        expect(app(WaitingSets::class)->position($q, $ticket->identifier()))->toBeNull('a ticket with a holder is in a waiting set');
    }
    foreach (['en', 'am'] as $locale) {
        $text = (string) trans('routing.record.engine_error_has_holder', [], $locale);
        expect($text)->not->toBe('routing.record.engine_error_has_holder')->and($text)->not->toMatch('/\\bRG\\b|responsible|gambl|gaming|ኃላፊነት/iu');
    }
})->with(['an ordinary queue' => [false], 'the RG queue' => [true]]);

it('NO live default department: a ticket with a queue is "not moved" (never "parked in the default"); a ticket with no queue is "not placed" and in no waiting set', function () {
    $s = rgParkScene();
    $placed = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($placed, 'created', ['explicit_department_id' => $s['payments']])['outcome'])->toBe('waiting');
    $new = rgParkTicket(false);
    DB::table('departments')->update(['is_active' => false]);
    rgParkBreak('position');

    $a = app(RoutingPipeline::class)->route($placed->fresh() ?? $placed, 'unassigned', ['explicit_department_id' => $s['payments']]);
    $b = app(RoutingPipeline::class)->route($new, 'created');

    expect($a['outcome'])->toBe('parked_error')->and($b['outcome'])->toBe('parked_error')
        ->and(rgParkQueueOf($placed))->toBe($s['paymentsQueue'])
        ->and(followUpErrorStep($a['record_id'])['code'])->toBe('engine_error_held')
        ->and(app(WaitingSets::class)->position($s['paymentsQueue'], $placed->identifier()))->not->toBeNull('it stays on its queue\'s screen')
        ->and(rgParkQueueOf($new))->toBeNull()
        ->and(followUpErrorStep($b['record_id'])['code'])->toBe('engine_error_unplaced');
    foreach ([$s['general'], $s['paymentsQueue'], $s['rg']] as $q) {
        expect(app(WaitingSets::class)->position($q, $new->identifier()))->toBeNull('a ticket with no queue is in a waiting set');
    }
});

it('where a ticket LEAVES a waiting set (each place alone)', function (string $place) {
    $s = rgParkScene();
    $queue = $s['general'];
    $ticket = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    expect(app(WaitingSets::class)->position($queue, $ticket->identifier()))->toBe(1);
    rgParkAgentOnline($s, $queue);
    if ($place === 'the pipeline assigns it (a ticket event, not the dispatcher)') {
        expect(app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'unassigned')['outcome'])->toBe('assigned');
    } elseif ($place === 'the dispatcher: a person claimed it first (outcome manual)') {
        $human = ticketActor(['tickets.view'], 'Fixture Claiming Human');
        app()->instance(AssignmentStrategy::class, new class($ticket->identifier(), $human->identifier()) implements AssignmentStrategy
        {
            public function __construct(private readonly string $ticketId, private readonly string $humanId) {}

            public function name(): string
            {
                return 'claimed-in-between';
            }

            public function order(string $queueId, array $routable, array $ticket): array
            {
                DB::connection('pgsql')->statement('UPDATE tickets SET assignee_id = ? WHERE id = ?', [$this->humanId, $this->ticketId]);   // the person wins the race

                return ['candidates' => array_map(static fn (array $r): string => $r['user_id'], $routable), 'note' => 'fixture'];
            }
        });
        app()->forgetInstance(RoutingPipeline::class);
        app()->forgetInstance(QueueDispatcher::class);
        app(QueueDispatcher::class)->run($queue);
        expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderByDesc('at')->orderByDesc('id')->value('outcome'))->toBe('manual', 'precondition: the run ended "manual"');
    } else {
        // the dispatcher: a stale member (a person holds it already)
        $human = ticketActor(['tickets.view'], 'Fixture Holding Human');
        DB::connection('pgsql')->statement('UPDATE tickets SET assignee_id = ? WHERE id = ?', [$human->identifier(), $ticket->identifier()]);
        $before = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->count();
        app(QueueDispatcher::class)->run($queue);
        expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->count())->toBe($before, 'precondition: a stale member is dropped without a routing run');
    }
    expect(app(WaitingSets::class)->position($queue, $ticket->identifier()))->toBeNull('the ticket has a holder and is still in the waiting set');
})->with([
    'the pipeline assigns it (a ticket event, not the dispatcher)',
    'the dispatcher: a person claimed it first (outcome manual)',
    'the dispatcher: a stale member',
]);

it('a ticket a PERSON already holds, whose routing run fails, is not parked either — and the record ends "manual", not "assigned"', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(false);
    expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    $human = ticketActor(['tickets.view'], 'Fixture Holding Person');
    DB::connection('pgsql')->statement('UPDATE tickets SET assignee_id = ? WHERE id = ?', [$human->identifier(), $ticket->identifier()]);
    rgParkBreak('position');

    $result = app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'automation');

    expect($result['outcome'])->toBe('manual')
        ->and($result['assigned_to'])->toBe($human->identifier())
        ->and(followUpErrorStep($result['record_id'])['code'])->toBe('engine_error_has_holder')
        ->and(rgParkQueueOf($ticket))->toBe($s['general'])
        ->and(app(ParkedWithError::class)->isParked($ticket->identifier()))->toBeFalse()
        ->and(followUpParkRows($ticket))->toBe(0);
});

/*
 | Faults that are not one ticket's: nothing may be lost. A ticket parked during the fault stays visible in its set and
 | waits for a person or a ticket event (trying it again by itself is not in this pull request).
 */
function followUpAccountedFor(array $s, array $ids): void
{
    $assigned = DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->pluck('id')->all();
    $inSet = array_values(array_intersect($ids, app(WaitingSets::class)->head($s['general'], 100)));
    expect(array_intersect($assigned, $inSet))->toBe([], 'a ticket with an assignee is in the waiting set')
        ->and(count($assigned) + count($inSet))->toBe(count($ids), 'a ticket is neither with an agent nor in its set: it was lost');
}

it('ONE fault is enough: only the audit store fails — three failed runs lose nothing; after it heals no ticket is parked and all 6 are with an agent or in the set', function () {
    $s = rgParkScene();
    $ids = [];
    for ($i = 0; $i < 6; $i++) {
        $ids[] = ($ticket = rgParkTicket(false))->identifier();
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    rgParkAgentOnline($s, $s['general']);
    rgParkAgentOnline($s, $s['general']);
    $broken = true;
    DB::listen(static function (QueryExecuted $query) use (&$broken): void {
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
        ->and(app(WaitingSets::class)->head($s['general'], 100))->toBe($ids, 'the failed tries took tickets out of the waiting set')
        ->and(app(ParkedWithError::class)->among($ids))->toBe([], 'a ticket is called parked although no record could be saved');

    $broken = false;
    for ($i = 0; $i < 4; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }
    expect(app(ParkedWithError::class)->among($ids))->toBe([])
        ->and(DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->count())->toBeGreaterThan(0);
    followUpAccountedFor($s, $ids);
});

it('a fault on the way of every ticket (one agent\'s capacity cannot be read, beside a healthy agent): all 20 tickets are accounted for during the fault and after it', function () {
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
    DB::listen(static function (QueryExecuted $query) use (&$broken, $bad): void {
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
    $parkedInFault = app(ParkedWithError::class)->among($ids);
    expect($failedRuns + count($parkedInFault))->toBeGreaterThan(0, 'precondition: the fault really hit the runs');
    followUpAccountedFor($s, $ids);

    $broken = false;
    for ($i = 0; $i < 6; $i++) {
        app(QueueDispatcher::class)->run($s['general']);
    }
    followUpAccountedFor($s, $ids);
    // Tickets parked during the fault stay parked and visible; the others are served as agents have room.
    expect(app(ParkedWithError::class)->among($ids))->toEqualCanonicalizing($parkedInFault)
        ->and(DB::table('tickets')->whereIn('id', $ids)->whereNotNull('assignee_id')->count())->toBeGreaterThan(0);
});

it('the brake counts errors IN A ROW: a ticket that is served in between sets the count back, so one run goes on', function () {
    $s = rgParkScene();
    $tickets = [];
    for ($i = 0; $i < 6; $i++) {
        $tickets[] = $ticket = rgParkTicket(false);
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    $ids = array_map(static fn (Ticket $t): string => $t->identifier(), $tickets);
    $bad = [$ids[0], $ids[1], $ids[3], $ids[4]];   // bad, bad, GOOD, bad, bad, GOOD
    rgParkAgentOnline($s, $s['general']);
    rgParkAgentOnline($s, $s['general']);
    app()->instance(AssignmentStrategy::class, new class($bad) implements AssignmentStrategy
    {
        /** @param list<string> $bad */
        public function __construct(private readonly array $bad) {}

        public function name(): string
        {
            return 'fails-for-some';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            if (in_array($ticket['id'] ?? null, $this->bad, true)) {
                throw new LogicException('assignment step broken for this ticket (fixture)');
            }

            return ['candidates' => array_map(static fn (array $r): string => $r['user_id'], $routable), 'note' => 'fixture'];
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);

    app(QueueDispatcher::class)->run($s['general']);   // ONE run

    expect(app(ParkedWithError::class)->among($ids))->toEqualCanonicalizing($bad, 'the run stopped at the third error although a ticket was served in between')
        ->and(DB::table('tickets')->whereIn('id', [$ids[2], $ids[5]])->whereNotNull('assignee_id')->count())->toBe(2);
});

it('every step starts at the head again: a ticket that comes to the FRONT of the set during a run (a starved one, N-12) is served in that run, behind no parked ticket', function () {
    $s = rgParkScene();
    $parked = rgParkTicket(false);
    $a = rgParkTicket(false);
    $b = rgParkTicket(false);
    $late = rgParkTicket(false);
    foreach ([$parked, $a, $b, $late] as $ticket) {
        expect(app(RoutingPipeline::class)->route($ticket, 'created')['outcome'])->toBe('waiting');
    }
    $queue = $s['general'];
    app(WaitingSets::class)->remove($queue, $late->identifier());   // it "arrives" during the run, below
    foreach ([1, 2, 3] as $n) {
        rgParkAgentOnline($s, $queue);
    }
    app()->instance(AssignmentStrategy::class, new class($parked->identifier(), $late->identifier(), $queue) implements AssignmentStrategy
    {
        private bool $arrived = false;

        public function __construct(private readonly string $bad, private readonly string $late, private readonly string $queue) {}

        public function name(): string
        {
            return 'one-fails-one-arrives';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            if (($ticket['id'] ?? null) === $this->bad) {
                throw new LogicException('assignment step broken for this ticket (fixture)');
            }
            if (! $this->arrived) {
                $this->arrived = true;
                app(WaitingSets::class)->add($this->queue, $this->late, 1);   // the very front: a starved ticket
            }

            return ['candidates' => array_map(static fn (array $r): string => $r['user_id'], $routable), 'note' => 'fixture'];
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);

    app(QueueDispatcher::class)->run($queue);

    $held = DB::table('tickets')->whereIn('id', [$a->identifier(), $b->identifier(), $late->identifier()])->whereNotNull('assignee_id')->pluck('id')->all();
    expect($held)->toContain($late->identifier())
        ->and(count($held))->toBe(3, 'a waiting ticket was skipped although agents were free')
        ->and(app(ParkedWithError::class)->isParked($parked->identifier()))->toBeTrue();
});
