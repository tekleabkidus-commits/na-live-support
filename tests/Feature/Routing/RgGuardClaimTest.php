<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Settings\SettingsRepository;

/*
|--------------------------------------------------------------------------
| The claim doors ask the move guard too (CLAUDE.md N-11, Doc 06 FR-15/FR-16, ADR 0038)
|--------------------------------------------------------------------------
| A claim is the normal working path, and the bound guard permits it. These tests bind a guard that REFUSES a
| claim, to prove what every door does with a refusal: the claim does not happen, the answer is calm — and a
| REPLY is never lost because its claim was refused (Doc 06 FR-16: "a reply is a claim").
|
| Helpers (rgDoorScene, ordinaryTicket, guardActor, whereItSits, assertCalmRefusal) live in RgGuardDoorsTest.php.
*/

/** A guard that refuses every claim and permits everything else as an ordinary move. */
function bindClaimRefusingGuard(): void
{
    app()->instance(MoveGuard::class, new class implements MoveGuard
    {
        public function permit(Ticket $ticket, Move $move, ?User $actor = null, ?string $toQueueId = null): bool
        {
            return $move === Move::Claim ? throw new TicketNotActionable : false;
        }

        public function witnessed(Ticket $ticket, ?string $oldAssigneeId, string $newAssigneeId, User $actor): void {}
    });
    app()->forgetInstance(AssignTicket::class);
}

const CLAIM_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign_self', 'tickets.reply'];

it('a reply is a claim: when the guard refuses the claim, the reply stands — nothing is thrown and the ticket stays unassigned', function () {
    $s = rgDoorScene();
    $ticket = ordinaryTicket($s);
    $replier = guardActor(CLAIM_STAFF, 'Claim Replier');
    app(SettingsRepository::class)->set('tickets.implicit_claim', true);
    bindClaimRefusingGuard();

    $claimed = app(AssignTicket::class)->implicitClaimOnReply($ticket, $replier);

    expect($claimed)->toBeFalse()
        ->and(whereItSits($ticket)['assignee_id'])->toBeNull();
});

it('a reply is a claim: with the bound guard the reply claims an unassigned ticket as before', function () {
    $s = rgDoorScene();
    $ticket = ordinaryTicket($s);
    $replier = guardActor(CLAIM_STAFF, 'Claim Replier');
    app(SettingsRepository::class)->set('tickets.implicit_claim', true);

    expect(app(AssignTicket::class)->implicitClaimOnReply($ticket, $replier))->toBeTrue()
        ->and(whereItSits($ticket)['assignee_id'])->toBe($replier->identifier());
});

it('claim DOOR: a claim the guard refuses gets the one calm answer (409 operation_refused); the ticket stays unassigned', function () {
    $s = rgDoorScene();
    $ticket = ordinaryTicket($s);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $actor = guardActor(CLAIM_STAFF, 'Claim Actor');
    bindClaimRefusingGuard();

    $refused = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/claim');
    bindTenant($s['tenant']);

    assertCalmRefusal($refused);
    expect(whereItSits($ticket)['assignee_id'])->toBeNull();
});
