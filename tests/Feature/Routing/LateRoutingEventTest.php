<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Restructure\DeleteQueueWizard;
use App\Domain\Org\Restructure\ReferenceInventory;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Rescue\HeartbeatRescue;
use App\Domain\Routing\Rescue\RescueTimers;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Routing\RescueConsumer;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-07/FR-16/EC-08/BR-02, C-09 — routing events that are carried out late
|--------------------------------------------------------------------------
|
| The first try fails, something newer happens and is carried out, the second try runs.
| What the rows say NOW decides, not what the old event says.
*/

/** @return array{tenantId: string, admin: User, ticket: Ticket, payments: string, general: string} a new ticket without a department */
function lateRoutingScene(): array
{
    $tenantId = createTenant()->identifier();
    app(OrganizationSeeder::class)->seed();
    $admin = ticketActor(['org.queues.manage', 'tickets.department.change', 'tickets.view', 'tickets.assign', 'tickets.status.change', 'tickets.reopen'], 'Fixture Late Admin');
    [, $conversation] = conversationFixture();

    return [
        'tenantId' => $tenantId, 'admin' => $admin,
        'ticket' => app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent)),
        'payments' => (string) DB::table('departments')->where('slug', 'payments')->value('id'),
        'general' => (string) DB::table('departments')->where('slug', 'general')->value('id'),
    ];
}

function lateTransfer(array $scene, string $departmentId): TicketTransferredRouter
{
    app(TransferTicket::class)->transfer(Ticket::query()->findOrFail($scene['ticket']->identifier()), $departmentId, $scene['admin']);

    return new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
}

function lateQueueOf(array $scene): ?string
{
    return DB::table('tickets')->where('id', $scene['ticket']->identifier())->value('queue_id');
}

function lateDefaultQueue(string $departmentId): string
{
    return (string) DB::table('departments')->where('id', $departmentId)->value('default_queue_id');
}

it('a transfer carried out after a newer transfer moves nothing: the ticket stays in the newer department\'s queue', function (): void {
    $scene = lateRoutingScene();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    secondTryRuns(lateTransfer($scene, $scene['general']));
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));

    Log::spy();
    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']), 'the ticket of one department waits in the queue of another')
        ->and(DB::table('routing_decisions')->where('ticket_id', $scene['ticket']->identifier())->count())->toBe(1);
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $old->eventId, 'event' => 'ticket.transferred', 'consumer' => 'TicketTransferredRouter', 'ticket_id' => $scene['ticket']->identifier()]);
});

it('a late transfer that is still the newest one is carried out', function (): void {
    $scene = lateRoutingScene();
    $transfer = lateTransfer($scene, $scene['payments']);
    firstTryFails($transfer);
    secondTryRuns($transfer);

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['payments']));

    secondTryRuns(lateTransfer($scene, $scene['general']));   // and the next one, from queue to queue
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
});

it('N-11: a gambling-help ticket stays in its queue, whatever old transfer is carried out', function (): void {
    $scene = lateRoutingScene();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    $newer = lateTransfer($scene, $scene['general']);
    DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => true]);
    secondTryRuns($newer);
    $queue = lateQueueOf($scene);
    expect(DB::table('queues')->where('id', $queue)->value('is_rg'))->toBeTrue('fixture failed: the ticket is not in the help queue');

    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe($queue);
});

/** The gambling-help queue and its department. @return array{queue: string, department: string} */
function lateHelpQueue(): array
{
    $row = DB::table('queues')->where('is_rg', true)->whereNull('deleted_at')->first(['id', 'department_id']);

    return ['queue' => (string) $row->id, 'department' => (string) $row->department_id];
}

it('N-11: a person moves the ticket to the gambling-help team; the older transfer, carried out later, does not take it out again', function (): void {
    $scene = lateRoutingScene();
    $help = lateHelpQueue();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    secondTryRuns(lateTransfer($scene, $help['department']));   // no mark on the customer: only this move says it
    expect(lateQueueOf($scene))->toBe($help['queue'], 'fixture failed: the ticket is not in the help queue');

    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe($help['queue'], 'the gambling-help ticket left its queue');
});

