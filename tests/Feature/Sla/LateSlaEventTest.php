<?php

declare(strict_types=1);

use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Sla\Timers\SlaTimers;
use App\Domain\Tickets\Merge\MergeTickets;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Models\Ticket;
use App\Support\Events\EventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-09/FR-10, Doc 06 FS-02, C-09 — the clocks when an event is carried out late
|--------------------------------------------------------------------------
|
| A consumer that fails is tried again. Until then the ticket goes on: somebody answers, the
| status changes, the priority changes. The clocks must stand as if every event had come in
| its turn. The last test runs the same stories in the right order, as after a queue that
| stood still: nothing may be lost there either.
|
| Each step needs its own database time (outbox.occurred_at is the time of the transaction, kept
| to the second), so the fixtures are COMMITTED and every test cleans up its tenant.
*/

afterEach(function (): void {
    lateCleanUp();
});

/** Remembers a committed tenant; without one it removes those that are remembered. */
function lateCleanUp(?string $remember = null): void
{
    /** @var list<string> $tenants */
    static $tenants = [];
    if ($remember !== null) {
        $tenants[] = $remember;

        return;
    }
    cleanupTenants($tenants);
    $tenants = [];
}

function lateCommit(App\Models\Tenant $tenant): void
{
    commitFixtures();
    lateCleanUp($tenant->identifier());
    bindTenant($tenant);
}

/** @return array{tenantId: string, ticket: Ticket, created: string} an open ticket; its ticket.created is NOT carried out yet */
function lateSlaTicket(string $status = 'open', string $retarget = 'keep'): array
{
    [$tenant, , $ticket] = ticketFixture($status);
    app(PolicyWriter::class)->create([
        'name' => 'Fixture late events', 'match_conditions' => [], 'clock_mode' => 'calendar', 'retarget_mode' => $retarget,
        'targets' => [
            'normal' => ['first_response_s' => 600, 'next_response_s' => 900, 'resolution_s' => 86400],
            'high' => ['first_response_s' => 300, 'next_response_s' => 450, 'resolution_s' => 43200],
        ],
        'pause_conditions' => ['pending_customer' => true, 'pending_internal' => false, 'channel_unreachable' => true],
    ], (string) Str::uuid7());
    lateCommit($tenant);

    return ['tenantId' => $tenant->identifier(), 'ticket' => $ticket, 'created' => publishTicketCreated($tenant, $ticket)];
}

/** The same with its clocks armed. */
function lateSlaScene(string $retarget = 'keep'): array
{
    $scene = lateSlaTicket('open', $retarget);
    secondTryRuns(new SlaLifecycleConsumer($scene['created']));
    expect(lateLiveClocks($scene))->toBe(['first_response', 'resolution'], 'fixture failed: the clocks are not armed');

    return $scene;
}

/** @return list<string> */
function lateLiveClocks(array $scene): array
{
    return lateStages($scene)->whereNull('s.cleared_at')->orderBy('s.stage')->pluck('s.stage')->all();
}

function lateStages(array $scene): Illuminate\Database\Query\Builder
{
    return DB::table('sla_instance_stages as s')->join('sla_instances as i', 'i.id', '=', 's.instance_id')->where('i.ticket_id', $scene['ticket']->identifier());
}

/** Does this clock start at the time of that row (a start is kept to the second, or exact)? */
function lateClockStartsWith(array $scene, string $stage, string $messageId): bool
{
    $start = lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', $stage)->value('s.clock_start_at');

    return is_string($start) && DB::selectOne('SELECT abs(extract(epoch FROM (created_at - ?::timestamptz))) <= 0.52 AS near FROM messages WHERE id = ?', [$start, $messageId])->near;
}

function lateMessageEvent(array $scene, string $name, string $messageId): string
{
    return DB::transaction(fn (): string => app(EventPublisher::class)->publish($name, [
        'tenant_id' => $scene['tenantId'], 'message_id' => $messageId, 'conversation_id' => $scene['ticket']->conversation_id,
    ] + ($name === 'message.received' ? ['customer_id' => $scene['ticket']->customer_id, 'kind' => 'text'] : [])));
}

