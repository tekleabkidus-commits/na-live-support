<?php

declare(strict_types=1);

use App\Domain\Customers\Search\CustomerSearch;
use App\Jobs\Customers\CustomerSearchIndexer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 08 T-04 (S08 step 8) — the durable indexer: fed from FR-22 events,
| scope arrays refreshed by the ticket family, tombstones removed, C-09 by
| construction (every delivery rewrites from truth).
|--------------------------------------------------------------------------
*/

beforeEach(function (): void {
    legacyIdentityShapeEnforce();
});

/** Seed the event row the relay would have written (catalog shape). */
function searchIndexEvent(string $tenantId, string $name, array $payload): string
{
    $eventId = (string) Str::uuid7();
    DB::table('events')->insert([
        'id' => $eventId, 'tenant_id' => $tenantId, 'name' => $name, 'schema_version' => 1,
        'payload' => json_encode(['tenant_id' => $tenantId] + $payload, JSON_THROW_ON_ERROR),
    ]);

    return $eventId;
}

it('indexes a customer from a customer.created delivery — and a REPLAY rewrites the same document, never a duplicate (C-09)', function (): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    $viewer = customersScopedActor('All', 'S08 Indexer All');

    $customerId = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $customerId)->update(['display_name' => 'Nyala Created']);

    $eventId = searchIndexEvent($tenantId, 'customer.created', ['customer_id' => $customerId, 'created_source' => 'staff']);
    (new CustomerSearchIndexer($eventId))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));
    // The C-09 clause, exercised as the relay would: the SAME event id again.
    (new CustomerSearchIndexer($eventId))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));

    try {
        expect(array_column(app(CustomerSearch::class)->search('Nyala', $viewer)['hits'], 'id'))->toBe([$customerId]);
    } finally {
        dropCustomersSearchIndex();
    }
});

it('REFRESHES the scope arrays on ticket.assigned — assignment grants Own-scope search visibility, reassignment away REVOKES it (the scope-leak clause)', function (): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    $own = customersScopedActor('Own', 'S08 Indexer Own');

    $customerId = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $customerId)->update(['display_name' => 'Gerenuk Scoped']);
    indexCustomer($customerId); // no tickets yet — empty scope arrays

    try {
        $search = app(CustomerSearch::class);
        expect($search->search('Gerenuk', $own)['hits'])->toBe([], 'visible before any assignment — Own scope started open');

        // The ticket lands assigned to the viewer; the DELIVERY refreshes.
        $conversation = anotherConversation($tenantId, 'idx-scope', $customerId);
        [$ticket] = inboxTicketRow($tenantId, $conversation, 'open', ['assignee_id' => $own->identifier()]);
        $assigned = searchIndexEvent($tenantId, 'ticket.assigned', [
            'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(),
            'old_assignee_id' => null, 'new_assignee_id' => $own->identifier(), 'by' => null,
        ]);
        (new CustomerSearchIndexer($assigned))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));

        expect(array_column($search->search('Gerenuk', $own)['hits'], 'id'))
            ->toBe([$customerId], 'assignment did not grant search visibility — the scope refresh is dead');

        // Reassigned AWAY: the array must shrink, or the ex-assignee keeps
        // finding the customer forever — the leak this consumer exists for.
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => null]);
        $unassigned = searchIndexEvent($tenantId, 'ticket.assigned', [
            'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(),
            'old_assignee_id' => $own->identifier(), 'new_assignee_id' => null, 'by' => null,
        ]);
        (new CustomerSearchIndexer($unassigned))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));

        expect($search->search('Gerenuk', $own)['hits'])->toBe([], 'the ex-assignee still finds the customer — stale scope arrays are a scope LEAK');
    } finally {
        dropCustomersSearchIndex();
    }
});

