<?php

declare(strict_types=1);

use App\Domain\Tickets\Bulk\BulkOperation;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| N-11 / Doc 11 BR-02 — a GROUP resolve or close (Doc 06 FR-25) asks the one guard
|--------------------------------------------------------------------------
| INTERIM RULING (through the advisor; the owner may change it): a held ticket is ended one
| at a time. In a group resolve or close it fails as its own item, with the same neutral
| code a group assign or transfer gives. The single resolve door is unchanged.
| The rule is ONE condition: RgGuard::bulkEndOnHeldTicket().
*/

// Written out in full: a test file must load by itself, in any order.
const BULK_END_RG_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'tickets.merge', 'tickets.split', 'supervision.reassign', 'customers.rg_flag.view', 'tickets.close', 'tickets.bulk'];

/** A new ticket is opened first: resolve is a legal step from open only. */
function openedForWork(Ticket $ticket, User $actor): Ticket
{
    if ($ticket->status() === TicketStatus::New) {
        app(TicketTransitionService::class)->transition($ticket, TicketStatus::Open, TransitionContext::staff($actor));
    }

    return $ticket->fresh();
}

it('group resolve / close: the held ticket fails as its own item with the neutral code — for RG-permitted staff too; the ordinary one goes through', function (string $action, string $how) {
    $s = rgDoorScene();
    $held = heldTicket($s, $how);
    $ordinary = ordinaryTicket($s);
    $actor = guardActor(BULK_END_RG_STAFF, 'Bulk End RG');
    [$held, $ordinary] = [openedForWork($held, $actor), openedForWork($ordinary, $actor)];
    if ($action === 'close') {
        // Both are resolved one at a time first (that door is unchanged), so the group close is a legal step for both.
        app(ResolveTicket::class)->resolve($held, $actor, 'answered in the conversation');
        app(ResolveTicket::class)->resolve($ordinary, $actor, 'answered in the conversation');
    }
    $before = whereItSits($held);

    $jobId = app(BulkOperation::class)->submit($actor, $action, [$held->identifier(), $ordinary->identifier()], ['note' => 'answered in the conversation']);
    runBulkJob($jobId);

    $items = DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->get(['status', 'failure_reason'])->all();
    expect(array_map(static fn (object $i): array => [$i->status, $i->failure_reason], $items))->toBe([['failed', 'operation_refused'], ['ok', null]])
        ->and(whereItSits($held))->toBe($before)
        ->and(whereItSits($ordinary)['status'])->toBe($action === 'resolve' ? 'resolved' : 'closed');
})->with(['resolve', 'close'])->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside']);

it('single resolve: unchanged — a held ticket is still resolved one at a time and stays in its queue', function () {
    $s = rgDoorScene();
    $actor = guardActor(BULK_END_RG_STAFF, 'Bulk End RG');
    $held = openedForWork(heldTicket($s, 'flagged'), $actor);

    app(ResolveTicket::class)->resolve($held, $actor, 'answered in the conversation');

    expect(whereItSits($held)['status'])->toBe('resolved')->and(whereItSits($held)['queue_id'])->toBe($s['rg']);
});

const BULK_MOVE_PLAIN_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'supervision.reassign', 'tickets.bulk'];

/** @return list<array{0: string, 1: ?string}> status and failure reason per item, in order */
function bulkItemResults(string $jobId): array
{
    $items = DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->get(['status', 'failure_reason'])->all();

    return array_map(static fn (object $i): array => [$i->status, $i->failure_reason], $items);
}

it('group assign / transfer: a held ticket fails as its own item with the neutral code for EVERYONE, RG-permitted staff too (only the single reassign is the exception); the ordinary one goes through', function (string $action, string $how, string $who) {
    $s = rgDoorScene();
    $held = heldTicket($s, $how);
    $ordinary = ordinaryTicket($s);
    $actor = guardActor($who === 'rg' ? BULK_END_RG_STAFF : BULK_MOVE_PLAIN_STAFF, 'Bulk Move '.$who);
    $before = whereItSits($held);

    $params = $action === 'assign' ? ['assignee_id' => $actor->identifier()] : ['department_id' => $s['deposits']];
    $jobId = app(BulkOperation::class)->submit($actor, $action, [$held->identifier(), $ordinary->identifier()], $params);
    runBulkJob($jobId);

    // Doc 08 BR-03: a person without the RG right reads the ONE reason every refused move gets; RG staff read the neutral code.
    expect(bulkItemResults($jobId))->toBe([['failed', $who === 'rg' ? 'operation_refused' : 'group_not_changed'], ['ok', null]])
        ->and(whereItSits($held))->toBe($before)
        ->and(DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->where('entity_id', $held->identifier())->count())->toBe(0);
})->with(['assign', 'transfer'])
    ->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside'])
    ->with(['plain staff' => 'plain', 'RG-permitted staff' => 'rg']);