it('N-11: no transfer event takes a ticket out of the gambling-help queue, also when the department is still the one it names', function (string $how): void {
    $scene = lateRoutingScene();
    $help = lateHelpQueue();
    $transfer = lateTransfer($scene, $scene['payments']);
    firstTryFails($transfer);
    if ($how === 'the mark was set, then cleared') {
        DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => true]);
        app(RoutingPipeline::class)->route($scene['ticket']->fresh(), 'created', ['explicit_department_id' => $scene['payments']]);
        DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => false]);
    } elseif ($how === 'its own department has another default queue') {
        DB::table('departments')->where('id', $help['department'])->update(['default_queue_id' => app(QueueWriter::class)->create($help['department'], 'Fixture second', $scene['admin']->identifier())]);
        app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $help['department'], $scene['admin'], $help['queue']);
        $transfer = new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
    } else {
        // Doc 11 FR-18: a restructure gives the ticket a new department and leaves it in its queue.
        app(PlaceInQueue::class)->place($scene['ticket']->fresh(), $help['queue'], null, 'fixture', Move::RoutingRun);
        app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['general'], $scene['admin'], $help['queue'], Move::Restructure);
        $transfer = new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
    }
    expect(lateQueueOf($scene))->toBe($help['queue'], 'fixture failed: the ticket is not in the help queue');

    secondTryRuns($transfer);
    expect(lateQueueOf($scene))->toBe($help['queue'], 'the gambling-help ticket left its queue');
})->with(['the mark was set, then cleared', 'a restructure kept it there', 'its own department has another default queue']);

it('a transfer that names a queue leaves the ticket in it, also when the department has another default queue', function (bool $capitals): void {
    $scene = lateRoutingScene();
    $chosen = app(QueueWriter::class)->create($scene['payments'], 'Fixture chosen', $scene['admin']->identifier());
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['payments'], $scene['admin'], $capitals ? strtoupper($chosen) : $chosen);
    secondTryRuns(new TicketTransferredRouter(relayOutboxRow('ticket.transferred')));

    expect(lateQueueOf($scene))->toBe($chosen);
})->with(['as it is' => false, 'its id in capital letters' => true]);

/** A second queue of the department; with a tag, tickets that carry it go there (Doc 11 FR-08 step 2). */
function lateSecondQueue(array $scene, string $departmentId, ?string $tag = null): string
{
    $queue = app(QueueWriter::class)->create($departmentId, 'Fixture second queue', $scene['admin']->identifier());
    if ($tag !== null) {
        app(QueueWriter::class)->update($queue, ['routing_tags' => [$tag]], $scene['admin']->identifier());
        DB::table('tickets')->where('id', $scene['ticket']->identifier())->update(['tags' => '{'.$tag.'}']);
    }

    return $queue;
}

it('a transfer without a queue follows the ticket\'s tag, also when the ticket is in that department already', function (string $by): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, $scene['general']));
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
    $tagged = lateSecondQueue($scene, $scene['general'], 'fixture-tag');

    if ($by === 'a rule') {
        app(TransferTicket::class)->transferBySystem($scene['ticket']->fresh(), $scene['general'], 'rule:fixture');
        secondTryRuns(new TicketTransferredRouter(relayOutboxRow('ticket.transferred')));
    } else {
        secondTryRuns(lateTransfer($scene, $scene['general']));
    }

    expect(lateQueueOf($scene))->toBe($tagged);
})->with(['a rule', 'staff']);

it('away and back, both carried out late: the ticket is in the department\'s default queue, as in the right order', function (): void {
    $scene = lateRoutingScene();
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['general'], $scene['admin'], lateSecondQueue($scene, $scene['general']));
    $events = [lateTransfer($scene, $scene['payments']), lateTransfer($scene, $scene['general'])];
    foreach ($events as $event) {
        secondTryRuns($event);
    }

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
});

it('a named queue counts only while the ticket still lies there; an event of before, which names none, is routed by the order of Doc 11 FR-08', function (string $how): void {
    $scene = lateRoutingScene();
    $named = lateSecondQueue($scene, $scene['general']);
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['general'], $scene['admin'], $named);
    $event = relayOutboxRow('ticket.transferred');
    if ($how === 'moved since') {
        app(PlaceInQueue::class)->place($scene['ticket']->fresh(), lateDefaultQueue($scene['general']), null, 'fixture', Move::RoutingRun);
    } else {
        $event = inboxSeedEvent('ticket.transferred', array_diff_key((array) json_decode((string) DB::table('events')->where('id', $event)->value('payload'), true), ['named_queue_id' => true]));
    }
    secondTryRuns(new TicketTransferredRouter($event));

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
})->with(['moved since', 'an event of before']);