/** @return array{0: string, 1: string} [message id, event id] */
function lateCustomerWrites(array $scene): array
{
    $id = reopenCustomerMessage($scene['tenantId'], $scene['ticket']->conversation_id);

    return [$id, lateMessageEvent($scene, 'message.received', $id)];
}

/** @return array{0: string, 1: string} [message id, event id] */
function lateAgentAnswers(array $scene): array
{
    $id = sentAgentReply($scene['tenantId'], $scene['ticket']->conversation_id);

    return [$id, lateMessageEvent($scene, 'message.sent', $id)];
}

/** One step of the real state machine. @return string its event id */
function lateMove(array $scene, TicketStatus $to): string
{
    app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticket']->identifier()), $to, TransitionContext::system('fixture_late_event'));

    return lateNewest('ticket.status_changed');
}

function latePriority(array $scene, string $from, string $to): string
{
    DB::table('tickets')->where('id', $scene['ticket']->identifier())->update(['priority' => $to]);

    return DB::transaction(fn (): string => app(EventPublisher::class)->publish('ticket.priority_changed', [
        'tenant_id' => $scene['tenantId'], 'ticket_id' => $scene['ticket']->identifier(), 'conversation_id' => $scene['ticket']->conversation_id,
        'old_priority' => $from, 'new_priority' => $to, 'actor_type' => 'staff', 'actor_id' => null,
    ]));
}

function lateNewest(string $name): string
{
    return (string) DB::table('outbox')->where('name', $name)->orderByDesc('id')->value('event_id');
}

/** @return list<array{from: string, until: ?string, reason: string}> the recorded pauses of a live clock */
function latePauses(array $scene, string $stage = 'resolution'): array
{
    return json_decode((string) lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', $stage)->value('s.pauses'), true);
}

/** When the sweep looks at this clock next; null: it does not. */
function lateTimer(string $stageId): ?string
{
    $score = Redis::connection('durable')->zscore(SlaTimers::ZSET, $stageId);

    return is_string($score) || is_float($score) ? (string) $score : null;
}

/** Two events must not share a second: outbox.occurred_at is kept to the second. */
function lateSecondPasses(): void
{
    DB::selectOne('SELECT pg_sleep(1.05)');
}

it('a customer message that is already answered starts no clock', function (): void {
    $scene = lateSlaScene();
    [, $received] = lateCustomerWrites($scene);
    firstTryFails(new SlaLifecycleConsumer($received));

    [, $sent] = lateAgentAnswers($scene);
    secondTryRuns(new SlaLifecycleConsumer($sent));
    expect(lateLiveClocks($scene))->toBe(['resolution']);

    Log::spy();
    secondTryRuns(new SlaLifecycleConsumer($received));
    expect(lateLiveClocks($scene))->toBe(['resolution'], 'the clock of an answered message runs, nobody will ever stop it: a false breach');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $received, 'event' => 'message.received', 'consumer' => 'SlaLifecycleConsumer', 'ticket_id' => $scene['ticket']->identifier()]);
});

it('a customer message that is older than the ticket starts no next_response clock on it (first_response is its clock)', function (): void {
    [$tenant] = ticketFixture('open');
    $conversation = anotherConversation($tenant->identifier(), 'older');
    lateCommit($tenant);
    $messageId = reopenCustomerMessage($tenant->identifier(), $conversation->identifier());
    $scene = ['tenantId' => $tenant->identifier(), 'ticket' => (object) ['conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id]];
    $received = lateMessageEvent($scene, 'message.received', $messageId);
    firstTryFails(new SlaLifecycleConsumer($received));

    app(PolicyWriter::class)->create(['name' => 'Fixture older', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 60, 'resolution_s' => 86400]]], (string) Str::uuid7());
    [$ticket] = inboxTicketRow($tenant->identifier(), $conversation);
    $scene['ticket'] = $ticket;
    secondTryRuns(new SlaLifecycleConsumer(publishTicketCreated($tenant, $ticket)));

    secondTryRuns(new SlaLifecycleConsumer($received));
    expect(lateLiveClocks($scene))->toBe(['first_response', 'resolution']);
});

