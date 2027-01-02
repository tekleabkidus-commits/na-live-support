<?php

declare(strict_types=1);

use App\Domain\Inbox\Selection\SelectionTokens;
use App\Domain\Tickets\Bulk\BulkOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| T-05 / SEC-06 / EC-02 / EC-05 (S07 step 7) — the token proofs the plan
| ordered BEFORE any bulk wiring. Sabotages #3 and #4 target this file.
|--------------------------------------------------------------------------
*/

function selectionScene(int $tickets, ?string $assignee = null): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open', $assignee !== null ? ['assignee_id' => $assignee] : []);
    $tenantId = $tenant->identifier();
    $ids = [$ticket->identifier()];

    $apply = function (App\Models\Ticket $t, App\Models\Conversation $c) use ($tenantId): void {
        runListProjector(inboxSeedEvent('ticket.created', [
            'tenant_id' => $tenantId, 'ticket_id' => $t->identifier(),
            'conversation_id' => $c->identifier(), 'customer_id' => $t->customer_id,
            'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
        ]));
    };
    $apply($ticket, $conversation);

    for ($i = 2; $i <= $tickets; $i++) {
        $c = anotherConversation($tenantId, "sel-{$i}");
        [$t] = inboxTicketRow($tenantId, $c, 'open', $assignee !== null ? ['assignee_id' => $assignee] : []);
        $ids[] = $t->identifier();
        $apply($t, $c);
    }

    return [$tenant, $tenantId, $ids];
}

it('T-05: mint carries the TRUE count; execution resolves the CURRENT membership with the drift report — "N items left the view and were skipped" is server truth (EC-02\'s tray renders it)', function (): void {
    [$tenant, $tenantId, $ids] = selectionScene(5);
    $actor = inboxScopedActor('All', 'S07 Sel Drift');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'S07 Sel Drift Role');
    $tokens = app(SelectionTokens::class);

    $minted = $tokens->mint($actor, 'unassigned');
    expect($minted['count'])->toBe(5, 'the token does not carry the true count at mint');

    // Two tickets LEAVE the view between mint and execute (resolved via the
    // direct fixture write + the projector — the live membership moves).
    foreach (array_slice($ids, 0, 2) as $goneId) {
        DB::table('tickets')->where('id', $goneId)->update(['status' => 'resolved']);
        $conversationId = (string) DB::table('tickets')->where('id', $goneId)->value('conversation_id');
        runListProjector(inboxSeedEvent('ticket.status_changed', [
            'tenant_id' => $tenantId, 'ticket_id' => $goneId,
            'conversation_id' => $conversationId, 'old_status' => 'open',
            'new_status' => 'resolved', 'actor_type' => 'agent', 'actor_id' => null,
        ]));
    }

    $result = $tokens->execute($actor, $minted['id'], 'priority', ['priority' => 'high']);
    expect($result['resolved'])->toBe(3, 'execution did not resolve the CURRENT membership')
        ->and($result['skipped'])->toBe(2, 'the drift report lost the items that left the view')
        ->and($result['bulk_job_ids'])->toHaveCount(1);

    // The bulk job really targeted the three CURRENT members, none departed.
    /** @var object{total: int} $job */
    $job = DB::table('ticket_bulk_jobs')->where('id', $result['bulk_job_ids'][0])->first();
    expect((int) $job->total)->toBe(3);
});

it('SEC-06: the token is USER-BOUND (a colleague gets the same silent not-found) and SINGLE-USE (the second execute refuses — sabotage #4 goes red here)', function (): void {
    [$tenant, $tenantId] = selectionScene(3);
    $minter = inboxScopedActor('All', 'S07 Sel Owner');
    grantPermissions($minter, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'S07 Sel Owner Role');
    $colleague = inboxScopedActor('All', 'S07 Sel Colleague');
    grantPermissions($colleague, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'S07 Sel Colleague Role');
    $tokens = app(SelectionTokens::class);

    $minted = $tokens->mint($minter, 'unassigned');

    // USER-BOUND: the colleague's attempt answers exactly like a missing
    // token — no existence probing (C-10), nothing consumed.
    expect(fn () => $tokens->execute($colleague, $minted['id'], 'priority', ['priority' => 'high']))
        ->toThrow(DomainException::class, 'token_not_found');
    expect(DB::table('inbox_selection_tokens')->where('id', $minted['id'])->value('consumed_at'))->toBeNull('a foreign attempt consumed the token');

    // SINGLE-USE: first execute lands; the replay refuses on the latch.
    $tokens->execute($minter, $minted['id'], 'priority', ['priority' => 'high']);
    expect(fn () => $tokens->execute($minter, $minted['id'], 'priority', ['priority' => 'high']))
        ->toThrow(DomainException::class, 'token_consumed');
});

