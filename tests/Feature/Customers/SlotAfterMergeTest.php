<?php

declare(strict_types=1);

use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\UnmergeCustomer;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Reopen\ReopenTicket;
use App\Domain\Tickets\Spam\SpamTicket;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 08 FR-12 beside Doc 06 FR-08 / FR-10 — a chat after a merge of two customers
|--------------------------------------------------------------------------
|
| Two customers with an open ticket each become one. The newer ticket is marked linked_work, but it is still the
| ticket of ITS chat: it holds that chat's one slot, gives it back when it ends, and a message of the customer
| reopens it. Only a split (Doc 06 FR-21) is a second ticket in a chat and takes no slot.
*/

beforeEach(function (): void {
    legacyIdentityShapeEnforce();
});

/** @return array{chat: Conversation, ticket: Ticket, actor: User, snapshot: string} the chat whose ticket the merge marked */
function chatMarkedByAMerge(): array
{
    $tenant = createTenant();
    activateTenant($tenant);
    $tenantId = $tenant->identifier();
    $actor = ticketActor(['tickets.reopen', 'tickets.merge', 'tickets.split', 'tickets.spam.mark', 'customers.merge'], 'Slot After Merge');
    $made = [];
    foreach (['a' => '2026-05-01 10:00:00+00', 'b' => '2026-06-01 10:00:00+00'] as $who => $since) {
        $customer = enforcedCustomer($tenantId, $since);
        $chat = Conversation::query()->findOrFail(anchoredConversation($tenantId, $customer, 'slot-'.$who));
        $made[$who] = [$customer, $chat, app(CreateTicket::class)->create(new NewTicket($chat, TicketSource::Agent, $actor))];
    }
    $snapshot = app(CustomerMerge::class)->execute($made['a'][0], $made['b'][0], [], 'fixture: same player', $actor->identifier());
    $ticket = $made['b'][2]->refresh();
    expect($ticket->linked_work)->toBeTrue()->and(slotOf($made['b'][1]))->toBe($ticket->identifier());

    return ['chat' => $made['b'][1]->refresh(), 'ticket' => $ticket, 'actor' => $actor, 'snapshot' => $snapshot];
}

function slotOf(Conversation $chat): ?string
{
    $slot = DB::table('conversations')->where('id', $chat->identifier())->value('open_ticket_id');

    return is_string($slot) ? $slot : null;
}

function moveTo(Ticket $ticket, TicketStatus ...$path): void
{
    foreach ($path as $to) {
        app(TicketTransitionService::class)->transition($ticket->refresh(), $to, TransitionContext::system('fixture'));
    }
}

function theCustomerWritesIn(Conversation $chat): void
{
    runReopenConsumer(reopenSeedEvent($chat, reopenCustomerMessage((string) $chat->getAttribute('tenant_id'), $chat->identifier())));
}

it('FR-08: solved, and the customer writes again — the same ticket is open again and holds its chat', function (TicketStatus ...$path): void {
    $s = chatMarkedByAMerge();
    moveTo($s['ticket'], TicketStatus::Open, ...$path);
    expect(slotOf($s['chat']))->toBeNull('the ended ticket still holds the slot');

    theCustomerWritesIn($s['chat']);

    expect($s['ticket']->refresh()->status())->toBe(TicketStatus::Open)
        ->and($s['ticket']->reopened_count)->toBe(1)
        ->and(slotOf($s['chat']))->toBe($s['ticket']->identifier())
        ->and(DB::table('tickets')->where('conversation_id', $s['chat']->identifier())->count())->toBe(1);
})->with(['solved' => [TicketStatus::Resolved], 'closed' => [TicketStatus::Resolved, TicketStatus::Closed]]);

it('FR-08: closed for longer than the window — a new ticket that names the old one', function (): void {
    $s = chatMarkedByAMerge();
    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved, TicketStatus::Closed);
    commitFixtures();
    try {
        DB::connection('pgsql_platform')->table('tickets')->where('id', $s['ticket']->identifier())->update(['closed_at' => DB::raw("closed_at - interval '30 days'")]);

        theCustomerWritesIn($s['chat']);

        $next = Ticket::query()->where('conversation_id', $s['chat']->identifier())->where('id', '<>', $s['ticket']->identifier())->sole();
        expect($next->previous_ticket_id)->toBe($s['ticket']->identifier())->and(slotOf($s['chat']))->toBe($next->identifier());
    } finally {
        cleanupTenants([(string) $s['chat']->getAttribute('tenant_id')]);
    }
});

it('FR-10: solved, then a new ticket in the chat — the old one cannot be opened beside it, and the undo of the merge goes through', function (): void {
    $s = chatMarkedByAMerge();
    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved);
    $next = app(CreateTicket::class)->create(new NewTicket($s['chat']->refresh(), TicketSource::Agent, $s['actor']));

    expect(fn () => app(ReopenTicket::class)->reopenByStaff($s['ticket']->refresh(), $s['actor'], 'fixture: once more'))
        ->toThrow(App\Domain\Conversations\Storage\OpenTicketExists::class);

    app(UnmergeCustomer::class)->undo($s['snapshot'], 'fixture: two people after all', $s['actor']->identifier());
    expect(slotOf($s['chat']))->toBe($next->identifier())->and($s['ticket']->refresh()->linked_work)->toBeFalse();
});

it('the undo while the ticket is open, and the ticket solved after it: the slot goes with the ticket', function (): void {
    $s = chatMarkedByAMerge();
    app(UnmergeCustomer::class)->undo($s['snapshot'], 'fixture: two people after all', $s['actor']->identifier());
    expect(slotOf($s['chat']))->toBe($s['ticket']->identifier());

    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved);
    expect(slotOf($s['chat']))->toBeNull();
});