it('group assign / transfer: a flagged customer\'s ticket that has NO queue yet fails as its own item with the neutral code, for plain and RG-permitted staff; the ordinary one goes through', function (string $action, string $who) {
    $s = rgDoorScene();
    // Created, the customer flagged, and routing has not placed it yet: queue_id is empty.
    [, $conversation] = conversationFixture();
    $unplaced = app(App\Domain\Tickets\Creation\CreateTicket::class)->create(new App\Domain\Tickets\Creation\NewTicket($conversation, App\Domain\Tickets\Creation\TicketSource::Agent, departmentId: $s['payments']));
    DB::table('customers')->where('id', $unplaced->customer_id)->update(['rg_flag' => true]);
    DB::table('tickets')->where('id', $unplaced->identifier())->update(['queue_id' => null]);
    $unplaced = $unplaced->fresh();
    expect($unplaced->getAttribute('queue_id'))->toBeNull('precondition: the ticket has no queue yet');
    $ordinary = ordinaryTicket($s);
    $actor = guardActor($who === 'rg' ? BULK_END_RG_STAFF : BULK_MOVE_PLAIN_STAFF, 'Bulk Move '.$who);
    $before = whereItSits($unplaced);

    $params = $action === 'assign' ? ['assignee_id' => $actor->identifier()] : ['department_id' => $s['deposits']];
    $jobId = app(BulkOperation::class)->submit($actor, $action, [$unplaced->identifier(), $ordinary->identifier()], $params);
    runBulkJob($jobId);

    // Doc 08 BR-03: a person without the RG right reads the ONE reason every refused move gets; RG staff read the neutral code.
    expect(bulkItemResults($jobId))->toBe([['failed', $who === 'rg' ? 'operation_refused' : 'group_not_changed'], ['ok', null]])
        ->and(whereItSits($unplaced))->toBe($before);
})->with(['assign', 'transfer'])->with(['plain staff' => 'plain', 'RG-permitted staff' => 'rg']);

it('a refused group close of a held, resolved ticket changes nothing — its auto-close timer too: the sweep still closes it at its deadline (Doc 06 FR-07)', function () {
    $s = rgDoorScene();
    $tenantId = $s['tenant']->identifier();
    $actor = guardActor(BULK_END_RG_STAFF, 'Bulk End RG Timer');
    [$held, $ordinary] = [openedForWork(heldTicket($s, 'flagged'), $actor), openedForWork(ordinaryTicket($s), $actor)];
    app(ResolveTicket::class)->resolve($held, $actor, 'answered in the conversation');
    app(ResolveTicket::class)->resolve($ordinary, $actor, 'answered in the conversation');
    $armed = ticketTimerScore($tenantId.'|'.$held->identifier());
    expect($armed)->not->toBeNull('fixture failed: the resolve did not arm a timer');

    onRealWorker($tenantId, function () use ($s, $tenantId, $actor, $held, $ordinary, $armed): void {
        $jobId = app(BulkOperation::class)->submit($actor, 'close', [$held->identifier(), $ordinary->identifier()], []);
        runBulkJob($jobId);
        bindTenant($s['tenant']);

        $items = DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->get(['status', 'failure_reason'])->all();
        expect(array_map(static fn (object $i): array => [$i->status, $i->failure_reason], $items))->toBe([['failed', 'operation_refused'], ['ok', null]])
            ->and(whereItSits($held)['status'])->toBe('resolved')
            ->and(ticketTimerScore($tenantId.'|'.$held->identifier()))->toBe($armed, 'the refused ticket lost its auto-close timer')
            ->and(ticketTimerScore($tenantId.'|'.$ordinary->identifier()))->toBeNull('a ticket that really left resolved still has a timer');

        // 49 hours of silence, by moving the WORLD back rather than asserting on now.
        DB::connection('pgsql_platform')->update("UPDATE tickets SET resolved_at = resolved_at - interval '49 hours', auto_close_at = auto_close_at - interval '49 hours' WHERE id = ?", [$held->identifier()]);
        app(App\Domain\Tickets\Timers\TicketTimers::class)->add($tenantId.'|'.$held->identifier(), 1);
        app(App\Domain\Tickets\Timers\TicketTimerSweep::class)->sweep();
        bindTenant($s['tenant']);
        expect(whereItSits($held)['status'])->toBe('closed');
    });
});