it('EC-05: a selection past the Doc 06 cap executes as QUEUED BATCHES — every submitted batch ≤ BulkOperation::MAX_ITEMS (sabotage #3: chunking removed → Doc 06\'s own bulk-limit refusal turns this red)', function (): void {
    [$tenant, $tenantId] = selectionScene(BulkOperation::MAX_ITEMS + 1); // 201
    $actor = inboxScopedActor('All', 'S07 Sel Chunks');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'S07 Sel Chunks Role');
    $tokens = app(SelectionTokens::class);

    $minted = $tokens->mint($actor, 'unassigned');
    expect($minted['count'])->toBe(BulkOperation::MAX_ITEMS + 1);

    $result = $tokens->execute($actor, $minted['id'], 'priority', ['priority' => 'high']);
    expect($result['resolved'])->toBe(BulkOperation::MAX_ITEMS + 1)
        ->and($result['bulk_job_ids'])->toHaveCount(2, 'the 201-intent did not chunk into queued batches');

    // The Doc 06 cap holds on EVERY submitted batch — and the batches sum to
    // the whole selection (nothing silently dropped).
    $totals = DB::table('ticket_bulk_jobs')->whereIn('id', $result['bulk_job_ids'])->pluck('total')->all();
    foreach ($totals as $total) {
        expect((int) $total)->toBeLessThanOrEqual(BulkOperation::MAX_ITEMS, 'a submitted batch exceeds FR-25\'s cap');
    }
    expect(array_sum($totals))->toBe(BulkOperation::MAX_ITEMS + 1);
});

it('the HTTP doors: both ride views.manage (the R-26 principle, third application — a token row is a workspace write); execute audited with action + drift counts (SEC-03); a consumed token answers 409 with the stable code', function (): void {
    [$tenant, $tenantId] = selectionScene(3);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'S07 Sel HTTP');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'S07 Sel HTTP Role');

    $minted = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'unassigned']);
    $minted->assertStatus(201);
    expect($minted->json('count'))->toBe(3);

    $executed = $this->actingAs($actor, 'staff')->postJson("https://localhost/inbox/selections/{$minted->json('id')}/execute", ['action' => 'priority', 'params' => ['priority' => 'high']]);
    $executed->assertOk();
    expect($executed->json('resolved'))->toBe(3)
        ->and($executed->json('skipped'))->toBe(0);

    asTenant($tenant, function (): void {
        expect(DB::table('audit_log')->where('action_key', 'inbox.selection_executed')->count())->toBeGreaterThanOrEqual(1);
    });

    $replay = $this->actingAs($actor, 'staff')->postJson("https://localhost/inbox/selections/{$minted->json('id')}/execute", ['action' => 'priority', 'params' => ['priority' => 'high']]);
    $replay->assertStatus(409);
});

it('R-26 third application, the EXECUTED refusal: a Read Only-shaped actor (view keys only, no views.manage) is refused at BOTH selection doors — the sweep\'s zero-writes bar holds by computed physics, not by this route\'s good manners', function (): void {
    [$tenant, $tenantId] = selectionScene(3);
    activateTenant($tenant);
    $reader = grantPermissions(User::factory()->create(), ['tickets.view', 'conversations.view'], 'S07 Sel Reader Role');

    $mint = $this->actingAs($reader, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'unassigned']);
    $mint->assertStatus(403);
    asTenant($tenant, function (): void {
        expect(DB::table('inbox_selection_tokens')->count())->toBe(0, 'the refused mint still wrote a token row');
    });

    $execute = $this->actingAs($reader, 'staff')->postJson('https://localhost/inbox/selections/'.Illuminate\Support\Str::uuid7().'/execute', ['action' => 'priority', 'params' => ['priority' => 'high']]);
    $execute->assertStatus(403);
});