it('a reply that is carried out late stops the clock of the message it answered, and the newer question keeps a clock of its own', function (): void {
    $scene = lateSlaScene();
    [, $first] = lateCustomerWrites($scene);
    secondTryRuns(new SlaLifecycleConsumer($first));
    [, $sent] = lateAgentAnswers($scene);
    firstTryFails(new SlaLifecycleConsumer($sent));

    lateSecondPasses();
    [$question, $second] = lateCustomerWrites($scene);
    secondTryRuns(new SlaLifecycleConsumer($second));   // the first clock still runs, so this one starts none (EC-02)
    secondTryRuns(new SlaLifecycleConsumer($sent));

    expect(lateLiveClocks($scene))->toBe(['next_response', 'resolution'], 'the newer question has no clock: nobody would be warned')
        ->and(lateClockStartsWith($scene, 'next_response', $question))->toBeTrue('its clock starts at another message');
});

it('"waiting for the customer" carried out after the ticket went on: the pause has its end, the clock runs', function (): void {
    $scene = lateSlaScene();
    $paused = lateMove($scene, TicketStatus::PendingCustomer);
    firstTryFails(new SlaLifecycleConsumer($paused));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Open)));
    secondTryRuns(new SlaLifecycleConsumer($paused));

    expect(latePauses($scene))->toHaveCount(1)
        ->and(latePauses($scene)[0]['until'])->not->toBeNull('the clock of an OPEN ticket is stopped for ever: nobody would be warned');
});

it('"the customer answered" carried out after the ticket waits again: the clock stands still', function (): void {
    $scene = lateSlaScene();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::PendingCustomer)));
    lateSecondPasses();
    $resumed = lateMove($scene, TicketStatus::Open);
    firstTryFails(new SlaLifecycleConsumer($resumed));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::PendingCustomer)));
    secondTryRuns(new SlaLifecycleConsumer($resumed));

    $pauses = latePauses($scene);
    expect(array_column($pauses, 'until'))->toHaveCount(2)
        ->and($pauses[0]['until'])->not->toBeNull()
        ->and($pauses[1]['until'])->toBeNull('the clock runs while the ticket waits for the customer: a false breach')
        ->and($pauses[1]['from'] > $pauses[0]['until'])->toBeTrue();
});

