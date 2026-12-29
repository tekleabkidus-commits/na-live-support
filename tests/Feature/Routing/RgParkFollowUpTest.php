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
| 1. A ticket whose routing fails does not stay at the head of the waiting set: the dispatcher
|    takes it out and serves the next ticket. It stays in its queue for a person.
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

it('FS-04 never looping: a ticket whose routing fails every time leaves the head — the next ticket is served, no new error row per event, and the parked state can be asked', function (bool $rgFlag) {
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
        ->and(app(WaitingSets::class)->position($queue, $bad->identifier()))->toBeNull('the parked ticket is still at the head of the waiting set')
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
    app(App\Domain\Tickets\Placement\PlaceInQueue::class)->place($b, $s['paymentsQueue'], null, 'fixture');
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
        ->and(app(WaitingSets::class)->head($s['general'], 10))->toBe(array_slice($ids, 3), 'the tickets behind the brake are still waiting, in order');
});