it('FR-24: "Has draft" is the viewer\'s own open draft — the list, its number and "select all" hold the same tickets, and nobody learns of a colleague\'s draft', function (): void {
    [$tenant, $tenantId, [$plain, $mine, $colleagues, $sent, $both, $emptied, $answered]] = selectionScene(7);
    activateTenant($tenant);
    $actor = grantPermissions(inboxScopedActor('All', 'Fixture Drafter'), ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'Fixture Drafter Role');
    $colleague = inboxScopedActor('All', 'Fixture Colleague');
    $draft = static function (string $ticketId, User $user, bool $cleared = false) use ($tenantId): void {
        DB::table('message_drafts')->insert([
            'id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $user->identifier(),
            'conversation_id' => DB::table('tickets')->where('id', $ticketId)->value('conversation_id'),
            'body' => $cleared ? null : 'fixture draft', 'cleared_at' => $cleared ? DB::raw('clock_timestamp()') : null,
        ]);
    };
    $draft($mine, $actor);
    $draft($colleagues, $colleague);
    $draft($sent, $actor, cleared: true);
    $draft($both, $actor);
    $draft($both, $colleague);
    // Through the real door: a text that was taken out again, and the empty save after a reply was sent.
    $drafts = app(App\Domain\Conversations\Drafts\DraftStore::class);
    foreach ([$emptied, $answered] as $ticketId) {
        $chat = App\Models\Conversation::query()->findOrFail(DB::table('tickets')->where('id', $ticketId)->value('conversation_id'));
        $drafts->save($actor, $chat, 'fixture words', null);
        if ($ticketId === $answered) {
            $drafts->clearOnSend($actor, $chat);
        }
        $drafts->save($actor, $chat, null, null);
    }
    $before = DB::table('tickets')->pluck('priority', 'id')->all();

    $list = fn (User $user, array $filters, string $how = ''): array => tap(
        $this->actingAs($user, 'staff')->getJson('https://localhost/inbox/list?view=unassigned&filters='.urlencode((string) json_encode($filters)).$how)->assertOk(),
        static fn ($answer) => expect($answer->json('total'))->toBe(count($answer->json('rows'))),
    )->collect('rows')->pluck('ticket_id')->sort()->values()->all();
    $these = static fn (string ...$ids): array => collect($ids)->sort()->values()->all();

    // "Select all" first: the action takes these two and no other.
    $token = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'unassigned', 'filters' => ['has_draft' => true]])->assertCreated();
    expect($token->json('count'))->toBe(2);
    $this->actingAs($actor, 'staff')->postJson("https://localhost/inbox/selections/{$token->json('id')}/execute", ['action' => 'priority', 'params' => ['priority' => 'urgent']])
        ->assertOk()->assertJson(['resolved' => 2, 'skipped' => 0]);
    asTenant($tenant, function () use ($before, $mine, $both): void {
        expect(DB::table('tickets')->pluck('priority', 'id')->all())->toEqual([...$before, $mine => 'urgent', $both => 'urgent']);
    });

    // The mark on the row says the same.
    $marked = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?view=unassigned')->collect('rows')->where('has_draft', true)->pluck('ticket_id')->all();
    expect($these(...$marked))->toBe($these($mine, $both));

    expect($list($actor, ['has_draft' => true]))->toBe($these($mine, $both))
        ->and($list($actor, ['has_draft' => true], '&sort=created'))->toBe($these($mine, $both))
        ->and($list($actor, ['has_draft' => false]))->toBe($these($plain, $colleagues, $sent, $emptied, $answered))
        ->and($list($actor, ['has_draft' => true, 'priority' => ['low']]))->toBe([])
        ->and($list($colleague, ['has_draft' => true]))->toBe($these($colleagues, $both));
});