it('"resolved" carried out after a reopen: the open ticket has a resolution clock, from the reopen', function (): void {
    $scene = lateSlaScene();
    $resolved = lateMove($scene, TicketStatus::Resolved);
    firstTryFails(new SlaLifecycleConsumer($resolved));
    lateSecondPasses();
    $reopened = lateMove($scene, TicketStatus::Open);
    secondTryRuns(new SlaLifecycleConsumer($reopened));
    secondTryRuns(new SlaLifecycleConsumer($resolved));

    expect(lateLiveClocks($scene))->toContain('resolution')
        ->and(lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', 'resolution')->value('s.clock_start_at'))
        ->toBe(DB::table('outbox')->where('event_id', $reopened)->value('occurred_at'));
});

it('a reopen carried out after the ticket was resolved again starts no resolution clock', function (): void {
    $scene = lateSlaScene();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    $reopened = lateMove($scene, TicketStatus::Open);
    firstTryFails(new SlaLifecycleConsumer($reopened));
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    secondTryRuns(new SlaLifecycleConsumer($reopened));

    expect(lateLiveClocks($scene))->toBe(['first_response'], 'a resolved ticket would be reported as breached');
});

it('an old priority carried out after the newer one does not change the target', function (): void {
    $scene = lateSlaScene('retarget_remaining');
    $high = latePriority($scene, 'normal', 'high');
    firstTryFails(new SlaLifecycleConsumer($high));
    secondTryRuns(new SlaLifecycleConsumer(latePriority($scene, 'high', 'normal')));

    Log::spy();
    secondTryRuns(new SlaLifecycleConsumer($high));
    expect(lateRemaining($scene))->toBeGreaterThan(590.0, 'the ticket has the normal priority and the short target of "high"');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken' && $context['event'] === 'ticket.priority_changed');
});

it('high, normal, high again, the first one late: the target is shortened once, not twice', function (): void {
    $scene = lateSlaTicket('open', 'retarget_remaining');
    DB::table('outbox')->where('event_id', $scene['created'])->update(['occurred_at' => DB::raw("clock_timestamp() - interval '300 seconds'")]);   // half of the first target is used
    secondTryRuns(new SlaLifecycleConsumer($scene['created']));
    $high = latePriority($scene, 'normal', 'high');
    firstTryFails(new SlaLifecycleConsumer($high));
    secondTryRuns(new SlaLifecycleConsumer(latePriority($scene, 'high', 'normal')));
    secondTryRuns(new SlaLifecycleConsumer(latePriority($scene, 'normal', 'high')));
    $before = lateRemaining($scene);
    secondTryRuns(new SlaLifecycleConsumer($high));

    expect(abs(lateRemaining($scene) - $before))->toBeLessThan(5.0);
});

/** Seconds left on the first_response clock, from the row. */
function lateRemaining(array $scene): float
{
    return (float) lateStages($scene)->where('s.stage', 'first_response')->selectRaw('extract(epoch FROM (s.target_at - clock_timestamp())) AS left')->value('left');
}

it('ticket.created carried out after the answer and the resolution: no clock runs', function (): void {
    $scene = lateSlaTicket();
    firstTryFails(new SlaLifecycleConsumer($scene['created']));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateAgentAnswers($scene)[1]));
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    secondTryRuns(new SlaLifecycleConsumer($scene['created']));

    expect(lateLiveClocks($scene))->toBe([]);
});

it('ticket.created carried out after the answer and a new question, while the ticket waits: the question has its clock, and it is paused', function (): void {
    $scene = lateSlaTicket();
    firstTryFails(new SlaLifecycleConsumer($scene['created']));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateAgentAnswers($scene)[1]));
    lateSecondPasses();
    [$question, $received] = lateCustomerWrites($scene);
    secondTryRuns(new SlaLifecycleConsumer($received));
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::PendingCustomer)));
    secondTryRuns(new SlaLifecycleConsumer($scene['created']));

    expect(lateLiveClocks($scene))->toBe(['next_response', 'resolution'])
        ->and(lateClockStartsWith($scene, 'next_response', $question))->toBeTrue()
        ->and(array_column(latePauses($scene), 'until'))->toBe([null])
        ->and(array_column(latePauses($scene, 'next_response'), 'until'))->toBe([null]);
});