it('REMOVES the tombstone on customer.merged (BR-05: tombstones redirect, they never surface as search results) and keeps the survivor', function (): void {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    $viewer = customersScopedActor('All', 'S08 Indexer Merge');

    $survivor = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $survivor)->update(['display_name' => 'Bongo Survivor']);
    $merged = enforcedCustomer($tenantId, '2026-06-01 10:05:00+00');
    DB::table('customers')->where('id', $merged)->update(['display_name' => 'Bongo Merged']);
    indexCustomer($survivor);
    indexCustomer($merged);

    // The merge's own column write is the truth the indexer re-reads.
    DB::table('customers')->where('id', $merged)->update(['merged_into_id' => $survivor]);
    $eventId = searchIndexEvent($tenantId, 'customer.merged', [
        'survivor_id' => $survivor, 'merged_id' => $merged, 'snapshot_id' => (string) Str::uuid7(),
    ]);
    (new CustomerSearchIndexer($eventId))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));

    try {
        expect(array_column(app(CustomerSearch::class)->search('Bongo', $viewer)['hits'], 'id'))
            ->toBe([$survivor], 'the tombstone still surfaces in search — BR-05\'s redirect-only law is broken at the index');
    } finally {
        dropCustomersSearchIndex();
    }
});

it('an unmerge that gives a ticket back to its holder brings the customer back into the holder\'s search', function (): void {
    [$tenant, $conversation, $source] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    activateTenant($tenant);
    $customerId = (string) $conversation->customer_id;
    DB::table('customers')->where('id', $customerId)->update(['display_name' => 'Okapi Unmerged']);
    $holder = customersScopedActor('Own', 'S08 Indexer Holder');
    $lead = App\Models\User::factory()->create();
    $role = App\Models\Role::query()->create(['name' => 'S08 Indexer Lead', 'color' => 'role-agent',
        'permissions' => ['tickets.view', 'tickets.assign', 'tickets.merge'], 'scopes' => ['tickets' => 'All']]);
    $lead->forceFill(['role_id' => $role->getKey()])->save();
    DB::table('tickets')->where('id', $source->identifier())->update(['assignee_id' => $holder->identifier()]);
    $source->refresh();
    $target = inboxTicketRow($tenantId, anotherConversation($tenantId, 'okapi-target', $customerId), 'open')[0];
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($source->identifier());
    indexCustomer($customerId);

    // As the relay does it: an event goes to the indexer only where the registry names it.
    $follow = static function (Closure $action) use ($tenant): void {
        bindTenant($tenant);
        $before = DB::table('outbox')->pluck('id')->all();
        $action();
        bindTenant($tenant);
        foreach (DB::table('outbox')->whereNotIn('id', $before)->orderBy('id')->get(['name', 'payload']) as $row) {
            if (in_array(CustomerSearchIndexer::class, App\Support\Events\ConsumerRegistry::consumersFor((string) $row->name), true)) {
                $eventId = searchIndexEvent($tenant->identifier(), (string) $row->name, (array) json_decode((string) $row->payload, true));
                (new CustomerSearchIndexer($eventId))->handle(app(App\Domain\Customers\Search\CustomerSearchDocuments::class));
            }
        }
    };
    $found = static fn (): array => array_column(app(CustomerSearch::class)->search('Okapi', $holder)['hits'], 'id');

    try {
        expect($found())->toBe([$customerId]);
        $follow(fn () => app(App\Domain\Tickets\Merge\MergeTickets::class)->merge([$source], $target, $lead));
        expect($found())->toBe([$customerId], 'a merge takes no holder away');

        $follow(fn () => $this->actingAs($lead, 'staff')->postJson('https://localhost/inbox/t/'.$source->identifier().'/unassign')->assertOk());
        expect($found())->toBe([]);

        $follow(fn () => $this->actingAs($lead, 'staff')->postJson('https://localhost/inbox/t/'.$source->identifier().'/unmerge')->assertOk());
        expect(DB::table('tickets')->where('id', $source->identifier())->value('assignee_id'))->toBe($holder->identifier())
            ->and($found())->toBe([$customerId], 'the holder has the ticket again but does not find the customer');
    } finally {
        bindTenant($tenant);
        dropCustomersSearchIndex();
    }
});
