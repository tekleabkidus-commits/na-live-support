<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Bulk\BulkOperation;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Spam\SpamTicket;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| N-11 / Doc 11 BR-02 — the spam door (Doc 06 FR-09) asks the one guard
|--------------------------------------------------------------------------
| INTERIM RULING (through the advisor, strict reading; the owner may change it): a held
| ticket is not marked as spam by anyone, single door or group door. The answer is the
| neutral one (Doc 08 BR-03). The rule is ONE condition: RgGuard::spamOnHeldTicket().
*/

// Written out in full: a test file must load by itself, in any order.
const SPAM_RG_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'tickets.merge', 'tickets.split', 'supervision.reassign', 'customers.rg_flag.view', 'tickets.spam.mark', 'tickets.bulk'];
const SPAM_PLAIN_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'tickets.merge', 'tickets.split', 'supervision.reassign', 'tickets.spam.mark', 'tickets.bulk'];

it('spam: a held ticket is refused for EVERYONE, RG-permitted staff included — status, queue and holder unchanged', function (string $how) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, $how);
    $before = whereItSits($ticket);

    foreach ([guardActor(SPAM_PLAIN_STAFF, 'Spam Plain'), guardActor(SPAM_RG_STAFF, 'Spam RG')] as $actor) {
        expect(fn () => app(SpamTicket::class)->mark($ticket, $actor, 'looks like an advert, not a request'))->toThrow(TicketNotActionable::class);
    }
    expect(whereItSits($ticket))->toBe($before)
        ->and(DB::table('audit_log')->where('action_key', 'ticket.spam_marked')->where('entity_id', $ticket->identifier())->count())->toBe(0);
})->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside']);

it('spam: an ordinary ticket is still marked as before', function () {
    $s = rgDoorScene();
    $ticket = ordinaryTicket($s);

    app(SpamTicket::class)->mark($ticket, guardActor(SPAM_PLAIN_STAFF, 'Spam Plain'), 'looks like an advert, not a request');

    expect(whereItSits($ticket)['status'])->toBe('spam');
});

it('spam DOOR: the refusal is the one calm answer (409 operation_refused) — it names no reason', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $actor = guardActor(SPAM_RG_STAFF, 'Spam RG');
    $input = ['reason' => 'looks like an advert, not a request'];

    $refused = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/spam', $input);
    bindTenant($s['tenant']);
    assertCalmRefusal($refused);
    expect(whereItSits($ticket)['status'])->not->toBe('spam');
});

it('spam in a GROUP action: the held ticket fails as its own item with the neutral code; the ordinary one is marked', function () {
    $s = rgDoorScene();
    $held = heldTicket($s, 'flagged');
    $ordinary = ordinaryTicket($s);
    $actor = guardActor(SPAM_RG_STAFF, 'Spam RG');

    $jobId = app(BulkOperation::class)->submit($actor, 'spam', [$held->identifier(), $ordinary->identifier()], ['reason' => 'looks like an advert, not a request']);
    runBulkJob($jobId);

    $items = DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->get(['status', 'failure_reason'])->all();
    expect(array_map(static fn (object $i): array => [$i->status, $i->failure_reason], $items))->toBe([['failed', 'operation_refused'], ['ok', null]])
        ->and(whereItSits($held)['status'])->not->toBe('spam')
        ->and(whereItSits($held)['queue_id'])->toBe($s['rg'])
        ->and(whereItSits($ordinary)['status'])->toBe('spam');
});

it('rule action set_status = spam: a held ticket is not marked — the action ends failed with the neutral reason; an ordinary ticket is marked; a step the status does not allow reads the same for both', function (string $how) {
    $s = rgDoorScene();
    $held = heldTicket($s, $how);
    $ordinary = ordinaryTicket($s);
    $before = whereItSits($held);
    $action = ['type' => 'set_status', 'status' => 'spam'];

    $forHeld = runChain(automationActionScene($s['tenant'], $held, [$action]), [$action]);
    $forOrdinary = runChain(automationActionScene($s['tenant'], $ordinary, [$action]), [$action]);

    expect($forHeld[0]['outcome'])->toBe('failed')
        ->and($forHeld[0]['reason'])->toBe('operation_refused')
        ->and(json_encode($forHeld[0]))->not->toMatch('/\brg\b|responsible|gambl|gaming|flag|queue/i')
        ->and(whereItSits($held))->toBe($before)
        ->and($forOrdinary[0]['outcome'])->toBe('ok')
        ->and(whereItSits($ordinary)['status'])->toBe('spam');

    // From a resolved ticket "spam" is not a legal step: the same answer for both kinds.
    $worker = guardActor(SPAM_RG_STAFF, 'Spam Rule Worker');
    $resolvedHeld = heldTicket($s, $how);
    $resolvedOrdinary = ordinaryTicket($s);
    foreach ([$resolvedHeld, $resolvedOrdinary] as $ticket) {
        app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket, App\Domain\Tickets\Transitions\TicketStatus::Open, App\Domain\Tickets\Transitions\TransitionContext::staff($worker));
        app(App\Domain\Tickets\Resolution\ResolveTicket::class)->resolve($ticket->fresh(), $worker, 'answered in the conversation');
    }
    $a = runChain(automationActionScene($s['tenant'], $resolvedHeld->fresh(), [$action]), [$action]);
    $b = runChain(automationActionScene($s['tenant'], $resolvedOrdinary->fresh(), [$action]), [$action]);
    expect($a[0]['outcome'])->toBe('failed')->and($a[0]['reason'])->toBe($b[0]['reason']);
})->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside']);