it('after a queue that stood still everything comes late but in order: pauses, clocks and targets are the same', function (): void {
    $scene = lateSlaTicket();
    $events = [$scene['created']];
    lateSecondPasses();
    $events[] = lateCustomerWrites($scene)[1];
    lateSecondPasses();
    $events[] = lateAgentAnswers($scene)[1];
    $events[] = lateMove($scene, TicketStatus::PendingCustomer);
    lateSecondPasses();
    $events[] = lateMove($scene, TicketStatus::Open);
    lateSecondPasses();
    $events[] = lateMove($scene, TicketStatus::Resolved);
    $events[] = lateMove($scene, TicketStatus::Open);
    lateSecondPasses();
    [$question, $events[]] = lateCustomerWrites($scene);
    foreach ($events as $event) {
        secondTryRuns(new SlaLifecycleConsumer($event));
    }

    expect(lateLiveClocks($scene))->toBe(['next_response', 'resolution'])
        ->and(lateClockStartsWith($scene, 'next_response', $question))->toBeTrue()
        ->and(latePauses($scene))->toBe([], 'the resolution clock of the reopen carries an old pause');
    $old = json_decode((string) lateStages($scene)->whereNotNull('s.cleared_at')->where('s.stage', 'resolution')->sole('s.pauses')->pauses, true);
    expect($old)->toHaveCount(1)->and($old[0]['until'] > $old[0]['from'])->toBeTrue('the time the ticket waited for the customer is lost');

    // And the whole row of events a second time (C-09): no clock starts anew, nothing moves.
    $rows = lateStages($scene)->whereNull('s.cleared_at')->orderBy('s.stage')->get(['s.id', 's.stage', 's.clock_start_at', 's.target_at', 's.pauses'])->all();
    foreach ($events as $event) {
        secondTryRuns(new SlaLifecycleConsumer($event));
    }
    expect(lateStages($scene)->whereNull('s.cleared_at')->orderBy('s.stage')->get(['s.id', 's.stage', 's.clock_start_at', 's.target_at', 's.pauses'])->all())->toEqual($rows);
});

it('"waiting for the customer" carried out late, or a second time, does not stop the clock of a question that came after it', function (): void {
    $scene = lateSlaScene();
    $waits = lateMove($scene, TicketStatus::PendingCustomer);
    firstTryFails(new SlaLifecycleConsumer($waits));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateCustomerWrites($scene)[1]));
    foreach (['late', 'again'] as $time) {
        secondTryRuns(new SlaLifecycleConsumer($waits));
        expect(latePauses($scene, 'next_response'))->toBe([], 'the customer waits for an answer and nobody would be warned ('.$time.')')
            ->and(array_column(latePauses($scene), 'until'))->toBe([null]);
    }
});

it('a question carried out after the ticket was set to wait: its clock is paused, as in the right order', function (string $late): void {
    $scene = lateSlaScene();
    $reply = lateAgentAnswers($scene)[1];
    if ($late === 'question') {
        secondTryRuns(new SlaLifecycleConsumer($reply));
    }
    [, $question] = lateCustomerWrites($scene);
    firstTryFails(new SlaLifecycleConsumer($late === 'question' ? $question : $reply));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::PendingCustomer)));
    secondTryRuns(new SlaLifecycleConsumer($late === 'question' ? $question : $reply));

    expect(lateLiveClocks($scene))->toBe(['next_response', 'resolution'])
        ->and(array_column(latePauses($scene, 'next_response'), 'until'))->toBe([null], 'the clock runs while the ticket waits for the customer: a false breach');
})->with(['question', 'reply before it']);

it('a reopen that comes late: the message that reopened the ticket has its clock', function (): void {
    $scene = lateSlaScene();
    secondTryRuns(new SlaLifecycleConsumer(lateAgentAnswers($scene)[1]));
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    [$message, $received] = lateCustomerWrites($scene);
    secondTryRuns(new SlaLifecycleConsumer($received));   // the reopen is not carried out yet: no open ticket
    expect(lateLiveClocks($scene))->toBe([]);
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Open)));

    expect(lateLiveClocks($scene))->toBe(['next_response', 'resolution'])
        ->and(lateClockStartsWith($scene, 'next_response', $message))->toBeTrue();
});

it('a breach stays the one breach when an old "resolved" is carried out late: the clock of the reopen is not started anew', function (): void {
    $scene = lateSlaScene();
    $resolved = lateMove($scene, TicketStatus::Resolved);
    firstTryFails(new SlaLifecycleConsumer($resolved));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Open)));
    $clock = lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', 'resolution')->value('s.id');
    DB::table('sla_instance_stages')->where('id', $clock)->update(['warned' => true, 'breached' => true]);
    secondTryRuns(new SlaLifecycleConsumer($resolved));

    expect(lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', 'resolution')->pluck('s.id')->all())->toBe([$clock], 'a second clock would report the same breach again');
});