it('the queue that the delete wizard chose is kept', function (): void {
    $scene = lateRoutingScene();
    $gone = lateSecondQueue($scene, $scene['payments']);
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['payments'], $scene['admin'], $gone);
    $target = lateSecondQueue($scene, $scene['general']);
    $references = app(ReferenceInventory::class);
    app(DeleteQueueWizard::class)->execute($gone, ['target_queue_id' => $target], $references->confirmationFor($references->ticketsOfQueue($gone)), $scene['admin']);
    expect(lateQueueOf($scene))->toBe($target, 'fixture failed: the wizard did not move the ticket');
    secondTryRuns(new TicketTransferredRouter(relayOutboxRow('ticket.transferred')));

    expect(lateQueueOf($scene))->toBe($target);
});

/** Runs a rule's actions as the engine does, one after the other; the events they write wait. @return TicketTransferredRouter the first transfer's event */
function lateRule(array $scene, array ...$actions): TicketTransferredRouter
{
    $ran = array_column(runChain(automationActionScene(Tenant::query()->findOrFail($scene['tenantId']), $scene['ticket'], $actions), $actions), 'outcome');
    expect($ran)->toBe(array_fill(0, count($actions), 'ok'), 'fixture failed: an action was refused');

    return new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
}

it('a rule that transfers and assigns to a queue of that department: the ticket stays in the queue, also when the rule runs again', function (): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, $scene['general']));
    $chosen = lateSecondQueue($scene, $scene['general']);
    foreach (['the first time', 'again: it lies there already', 'and again'] as $time) {
        $transfer = lateRule($scene, ['type' => 'transfer_department', 'department_id' => $scene['general']], ['type' => 'assign', 'queue_id' => $chosen]);
        expect(lateQueueOf($scene))->toBe($chosen, 'fixture failed: '.$time);
        secondTryRuns($transfer);
        secondTryRuns($transfer);   // the same event twice changes nothing

        expect(lateQueueOf($scene))->toBe($chosen, $time);
    }
});

it('a queue that a rule chose before the transfer is not kept: the order of Doc 11 FR-08 decides', function (): void {
    $scene = lateRoutingScene();
    $chosen = lateSecondQueue($scene, $scene['general']);
    $rule = lateRule($scene, ['type' => 'transfer_department', 'department_id' => $scene['general']], ['type' => 'assign', 'queue_id' => $chosen]);
    secondTryRuns($rule);
    expect(lateQueueOf($scene))->toBe($chosen, 'fixture failed');
    secondTryRuns(lateTransfer($scene, $scene['general']));

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
});

it('two rules transfer to one department, the second one names the queue: the ticket stays in it, in whatever order the events come', function (bool $liesThere, bool $newerFirst): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, $scene['general']));
    $named = lateSecondQueue($scene, $scene['general']);
    if ($liesThere) {
        app(PlaceInQueue::class)->place($scene['ticket']->fresh(), $named, null, 'fixture', Move::RoutingRun);
    }
    $events = [
        lateRule($scene, ['type' => 'transfer_department', 'department_id' => $scene['general']]),
        lateRule($scene, ['type' => 'transfer_department', 'department_id' => $scene['general'], 'queue_id' => $named]),
    ];
    foreach ($newerFirst ? array_reverse($events) : $events as $event) {
        secondTryRuns($event);
    }

    expect(lateQueueOf($scene))->toBe($named);
})->with(['it is moved there' => false, 'it lies there already' => true])->with(['in order' => false, 'the newer one first' => true]);

it('a transfer that names no queue comes after one that named it: the order of Doc 11 FR-08 decides, in whatever order the events come', function (bool $newerFirst): void {
    $scene = lateRoutingScene();
    $named = lateSecondQueue($scene, $scene['general']);
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['general'], $scene['admin'], $named);
    $events = [new TicketTransferredRouter(relayOutboxRow('ticket.transferred')), lateTransfer($scene, $scene['general'])];
    foreach ($newerFirst ? array_reverse($events) : $events as $event) {
        secondTryRuns($event);
    }

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
})->with(['in order' => false, 'the newer one first' => true]);

it('the delete wizard moves the ticket inside its department right after a transfer: the ticket stays where the wizard put it', function (bool $relayed): void {
    $scene = lateRoutingScene();
    $gone = lateSecondQueue($scene, $scene['general']);
    app(PlaceInQueue::class)->place($scene['ticket']->fresh(), $gone, null, 'fixture', Move::RoutingRun);
    $transfer = lateTransfer($scene, $scene['general']);
    $target = app(QueueWriter::class)->create($scene['general'], 'Fixture third queue', $scene['admin']->identifier());
    $references = app(ReferenceInventory::class);
    app(DeleteQueueWizard::class)->execute($gone, ['target_queue_id' => $target], $references->confirmationFor($references->ticketsOfQueue($gone)), $scene['admin']);
    expect(lateQueueOf($scene))->toBe($target, 'fixture failed: the wizard did not move the ticket');
    if ($relayed) {
        expect(DB::table('outbox')->where('event_id', relayOutboxRow('ticket.waiting'))->update(['relayed_at' => DB::raw('clock_timestamp()')]))->toBe(1);
    }
    secondTryRuns($transfer);

    expect(lateQueueOf($scene))->toBe($target);
})->with(['the wizard\'s event waits in the outbox' => false, 'the relay was there already' => true]);

