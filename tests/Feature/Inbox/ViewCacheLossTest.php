<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\SystemViews;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Views\SavedViews;
use App\Domain\Inbox\Views\SystemViewRail;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Repair: the inbox lists were EMPTY after the fast cache lost its data.
|
| Doc 07 FS-02 (view ZSET loss → rebuild from the scoped queries) and NFR-07
| (membership/counts exactly match a direct query). C-07: the cache is never
| the source of truth. These drills lose the REAL keys and read through the
| REAL doors an agent's page uses — the list endpoint and the view rail.
|--------------------------------------------------------------------------
*/

/** @return array{0: App\Models\Tenant, 1: string, 2: list<array{0: App\Models\Ticket, 1: App\Models\Conversation}>} */
function lossScene(int $tickets): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $rows = [[$ticket, $conversation]];
    lossProject($tenantId, $ticket, $conversation);

    for ($i = 2; $i <= $tickets; $i++) {
        $c = anotherConversation($tenantId, "loss-{$i}");
        [$t] = inboxTicketRow($tenantId, $c, 'open');
        $rows[] = [$t, $c];
        lossProject($tenantId, $t, $c);
    }

    return [$tenant, $tenantId, $rows];
}

function lossProject(string $tenantId, App\Models\Ticket $ticket, App\Models\Conversation $conversation): void
{
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
}

/** The fast cache loses EVERYTHING it held about this tenant's views (a restart, a flush). */
function loseViewCache(string $tenantId): int
{
    $connection = Redis::connection('volatile');
    $prefixRaw = config('database.redis.options.prefix');
    $prefix = is_string($prefixRaw) ? $prefixRaw : '';

    /** @var list<string> $keys */
    $keys = $connection->keys("t:{$tenantId}:view*");
    foreach ($keys as $key) {
        $connection->del($prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key);
    }

    return count($keys);
}

it('FS-02: after the cache lost a view, the LIST ENDPOINT still answers the full list and the true total — rebuilt from the database on the read', function (): void {
    [$tenant, $tenantId] = lossScene(5);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss List Reader');

    expect(loseViewCache($tenantId))->toBeGreaterThan(0, 'the drill lost nothing — it proves nothing');

    $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?view=unassigned&limit=50');
    $response->assertOk();

    expect($response->json('total'))->toBe(5, 'the list total is wrong after cache loss')
        ->and(count((array) $response->json('rows')))->toBe(5, 'the list is empty after cache loss');
});

it('FS-02: a view the cache lost and the projector then touched ONCE is not served as a one-row list — the missing rows come back on the read', function (): void {
    [$tenant, $tenantId] = lossScene(5);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Partial Reader');

    loseViewCache($tenantId);

    // Life goes on: one new ticket arrives and the projector adds it to a
    // set that no longer holds the other five.
    bindTenant($tenant);
    $conversation = anotherConversation($tenantId, 'loss-after');
    [$ticket] = inboxTicketRow($tenantId, $conversation, 'open');
    lossProject($tenantId, $ticket, $conversation);

    $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?view=unassigned&limit=50');
    $response->assertOk();

    expect($response->json('total'))->toBe(6, 'a partly rebuilt view was served as the whole truth')
        ->and(count((array) $response->json('rows')))->toBe(6);
});

it('FS-02: the view RAIL counts are true after cache loss — shared views and the viewer\'s own', function (): void {
    [$tenant, $tenantId, $rows] = lossScene(4);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Rail Reader');

    // One ticket is the viewer's own: my_open = 1, unassigned = 3.
    bindTenant($tenant);
    [$mine, $mineConversation] = $rows[0];
    Illuminate\Support\Facades\DB::table('tickets')->where('id', $mine->identifier())->update(['assignee_id' => $actor->identifier()]);
    runListProjector(inboxSeedEvent('ticket.assigned', [
        'tenant_id' => $tenantId, 'ticket_id' => $mine->identifier(),
        'conversation_id' => $mineConversation->identifier(),
        'assignee_id' => $actor->identifier(), 'actor_type' => 'agent', 'actor_id' => null,
    ]));

    $counts = fn (): array => collect(app(SystemViewRail::class)->forViewer($actor))->pluck('count', 'key')->all();
    $before = $counts();
    expect($before['unassigned'])->toBe(3)->and($before['my_open'])->toBe(1);

    loseViewCache($tenantId);

    $after = $counts();
    expect($after['unassigned'])->toBe(3, 'the rail shows 0 unassigned after cache loss')
        ->and($after['my_open'])->toBe(1, 'the rail shows 0 of the agent\'s own tickets after cache loss');
});