it('waits, goes on, waits again within one second: the ticket waits, and so do its clocks', function (): void {
    $scene = lateSlaScene();
    $changes = DB::transaction(fn (): array => array_map(fn (TicketStatus $to): string => lateMove($scene, $to), [TicketStatus::PendingCustomer, TicketStatus::Open, TicketStatus::PendingCustomer]));
    expect(DB::table('outbox')->whereIn('event_id', $changes)->distinct()->count('occurred_at'))->toBe(1);
    foreach ($changes as $change) {
        secondTryRuns(new SlaLifecycleConsumer($change));
        expect(in_array(null, array_column(latePauses($scene), 'until'), true))->toBeTrue('the clock runs while the ticket waits for the customer: a false breach');
    }
});

it('an old waiting time that is carried out during a newer one is counted too', function (): void {
    $scene = lateSlaScene();
    $first = lateMove($scene, TicketStatus::PendingCustomer);
    firstTryFails(new SlaLifecycleConsumer($first));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Open)));
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::PendingCustomer)));
    secondTryRuns(new SlaLifecycleConsumer($first));

    $pauses = latePauses($scene);
    expect($pauses)->toHaveCount(2)
        ->and($pauses[0]['until'] > $pauses[0]['from'])->toBeTrue()
        ->and($pauses[1]['until'])->toBeNull();
});

it('only a reply that went out is an answer: the clock of the question starts, also late', function (array $reply): void {
    $scene = lateSlaScene();
    [, $received] = lateCustomerWrites($scene);
    firstTryFails(new SlaLifecycleConsumer($received));
    sentAgentReply($scene['tenantId'], $scene['ticket']->conversation_id, $reply);
    secondTryRuns(new SlaLifecycleConsumer($received));

    expect(lateLiveClocks($scene))->toBe(['first_response', 'next_response', 'resolution']);
})->with(['queued' => [['delivery_state' => 'queued']], 'failed' => [['delivery_state' => 'failed_final']], 'a note' => [['kind' => 'note', 'is_internal' => true]]]);

it('a late reply starts no clock for a message that needs none', function (string $case): void {
    $scene = lateSlaScene();
    [, $sent] = lateAgentAnswers($scene);
    firstTryFails(new SlaLifecycleConsumer($sent));
    [$message] = lateCustomerWrites($scene);
    if ($case === 'the ticket is resolved') {
        secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    } else {
        DB::connection('pgsql_platform')->table('messages')->where('id', $message)->update(['quarantined' => true]);
    }
    secondTryRuns(new SlaLifecycleConsumer($sent));

    expect(lateLiveClocks($scene))->not->toContain('next_response');
})->with(['the ticket is resolved', 'the message is held back']);