it('a rule that adds a tag and transfers inside the department: the ticket goes to the tag\'s queue, and a second try finds its own placement and changes nothing', function (): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, $scene['general']));
    $tagged = app(QueueWriter::class)->create($scene['general'], 'Fixture tagged', $scene['admin']->identifier());
    app(QueueWriter::class)->update($tagged, ['routing_tags' => ['fixture-tag']], $scene['admin']->identifier());
    $transfer = lateRule($scene, ['type' => 'add_tags', 'tags' => ['fixture-tag']], ['type' => 'transfer_department', 'department_id' => $scene['general']]);
    foreach (['once', 'twice'] as $time) {
        secondTryRuns($transfer);
        expect(lateQueueOf($scene))->toBe($tagged, $time);
        DB::table('tickets')->where('id', $scene['ticket']->identifier())->update(['tags' => '{}']);   // the tag alone does not hold it there
    }
});

it('a transfer whose department id was written in capital letters is carried out', function (): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, strtoupper($scene['payments'])));

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['payments']));
});

it('two transfer events of one ticket are carried out one after the other, never at the same moment', function (): void {
    $scene = lateRoutingScene();
    $transfer = lateTransfer($scene, $scene['payments']);
    $free = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$free, $scene): void {
        if (str_contains($sql, 'routing_decisions')) {
            $free[] = (bool) DB::connection('pgsql_migrator')->selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS free', [TicketTransferredRouter::ONE_AT_A_TIME, $scene['ticket']->identifier()])->free;
        }
    });
    secondTryRuns($transfer);

    expect($free)->not->toBe([])->and($free)->not->toContain(true)
        ->and((bool) DB::connection('pgsql_migrator')->selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS free', [TicketTransferredRouter::ONE_AT_A_TIME, $scene['ticket']->identifier()])->free)->toBeTrue('the lock is not given back');
    DB::connection('pgsql_migrator')->select('SELECT pg_advisory_unlock_all()');
});

/** An agent who holds one open ticket. @return array{tenantId: string, admin: User, agent: User, ticket: Ticket} */
function lateRescueScene(): array
{
    $scene = lateRoutingScene();
    $agent = ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change', 'tickets.reopen'], 'Fixture Late Agent');
    app(AssignTicket::class)->assign($scene['ticket'], $agent, $scene['admin']);

    return ['tenantId' => $scene['tenantId'], 'admin' => $scene['admin'], 'agent' => $agent, 'ticket' => $scene['ticket']];
}

function lateStatus(array $scene, string $status): RescueConsumer
{
    app(AgentStatus::class)->set($scene['agent'], $status);

    return new RescueConsumer(relayOutboxRow('agent.status_changed'));
}

function lateConnectionLost(array $scene): RescueConsumer
{
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $scene['tenantId'], $scene['agent']->identifier()));
    expect(app(AgentStatus::class)->current($scene['agent']->identifier())['reason'])->toBe('heartbeat_lost');

    return new RescueConsumer(relayOutboxRow('agent.status_changed'));
}

function lateRescueTimer(array $scene): ?int
{
    return app(RescueTimers::class)->score($scene['tenantId'], HeartbeatRescue::KIND, $scene['agent']->identifier());
}

it('"online" carried out after the connection was lost keeps the rescue timer', function (): void {
    $scene = lateRescueScene();
    $online = lateStatus($scene, 'online');
    firstTryFails($online);
    secondTryRuns(lateConnectionLost($scene));
    $deadline = lateRescueTimer($scene);
    expect($deadline)->not->toBeNull();

    Log::spy();
    secondTryRuns($online);
    expect(lateRescueTimer($scene))->toBe($deadline, 'the agent is gone and nobody will be told about the tickets they hold');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $online->eventId, 'event' => 'agent.status_changed', 'consumer' => 'RescueConsumer', 'user_id' => $scene['agent']->identifier()]);
});

it('"connection lost" carried out after the agent is back starts no rescue timer', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'online'));
    $lost = lateConnectionLost($scene);
    firstTryFails($lost);
    secondTryRuns(lateStatus($scene, 'online'));
    secondTryRuns($lost);

    expect(lateRescueTimer($scene))->toBeNull();
});

