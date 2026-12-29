<?php

declare(strict_types=1);

use App\Domain\Tickets\Bulk\BulkOperation;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Domain\Tickets\Spam\SpamTicket;

/*
|--------------------------------------------------------------------------
| The guard answers LAST (Doc 08 BR-03, Doc 11 BR-02, ADR 0038)
|--------------------------------------------------------------------------
| A door first asks what it asks for every ticket — scope, permission, "is this status change allowed" — and
| only then the move guard. So where the act would be refused for an ordinary ticket anyway, a held ticket
| gets exactly the same answer.
|
| Helpers (rgDoorScene, heldTicket, ordinaryTicket, guardActor, whereItSits) live in RgGuardDoorsTest.php;
| openedForWork, BULK_END_RG_STAFF and bulkItemResults in RgGuardBulkEndTest.php; runBulkJob in BulkOperationsTest.php.
*/

/** May look at tickets and start a group action — and nothing else. */
const ORDER_NO_RIGHT = ['tickets.view', 'tickets.bulk', 'views.manage'];

/** @return array{0: string, 1: string} the class and the code of the refusal, or ['none', ''] */
function refusalOf(Closure $act): array
{
    try {
        $act();
    } catch (Throwable $e) {
        return [$e::class, property_exists($e, 'refusalCode') ? (string) $e->refusalCode : ''];
    }

    return ['none', ''];
}

it('group resolve / close / spam by a person WITHOUT the right: a held and an ordinary ticket fail with the SAME code', function (string $action, string $how) {
    $s = rgDoorScene();
    $worker = guardActor(BULK_END_RG_STAFF, 'Order Worker');
    $held = openedForWork(heldTicket($s, $how), $worker);
    $ordinary = openedForWork(ordinaryTicket($s), $worker);
    if ($action === 'close') {
        app(ResolveTicket::class)->resolve($held, $worker, 'answered in the conversation');
        app(ResolveTicket::class)->resolve($ordinary, $worker, 'answered in the conversation');
    }
    $actor = guardActor(ORDER_NO_RIGHT, 'Order No Right');
    $before = [whereItSits($held), whereItSits($ordinary)];

    $jobId = app(BulkOperation::class)->submit($actor, $action, [$held->identifier(), $ordinary->identifier()], ['note' => 'answered in the conversation', 'reason' => 'looks like an advert, twice']);
    runBulkJob($jobId);

    $results = bulkItemResults($jobId);
    expect($results[0][0])->toBe('failed')
        ->and($results[0])->toBe($results[1], 'a held ticket answered differently from an ordinary one')
        ->and([whereItSits($held), whereItSits($ordinary)])->toBe($before);
})->with(['resolve', 'close', 'spam'])
    ->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside']);

it('group resolve / close / spam on tickets whose status does not allow it: a held and an ordinary ticket fail with the SAME code', function (string $action, string $how) {
    $s = rgDoorScene();
    $actor = guardActor([...BULK_END_RG_STAFF, 'tickets.spam.mark'], 'Order Full Right');
    $held = openedForWork(heldTicket($s, $how), $actor);
    $ordinary = openedForWork(ordinaryTicket($s), $actor);
    // Resolved tickets: neither "resolve" nor "spam" is a legal step from there. For "close" both are closed first, one at a time.
    foreach ([$held, $ordinary] as $ticket) {
        app(ResolveTicket::class)->resolve($ticket, $actor, 'answered in the conversation');
        if ($action === 'close') {
            app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket->fresh(), App\Domain\Tickets\Transitions\TicketStatus::Closed, App\Domain\Tickets\Transitions\TransitionContext::staff($actor));
        }
    }
    $before = [whereItSits($held), whereItSits($ordinary)];

    $jobId = app(BulkOperation::class)->submit($actor, $action, [$held->identifier(), $ordinary->identifier()], ['note' => 'answered in the conversation', 'reason' => 'looks like an advert, twice']);
    runBulkJob($jobId);

    // A same-state call is a success that changes nothing (Doc 06 EC-07); a step the status does not allow fails. Either way: the same for both.
    $results = bulkItemResults($jobId);
    expect($results[0])->toBe($results[1], 'a held ticket answered differently from an ordinary one')
        ->and($results[1][0])->toBe($action === 'spam' ? 'failed' : 'ok')
        ->and([whereItSits($held), whereItSits($ordinary)])->toBe($before);
})->with(['resolve', 'close', 'spam'])
    ->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside']);

it('single spam: without the right, or from a status that does not allow it, a held and an ordinary ticket are refused the SAME way', function (string $how, string $case) {
    $s = rgDoorScene();
    $worker = guardActor([...BULK_END_RG_STAFF, 'tickets.spam.mark'], 'Order Worker');
    $held = openedForWork(heldTicket($s, $how), $worker);
    $ordinary = openedForWork(ordinaryTicket($s), $worker);
    $actor = $case === 'no right' ? guardActor(ORDER_NO_RIGHT, 'Order No Right') : $worker;
    if ($case === 'status') {
        app(ResolveTicket::class)->resolve($held, $worker, 'answered in the conversation');
        app(ResolveTicket::class)->resolve($ordinary, $worker, 'answered in the conversation');
    }
    $before = [whereItSits($held), whereItSits($ordinary)];

    $forHeld = refusalOf(fn () => app(SpamTicket::class)->mark($held->fresh(), $actor, 'looks like an advert, twice'));
    $forOrdinary = refusalOf(fn () => app(SpamTicket::class)->mark($ordinary->fresh(), $actor, 'looks like an advert, twice'));

    expect($forOrdinary[0])->not->toBe('none')
        ->and($forHeld)->toBe($forOrdinary)
        ->and([whereItSits($held), whereItSits($ordinary)])->toBe($before);
})->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside'])
    ->with(['no right', 'status']);