it('FR-20: the ticket is merged away and back — it gives the slot back and takes it again', function (): void {
    $s = chatMarkedByAMerge();
    $service = app(TicketTransitionService::class);
    $service->closeForMerge($s['ticket'], TransitionContext::system('fixture'));
    expect(slotOf($s['chat']))->toBeNull();

    $service->reopenFromUnmerge($s['ticket']->refresh(), TicketStatus::New, TransitionContext::system('fixture'));
    expect(slotOf($s['chat']))->toBe($s['ticket']->identifier());
});

it('EC-09: the ticket is marked as spam and taken back - it gives the slot back and takes it again', function (): void {
    $s = chatMarkedByAMerge();
    app(SpamTicket::class)->mark($s['ticket'], $s['actor'], 'fixture: looks like an advert');
    expect($s['ticket']->refresh()->status())->toBe(TicketStatus::Spam)->and(slotOf($s['chat']))->toBeNull();

    app(SpamTicket::class)->unmark($s['ticket'], $s['actor'], 'fixture: it was no advert');
    expect(slotOf($s['chat']))->toBe($s['ticket']->identifier());
});

it('Doc 08 AC-04: the chat goes to a profile of its own by an unlink - the slot goes with it, and the customer reopens the ticket there', function (): void {
    $s = chatMarkedByAMerge();
    $survivor = (string) $s['chat']->customer_id;
    $identity = (string) Illuminate\Support\Str::uuid7();
    DB::table('customer_identities')->insert([
        'id' => $identity, 'tenant_id' => $s['chat']->getAttribute('tenant_id'), 'customer_id' => $survivor,
        'channel' => $s['chat']->channel, 'external_user_id' => 'slot-b', 'type' => $s['chat']->channel, 'value' => 'slot-b',
        'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $moved = app(UnlinkIdentity::class)->unlink($identity, 'fixture: two people after all', $s['actor']->identifier());
    expect($s['chat']->refresh()->customer_id)->toBe($moved['new_customer_id'])->not->toBe($survivor)
        ->and(slotOf($s['chat']))->toBe($s['ticket']->identifier());

    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved);
    expect(slotOf($s['chat']))->toBeNull();
    theCustomerWritesIn($s['chat']);
    expect($s['ticket']->refresh()->status())->toBe(TicketStatus::Open)
        ->and(slotOf($s['chat']))->toBe($s['ticket']->identifier());
});

it('FR-21: a split takes no slot and gives none back, also when it ends and when the customer writes', function (): void {
    $s = chatMarkedByAMerge();
    $message = reopenCustomerMessage((string) $s['chat']->getAttribute('tenant_id'), $s['chat']->identifier());
    $split = app(App\Domain\Tickets\Split\SplitTicket::class)->split($s['ticket'], [$message], $s['actor']);
    expect(slotOf($s['chat']))->toBe($s['ticket']->identifier());

    moveTo($split, TicketStatus::Open, TicketStatus::Resolved);
    expect(slotOf($s['chat']))->toBe($s['ticket']->identifier());
    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved);
    theCustomerWritesIn($s['chat']);

    expect($split->refresh()->status())->toBe(TicketStatus::Resolved)
        ->and($s['ticket']->refresh()->status())->toBe(TicketStatus::Open);
});

it('tickets:free-ended-slots: the dry run counts and changes nothing; the real run frees only slots of ended tickets, with an audit entry', function (): void {
    $s = chatMarkedByAMerge();
    $stuck = $s['chat']->identifier();
    $healthy = DB::table('conversations')->where('id', '<>', $stuck)->whereNotNull('open_ticket_id')->pluck('open_ticket_id', 'id')->all();
    expect($healthy)->not->toBe([]);
    moveTo($s['ticket'], TicketStatus::Open, TicketStatus::Resolved);
    DB::table('conversations')->where('id', $stuck)->update(['open_ticket_id' => $s['ticket']->identifier()]); // as it was left before
    reopenCustomerMessage((string) $s['chat']->getAttribute('tenant_id'), $stuck);
    $tenantId = (string) $s['chat']->getAttribute('tenant_id');
    commitFixtures();
    try {
        expect(asPlatformWorker(fn (): int => Artisan::call('tickets:free-ended-slots', ['--dry-run' => true])))->toBe(0)
            ->and(Artisan::output())->toContain('company '.$tenantId.': 1 chat(s) would be freed; in 1 of them the customer wrote after the ticket ended')
            ->and(DB::connection('pgsql_platform')->table('conversations')->where('id', $stuck)->value('open_ticket_id'))->toBe($s['ticket']->identifier());

        expect(asPlatformWorker(fn (): int => Artisan::call('tickets:free-ended-slots')))->toBe(0);
        $look = DB::connection('pgsql_platform');
        expect($look->table('conversations')->where('id', $stuck)->value('open_ticket_id'))->toBeNull()
            ->and($look->table('conversations')->whereIn('id', array_keys($healthy))->pluck('open_ticket_id', 'id')->all())->toBe($healthy)
            ->and($look->table('audit_log')->where('tenant_id', $tenantId)->where('action_key', 'conversation.slot_freed')->pluck('entity_id')->all())->toBe([$stuck]);
        asPlatformWorker(fn (): int => Artisan::call('tickets:free-ended-slots', ['--dry-run' => true]));
        expect(Artisan::output())->toContain('0 chat(s) in all');
    } finally {
        cleanupTenants([$tenantId]);
    }
});