it('"connection lost" then set away by a supervisor: the loss still counts, also when it is carried out late; an own "away" after "online" ends the old loss', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'online'));
    $lost = lateConnectionLost($scene);
    firstTryFails($lost);
    app(AgentStatus::class)->force($scene['agent'], $scene['agent']->identifier(), 'away');
    secondTryRuns(new RescueConsumer(relayOutboxRow('agent.status_changed')));
    app(AgentStatus::class)->set($scene['admin'], 'online');   // another person's return changes nothing here
    secondTryRuns($lost);
    expect(lateRescueTimer($scene))->not->toBeNull('the tickets of a lost agent would never be shown for rescue');

    $online = lateStatus($scene, 'online');
    firstTryFails($online);
    secondTryRuns(lateStatus($scene, 'away'));
    secondTryRuns($online);
    expect(lateRescueTimer($scene))->toBeNull('an agent who is away on purpose is reported as lost');
});

it('a status that a supervisor sets on a lost agent is no late event: the timer stays, and no line says that something newer decides', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'online'));
    secondTryRuns(lateConnectionLost($scene));
    $deadline = lateRescueTimer($scene);
    app(AgentStatus::class)->force($scene['admin'], $scene['agent']->identifier(), 'away');

    Log::spy();
    secondTryRuns(new RescueConsumer(relayOutboxRow('agent.status_changed')));
    expect($deadline)->not->toBeNull()->and(lateRescueTimer($scene))->toBe($deadline);
    Log::shouldNotHaveReceived('info', fn (string $line): bool => $line === 'outbox.event_overtaken');
});

it('"connection lost" carried out after the agent came back and left on purpose starts no rescue timer', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'online'));
    $lost = lateConnectionLost($scene);
    firstTryFails($lost);
    secondTryRuns(lateStatus($scene, 'online'));
    secondTryRuns(lateStatus($scene, 'away'));
    secondTryRuns($lost);

    expect(lateRescueTimer($scene))->toBeNull('an agent who is away on purpose is reported as lost');
});

it('lost, back, then set away by a supervisor, all carried out late and in order: the return ended the loss', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'online'));
    $events = [lateConnectionLost($scene), lateStatus($scene, 'online')];
    app(AgentStatus::class)->force($scene['agent'], $scene['agent']->identifier(), 'away');
    $events[] = new RescueConsumer(relayOutboxRow('agent.status_changed'));
    foreach ($events as $event) {
        secondTryRuns($event);
    }

    expect(lateRescueTimer($scene))->toBeNull('the tickets of a connected agent are shown for rescue');
});

it('a reopen carried out after the ticket was given to somebody else writes no courtesy hold for them', function (): void {
    $scene = lateRescueScene();
    $move = function (TicketStatus $to) use ($scene): void {
        app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticket']->identifier()), $to, TransitionContext::system('fixture_late_event'));
    };
    $move(TicketStatus::Resolved);
    $move(TicketStatus::Open);
    $reopened = new RescueConsumer(relayOutboxRow('ticket.reopened'));
    firstTryFails($reopened);
    $other = ticketActor(['tickets.view', 'tickets.assign_self'], 'Fixture Other Agent');
    app(AssignTicket::class)->assign(Ticket::query()->findOrFail($scene['ticket']->identifier()), $other, $scene['admin']);
    expect(app(AgentStatus::class)->current($other->identifier())['status'])->not->toBe('online');
    secondTryRuns($reopened);

    expect(DB::table('routing_decisions')->where('ticket_id', $scene['ticket']->identifier())->where('trigger', 'reopened')->count())->toBe(0, 'the new assignment would be undone when the hold ends');
});

it('a reopen carried out after the ticket was resolved again writes no courtesy hold', function (): void {
    $scene = lateRescueScene();
    secondTryRuns(lateStatus($scene, 'away'));
    $move = function (TicketStatus $to) use ($scene): void {
        app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticket']->identifier()), $to, TransitionContext::system('fixture_late_event'));
    };
    $move(TicketStatus::Resolved);
    $move(TicketStatus::Open);
    $reopened = new RescueConsumer(relayOutboxRow('ticket.reopened'));
    firstTryFails($reopened);
    $move(TicketStatus::Resolved);
    secondTryRuns($reopened);

    expect(DB::table('routing_decisions')->where('ticket_id', $scene['ticket']->identifier())->where('trigger', 'reopened')->count())->toBe(0);
});
