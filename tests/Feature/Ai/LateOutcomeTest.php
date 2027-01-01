<?php

declare(strict_types=1);

use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Ai\AiOutcomeEnrichmentConsumer;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 09 T-08 / FR-20, C-09 — "resolved" and "reopened" that are carried out late
|--------------------------------------------------------------------------
|
| The weekly numbers count what became of a ticket the assistant handed over. The newest
| of the two decides, not the one that is carried out last.
*/

/** @return array{ticketId: string, decisionId: string, agent: User} */
function lateOutcomeScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    $decisionId = (string) Str::uuid7();
    DB::table('ai_decisions')->insert([
        'id' => $decisionId, 'tenant_id' => $tenant->identifier(), 'conversation_id' => $conversation->identifier(), 'ticket_id' => $ticket->identifier(),
        'surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fixture', 'model' => 'fixture', 'layer_hashes' => '[]', 'action' => 'handoff',
    ]);

    return ['ticketId' => $ticket->identifier(), 'decisionId' => $decisionId, 'agent' => ticketActor(['tickets.view', 'tickets.status.change', 'tickets.reopen'], 'Fixture Outcome Agent')];
}

function lateOutcomeMove(array $scene, TicketStatus $to): AiOutcomeEnrichmentConsumer
{
    app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticketId']), $to, TransitionContext::staff($scene['agent']));

    return new AiOutcomeEnrichmentConsumer(relayOutboxRow($to === TicketStatus::Resolved ? 'ticket.resolved' : 'ticket.reopened'));
}

function lateOutcome(array $scene): ?string
{
    return DB::table('ai_decisions')->where('id', $scene['decisionId'])->value('outcome');
}

it('"resolved" carried out after the reopen: the ticket still counts as reopened', function (): void {
    $scene = lateOutcomeScene();
    $resolved = lateOutcomeMove($scene, TicketStatus::Resolved);
    firstTryFails($resolved);
    secondTryRuns(lateOutcomeMove($scene, TicketStatus::Open));

    Log::spy();
    secondTryRuns($resolved);
    expect(lateOutcome($scene))->toBe('resolved_then_reopened', 'the weekly numbers show a reopened ticket as solved');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $resolved->eventId, 'event' => 'ticket.resolved', 'consumer' => 'AiOutcomeEnrichmentConsumer', 'ticket_id' => $scene['ticketId']]);
});

it('"reopened" carried out after the ticket was resolved again: it counts as resolved, as in the right order', function (): void {
    $scene = lateOutcomeScene();
    secondTryRuns(lateOutcomeMove($scene, TicketStatus::Resolved));
    $reopened = lateOutcomeMove($scene, TicketStatus::Open);
    firstTryFails($reopened);
    secondTryRuns(lateOutcomeMove($scene, TicketStatus::Resolved));
    secondTryRuns($reopened);

    expect(lateOutcome($scene))->toBe('resolved');
});

it('late but still the newest: it is written, also when the ticket was closed since', function (): void {
    $scene = lateOutcomeScene();
    $resolved = lateOutcomeMove($scene, TicketStatus::Resolved);
    firstTryFails($resolved);
    app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticketId']), TicketStatus::Closed, TransitionContext::system());
    secondTryRuns($resolved);

    expect(lateOutcome($scene))->toBe('resolved');
});