it('two customer messages, the first one late: the clock runs from the first one', function (): void {
    $scene = lateSlaScene();
    [$first, $received] = lateCustomerWrites($scene);
    firstTryFails(new SlaLifecycleConsumer($received));
    lateSecondPasses();
    lateSecondPasses();
    secondTryRuns(new SlaLifecycleConsumer(lateCustomerWrites($scene)[1]));
    secondTryRuns(new SlaLifecycleConsumer($received));

    expect(lateLiveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'])
        ->and(lateClockStartsWith($scene, 'next_response', $first))->toBeTrue('the customer waits longer than the clock says');
});

it('an undone merge is no reopen: the resolution clock goes on, also after an earlier resolve and reopen', function (bool $reopenedBefore): void {
    $scene = lateSlaScene();
    $events = $reopenedBefore ? [lateMove($scene, TicketStatus::Resolved), lateMove($scene, TicketStatus::Open)] : [];
    foreach ($events as $event) {
        secondTryRuns(new SlaLifecycleConsumer($event));
    }
    $clock = fn (): array => lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', 'resolution')->pluck('s.id')->all();
    $running = $clock();
    lateSecondPasses();
    [$target] = inboxTicketRow($scene['tenantId'], anotherConversation($scene['tenantId'], 'merge-', $scene['ticket']->customer_id), 'open');
    $actor = ticketActor(['tickets.merge', 'tickets.view'], 'Fixture Merger');
    app(MergeTickets::class)->merge([Ticket::query()->findOrFail($scene['ticket']->identifier())], Ticket::query()->findOrFail($target->identifier()), $actor);
    $events[] = lateNewest('ticket.status_changed');
    app(App\Domain\Tickets\Merge\UnmergeTicket::class)->unmerge(Ticket::query()->findOrFail($scene['ticket']->identifier()), $actor);
    $events[] = lateNewest('ticket.status_changed');
    foreach ($events as $event) {
        secondTryRuns(new SlaLifecycleConsumer($event));
    }

    expect($running)->toHaveCount(1)->and($clock())->toBe($running, 'the undone merge gave the ticket a new full resolution time');
})->with(['never resolved' => [false], 'reopened before, everything a second time' => [true]]);

it('a reopened ticket beside a newer open one of the same chat gets no reply clock: replies count for the newer one', function (): void {
    $scene = lateSlaScene();
    secondTryRuns(new SlaLifecycleConsumer(lateAgentAnswers($scene)[1]));
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Resolved)));
    machineClosedTicket(App\Models\Conversation::query()->findOrFail($scene['ticket']->conversation_id), 'open');
    DB::table('tickets')->where('conversation_id', $scene['ticket']->conversation_id)->where('id', '<>', $scene['ticket']->identifier())->update(['linked_work' => true]);
    DB::table('conversations')->where('id', $scene['ticket']->conversation_id)->update(['open_ticket_id' => null]);
    lateCustomerWrites($scene);
    secondTryRuns(new SlaLifecycleConsumer(lateMove($scene, TicketStatus::Open)));

    expect(lateLiveClocks($scene))->toBe(['resolution']);
});

it('a timer is set only when its clock is stored: the sweep would drop it for good', function (): void {
    $scene = lateSlaScene();
    [, $received] = lateCustomerWrites($scene);
    $id = static fn (): ?string => lateStages($scene)->whereNull('s.cleared_at')->where('s.stage', 'next_response')->value('s.id');
    $early = [];
    Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use ($id, &$early): void {
        $early[] = $id() === null ? null : lateTimer((string) $id());
    });
    secondTryRuns(new SlaLifecycleConsumer($received));

    expect($early)->not->toBe([])
        ->and($early[0])->toBeNull('the timer was there before its clock')
        ->and($id())->not->toBeNull()
        ->and(lateTimer((string) $id()))->not->toBeNull();
});

it('one change of a ticket\'s clocks at a time, whatever road it comes by', function (string $event): void {
    $scene = lateSlaScene();
    $ticketId = $scene['ticket']->identifier();
    if ($event === 'reply window') {
        DB::table('conversations')->where('id', $scene['ticket']->conversation_id)->update(['reply_window_state' => 'expired']);
        $eventId = DB::transaction(fn (): string => app(EventPublisher::class)->publish('telegram.window.expired', ['tenant_id' => $scene['tenantId'], 'conversation_id' => $scene['ticket']->conversation_id, 'expires_at' => '2026-12-30T00:00:00Z']));
    } else {
        $eventId = lateMove($scene, TicketStatus::PendingCustomer);
    }
    $free = [];
    DB::listen(function ($query) use ($ticketId, &$free): void {
        if ($query->connectionName === 'pgsql' && str_starts_with($query->sql, 'update "sla_instance_stages" set "pauses"')) {
            $free[] = DB::connection('pgsql_platform')->selectOne('SELECT pg_try_advisory_xact_lock(?, hashtext(?)) AS free', [0x736C6163, $ticketId])->free;
        }
    });
    secondTryRuns(new SlaLifecycleConsumer($eventId));

    expect(array_unique($free))->toBe([false], 'two changes side by side would each write over the other one');
})->with(['status', 'reply window']);
