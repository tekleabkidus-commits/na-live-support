<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Profile\CustomerProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Events\ConsumerRegistry;
use Illuminate\Support\Facades\DB;

/*
| Doc 08 FR-01 in the inbox (Doc 07 FR-09): the list row and the open ticket
| name the customer — staff-set name, then the channel's first + last name,
| then the username, and otherwise nothing (the screen says "Customer #id").
*/

/** @return array{customer: string, conversation: string, ticket: string} */
function namedByTelegram(string $tenantId, InboundSender $sender): array
{
    $customerId = app(IdentityResolution::class)->resolveInbound('telegram', $sender)->customerId;
    $conversation = anotherConversation($tenantId, 'name-'.$sender->externalUserId, $customerId);
    [$ticket] = inboxTicketRow($tenantId, $conversation, 'open');
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $customerId,
        'source' => 'ai_handoff', 'actor_type' => 'ai', 'actor_id' => null,
    ]));

    return ['customer' => $customerId, 'conversation' => $conversation->identifier(), 'ticket' => $ticket->identifier()];
}

/** What each place in the inbox says, as the browser receives it. @return array{list: mixed, thread: mixed} */
function inboxNames(Tenant $tenant, User $viewer, array $scene): array
{
    $list = test()->actingAs($viewer, 'staff')->getJson('https://localhost/inbox/list?view=unassigned')->assertOk();
    $row = collect($list->json('rows'))->firstWhere('ticket_id', $scene['ticket']);
    expect($row['customer_id'])->toBe($scene['customer']); // the "Customer #id" fallback needs it

    $names = [
        'list' => $row['customer_display_name'],
        'thread' => test()->actingAs($viewer, 'staff')->getJson('https://localhost/inbox/thread/'.$scene['conversation'])
            ->assertOk()->assertJsonPath('conversation.customer_id', $scene['customer'])->json('conversation.customer_display_name'),
    ];
    bindTenant($tenant); // each request unbinds the company when it ends

    return $names;
}

/** @return array{list: ?string, thread: ?string} */
function everywhere(?string $name): array
{
    return ['list' => $name, 'thread' => $name];
}

/** The relayed event of this name, handed to every consumer the registry gives it to in the inbox. */
function relayToInbox(string $event): void
{
    expect(ConsumerRegistry::map()[$event] ?? [])->toContain(App\Jobs\Inbox\ListProjectorConsumer::class);
    /** @var object{payload: string} $row */
    $row = DB::table('outbox')->where('name', $event)->orderByDesc('id')->first();
    runListProjector(inboxSeedEvent($event, (array) json_decode($row->payload, true)));
}

it('FR-01: a Telegram customer is named in the list and the open ticket — first + last name, else username, else nothing', function (InboundSender $sender, ?string $name): void {
    $tenant = createTenant();
    activateTenant($tenant);
    $viewer = inboxScopedActor('All', 'Name Viewer');
    $scene = namedByTelegram($tenant->identifier(), $sender);

    expect(inboxNames($tenant, $viewer, $scene))->toBe(everywhere($name))
        ->and(DB::table('customers')->where('id', $scene['customer'])->value('display_name'))->toBeNull('the channel name must not be written into the staff slot');
})->with([
    'first and last name' => [new InboundSender('90001', 'Abel Tesfaye', 'fixture_abel'), 'Abel Tesfaye'],
    'Amharic name' => [new InboundSender('90002', 'አበበ ታደሰ', null), 'አበበ ታደሰ'],
    'no name: the adapter sends an id, the username is shown' => [new InboundSender('90003', 'telegram:90003', 'fixture_noname'), '@fixture_noname'],
    'no name and no username' => [new InboundSender('90004', 'telegram:90004', null), null],
    'a visitor known only by id' => [new InboundSender('0190-visitor', '0190-visitor', null), null],
]);

it('FR-01: the name staff typed comes first — everywhere, on the open list row too, and a later Telegram rename does not replace it', function (): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    activateTenant($tenant);
    $viewer = inboxScopedActor('All', 'Name Editor');
    $scene = namedByTelegram($tenantId, new InboundSender('90010', 'Abel', 'fixture_abel'));

    app(CustomerProfile::class)->update($scene['customer'], ['display_name' => 'Ato Abel Tesfaye'], $viewer->identifier());
    relayToInbox('customer.updated');
    expect(inboxNames($tenant, $viewer, $scene))->toBe(everywhere('Ato Abel Tesfaye'));

    app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender('90010', 'Someone Else', 'fixture_abel'));
    runListProjector(inboxSeedEvent('message.received', ['tenant_id' => $tenantId, 'conversation_id' => $scene['conversation'], 'message_id' => $scene['ticket'], 'customer_id' => $scene['customer']]));
    expect(inboxNames($tenant, $viewer, $scene))->toBe(everywhere('Ato Abel Tesfaye'));
});

it('FR-01: a customer who renames themselves in Telegram is shown under the new name after their next message', function (): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    activateTenant($tenant);
    $viewer = inboxScopedActor('All', 'Rename Viewer');
    $scene = namedByTelegram($tenantId, new InboundSender('90011', 'Old Name', null));

    app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender('90011', 'New Name', null));
    runListProjector(inboxSeedEvent('message.received', ['tenant_id' => $tenantId, 'conversation_id' => $scene['conversation'], 'message_id' => $scene['ticket'], 'customer_id' => $scene['customer']]));
    expect(inboxNames($tenant, $viewer, $scene))->toBe(everywhere('New Name'));
});

it('FR-10/FR-13: rows follow the customer — unlink and undone merge recompute every row that carried the old name', function (string $event, string $key): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    activateTenant($tenant);
    $scene = namedByTelegram($tenantId, new InboundSender('90012', 'Hanna Girma', null));
    $other = app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender('90013', 'Kidist Haile', null))->customerId;

    DB::table('conversations')->where('id', $scene['conversation'])->update(['customer_id' => $other]);
    DB::table('tickets')->where('id', $scene['ticket'])->update(['customer_id' => $other]);
    expect(ConsumerRegistry::map()[$event])->toContain(App\Jobs\Inbox\ListProjectorConsumer::class);
    runListProjector(inboxSeedEvent($event, ['tenant_id' => $tenantId, $key => $scene['customer']]));

    expect(listItemState($scene['ticket']))->toMatchArray(['customer_id' => $other, 'customer_display_name' => 'Kidist Haile']);
})->with([['customer.identity.unlinked', 'customer_id'], ['customer.unmerged', 'survivor_id']]);

it('N-06: a name is only a name — nothing the inbox sends says a customer is verified', function (): void {
    $tenant = createTenant();
    activateTenant($tenant);
    $viewer = inboxScopedActor('All', 'N06 Viewer');
    $scene = namedByTelegram($tenant->identifier(), new InboundSender('90014', 'Abel Tesfaye', 'fixture_abel'));

    foreach (['inbox/list?view=unassigned', 'inbox/thread/'.$scene['conversation']] as $door) {
        $body = (string) $this->actingAs($viewer, 'staff')->getJson('https://localhost/'.$door)->assertOk()->getContent();
        expect($body)->toContain('Abel Tesfaye')->and(strtolower($body))->not->toContain('verified');
    }
});