it('FR-06: a saved view with "Has draft" holds the drafts of the person who looks — list, sorted list, number and "select all", inside its other filters', function (): void {
    [$tenant, $tenantId, [$plain, $mine, $urgent, $colleagues]] = selectionScene(4);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Fixture Saved Drafts');
    $colleague = grantPermissions(inboxScopedActor('All', 'Fixture Second Reader'), ['tickets.view', 'conversations.view', 'views.manage', 'tickets.priority.change'], 'Fixture Second Reader Role');
    foreach ([[$mine, $actor], [$urgent, $actor], [$colleagues, $colleague]] as [$ticketId, $user]) {
        DB::table('message_drafts')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $user->identifier(),
            'conversation_id' => DB::table('tickets')->where('id', $ticketId)->value('conversation_id'), 'body' => 'fixture draft']);
    }
    DB::table('tickets')->where('id', $urgent)->update(['priority' => 'urgent']);
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($urgent);
    $views = app(App\Domain\Inbox\Views\SavedViews::class);
    $view = $views->create($actor, 'Fixture drafts', ['has_draft' => true]);
    $calm = $views->create($actor, 'Fixture calm drafts', ['has_draft' => true, 'priority' => ['normal', 'low', 'high']]);
    $none = $views->create($actor, 'Fixture without draft', ['has_draft' => false]);

    $holds = function (User $user, string $saved, array $ids, array $filters = []): void {
        $ids = collect($ids)->sort()->values()->all();
        $extra = $filters === [] ? '' : '&filters='.urlencode((string) json_encode($filters));
        foreach (['', '&sort=created', '&limit=1'] as $how) {
            $rows = collect();
            $cursor = null;
            do {
                $page = $this->actingAs($user, 'staff')->getJson('https://localhost/inbox/list?saved='.$saved.$extra.$how.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk();
                expect($page->json('total'))->toBe(count($ids));
                $rows = $rows->concat($page->collect('rows')->pluck('ticket_id'));
                $cursor = $page->json('next_cursor');
            } while (is_string($cursor) && $rows->count() < 10);
            expect($rows->sort()->values()->all())->toBe($ids);
        }
        $all = $this->actingAs($user, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'saved:'.$saved, 'filters' => $filters]);
        $ids === [] ? $all->assertStatus(422) : expect($all->assertCreated()->json('count'))->toBe(count($ids));
    };

    $holds($actor, $view, [$mine, $urgent]);
    $holds($actor, $calm, [$mine]);
    $holds($actor, $none, [$plain, $colleagues]);
    $holds($actor, $view, [$urgent], ['priority' => ['urgent']]);   // the filter bar narrows it further
    $holds($actor, $view, [], ['has_draft' => false]);              // and never widens it
    $holds($colleague, $view, [$colleagues]);                       // the same view, another reader: their own

    // At the action the view is asked again: a draft that was sent meanwhile is out.
    $token = $this->actingAs($colleague, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'saved:'.$view])->assertCreated();
    bindTenant($tenant);
    DB::table('message_drafts')->where('user_id', $colleague->identifier())->update(['body' => null, 'cleared_at' => DB::raw('clock_timestamp()')]);
    $this->actingAs($colleague, 'staff')->postJson("https://localhost/inbox/selections/{$token->json('id')}/execute", ['action' => 'priority', 'params' => ['priority' => 'low']])
        ->assertOk()->assertJson(['resolved' => 0, 'skipped' => 1]);
});

it('FR-06: "Has draft" added to an open saved view — the next page is asked for with the old page\'s cursor and answers, and the order stays oldest first', function (): void {
    [$tenant, $tenantId, $ids] = selectionScene(4);
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'Fixture View Editor');
    foreach (array_slice($ids, 0, 3) as $ticketId) {
        DB::table('message_drafts')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $actor->identifier(),
            'conversation_id' => DB::table('tickets')->where('id', $ticketId)->value('conversation_id'), 'body' => 'fixture draft']);
    }
    $views = app(App\Domain\Inbox\Views\SavedViews::class);
    $view = $views->create($actor, 'Fixture edited', ['status' => ['new', 'open']]);
    $page = fn (string $more = '') => $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/list?saved='.$view.$more)->assertOk();

    $order = $page()->collect('rows')->pluck('ticket_id')->all();
    $ofSet = urlencode((string) $page('&limit=2')->json('next_cursor'));
    bindTenant($tenant);
    $views->update($actor, $view, 'Fixture edited', ['status' => ['new', 'open'], 'has_draft' => true]);

    $expected = array_values(array_intersect($order, array_slice($ids, 0, 3)));
    expect($page()->collect('rows')->pluck('ticket_id')->all())->toBe($expected);
    foreach (['', '&sort=priority', '&sort=created', '&sort=sla_due'] as $sort) {
        expect($page('&cursor='.$ofSet.$sort)->json('rows'))->toHaveCount(3);
    }

    // And back: the filter is taken out while a page of drafts is open.
    $ofDrafts = urlencode((string) $page('&limit=2')->json('next_cursor'));
    bindTenant($tenant);
    $views->update($actor, $view, 'Fixture edited', ['status' => ['new', 'open']]);
    expect($page('&cursor='.$ofDrafts)->collect('rows')->pluck('ticket_id')->all())->toBe($order);
});