it('FS-02: a SAVED view comes back after cache loss too, and the projector patches it again', function (): void {
    [$tenant, $tenantId] = lossScene(3);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Saved Reader');
    bindTenant($tenant);
    $savedId = app(SavedViews::class)->create($actor, 'All open', ['status' => ['open']]);

    $read = fn () => $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?saved='.$savedId.'&limit=50');
    expect($read()->json('total'))->toBe(3);

    loseViewCache($tenantId);
    expect($read()->json('total'))->toBe(3, 'the saved view is empty after cache loss');

    // Registered again: the next ticket reaches the saved view through the projector alone.
    bindTenant($tenant);
    $conversation = anotherConversation($tenantId, 'loss-saved-after');
    [$ticket] = inboxTicketRow($tenantId, $conversation, 'open');
    lossProject($tenantId, $ticket, $conversation);
    expect(in_array($savedId, app(SavedViews::class)->materializedIds(), true))->toBeTrue('the saved view was rebuilt but not registered for the projector');
    expect($read()->json('total'))->toBe(4);
});

it('an HONESTLY EMPTY view stays empty and is not rebuilt from the database on every read', function (): void {
    [$tenant, $tenantId] = lossScene(2);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Empty Reader');

    Illuminate\Support\Facades\Log::spy();
    foreach ([1, 2, 3] as $read) {
        $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?view=rescue&limit=50');
        $response->assertOk();
        expect($response->json('total'))->toBe(0);
    }

    Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['metric'] ?? null) === 'inbox.view.rebuilt_on_read'
            && ($context['view_key'] ?? null) === 'rescue')
        ->once();
});

it('NFR-07: the hourly check REPAIRS a drifted view — it still alerts and ends with a failure code, and the next run is clean', function (): void {
    [$tenant, $tenantId, $rows] = lossScene(4);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Checker');
    // A first read, so the view counts as built (the read path will not heal it for us).
    $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?view=unassigned')->assertOk();

    bindTenant($tenant);
    $zsets = app(ViewZsets::class);
    // DRIFT, both kinds: a real member missing, a stranger present.
    $zsets->remove('unassigned', $rows[0][0]->identifier());
    $zsets->add('unassigned', '01900000-0000-7000-8000-00000000dead', 1);

    Illuminate\Support\Facades\Log::spy();
    $this->artisan('inbox:consistency-check', ['--tenant' => $tenantId])->assertExitCode(1);
    Illuminate\Support\Facades\Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['metric'] ?? null) === 'inbox.consistency.drift')
        ->once();

    bindTenant($tenant);
    $truth = SystemViews::directQuery('unassigned')->pluck('id')->all();
    $now = $zsets->allIds('unassigned');
    sort($truth);
    sort($now);
    expect($now)->toBe($truth, 'the check reported the drift and left it there');

    $this->artisan('inbox:consistency-check', ['--tenant' => $tenantId])->assertExitCode(0);
});

it('review F: an HONESTLY EMPTY SAVED view is built ONCE — later reads neither rebuild it nor log a false "missing" warning', function (): void {
    [$tenant, $tenantId] = lossScene(2);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Empty Saved Reader');
    bindTenant($tenant);
    // Nothing in the scene is "resolved": the saved view is honestly empty.
    $savedId = app(SavedViews::class)->create($actor, 'Resolved only', ['status' => ['resolved']]);
    loseViewCache($tenantId); // marker and index gone: the first read must build it once

    Illuminate\Support\Facades\Log::spy();
    foreach ([1, 2, 3, 4] as $read) {
        $response = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?saved='.$savedId.'&limit=50');
        $response->assertOk();
        expect($response->json('total'))->toBe(0);
    }

    Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => ($context['metric'] ?? null) === 'inbox.view.rebuilt_on_read'
            && ($context['view_key'] ?? null) === 'saved:'.$savedId)
        ->once();
});

it('review F: a saved view whose set was evicted ALONE (marker kept) is still rebuilt when the database has rows for it', function (): void {
    [$tenant, $tenantId] = lossScene(3);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Loss Evicted Saved Reader');
    bindTenant($tenant);
    $savedId = app(SavedViews::class)->create($actor, 'All open', ['status' => ['open']]);
    $read = fn () => $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?saved='.$savedId.'&limit=50');
    expect($read()->json('total'))->toBe(3);

    bindTenant($tenant);
    app(ViewZsets::class)->flush('saved:'.$savedId); // the set alone; marker and index stay

    expect($read()->json('total'))->toBe(3, 'a saved view evicted alone was served empty');
});
