<?php

declare(strict_types=1);

use App\Domain\Tickets\Bulk\BulkOperation;
use App\Events\Conversations\RealtimePush;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| A group action is many single actions (Doc 03 FR-03, Doc 06 FR-25)
|--------------------------------------------------------------------------
|
| Doc 03 FR-03: "Scope applies to reads and to the object set on which action
| permissions operate." The single ticket doors check it; these tests hold the
| group doors to the same answer, for every one of FR-25's seven actions. A
| ticket outside the scope answers exactly like one that does not exist (C-10).
|
*/

/** A person with every permission the seven actions need, at one scope level. */
function bulkScopeActor(string $level, string $name): User
{
    $user = inboxScopedActor($level, $name);
    $user->role()->first()?->update(['permissions' => [
        'tickets.view', 'conversations.view', 'views.manage', 'tickets.assign', 'tickets.assign_self',
        'tickets.department.change', 'tickets.tags.manage', 'tickets.priority.change',
        'tickets.status.change', 'tickets.close', 'tickets.spam.mark', 'tickets.reply',
    ]]);
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** Needs the bound tenant: a transfer names a real department.
 *
 * @return array<string, mixed>
 */
function bulkScopeParams(string $action, User $actor): array
{
    return match ($action) {
        'assign' => ['assignee_id' => $actor->identifier()],
        'transfer' => ['department_id' => departmentFixture('Bulk Scope Target')],
        'tag' => ['tags' => ['fixture']],
        'priority' => ['priority' => 'urgent'],
        'resolve' => ['note' => '[FIXTURE] note'],
        'spam' => ['reason' => '[FIXTURE] spam reason'],
        default => [],
    };
}

function bulkScopeRow(Ticket $ticket): string
{
    return json_encode(DB::table('tickets')->where('id', $ticket->identifier())->first(), JSON_THROW_ON_ERROR);
}

it('refuses a ticket outside the scope in the same words as one that does not exist, and changes nothing', function (string $action): void {
    [$tenant, , $hidden] = ticketFixture($action === 'close' ? 'resolved' : 'open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Own '.$action);
    $before = bulkScopeRow($hidden);
    $params = bulkScopeParams($action, $actor);

    $send = fn (string $id) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/bulk', [
        'action' => $action, 'ticket_ids' => [$id], 'params' => $params,
    ]);
    $answer = $send($hidden->identifier());
    $missing = $send((string) Str::uuid7());

    $strip = fn ($response): array => array_diff_key((array) $response->json(), ['trace_id' => 1]);
    expect($answer->status())->toBe(422)
        ->and($missing->status())->toBe(422)
        ->and($strip($answer))->toBe($strip($missing), 'the answer tells the person that the hidden ticket exists (C-10)');

    asTenant($tenant, function () use ($hidden, $before): void {
        expect(bulkScopeRow($hidden))->toBe($before, 'a ticket outside the scope was changed')
            ->and(DB::table('ticket_bulk_jobs')->count())->toBe(0);
    });
})->with(BulkOperation::ACTIONS);

it('still does every one of the seven actions on a ticket inside the scope', function (string $action): void {
    [$tenant] = ticketFixture('open');
    $actor = bulkScopeActor('All', 'Bulk Scope All '.$action);
    $ticket = machineClosedTicket(anotherConversation($tenant->identifier(), 'bulk-in-'.$action), $action === 'close' ? 'resolved' : 'open');

    Queue::fake();
    Event::fake([RealtimePush::class]);
    $jobId = app(BulkOperation::class)->submit($actor, $action, [$ticket->identifier()], bulkScopeParams($action, $actor));
    app()->call([new App\Jobs\Tickets\TicketBulkJob($jobId), 'handle']);

    $item = DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->first();
    expect([$item->status, $item->failure_reason])->toBe(['ok', null]);
})->with(BulkOperation::ACTIONS);

it('asks again when the item runs: a ticket that left the scope after the click is not touched, the next one is', function (): void {
    [$tenant] = ticketFixture('open');
    $actor = bulkScopeActor('Own', 'Bulk Scope Live');
    $owned = fn (string $key): Ticket => inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), $key), 'open', ['assignee_id' => $actor->identifier()])[0];
    $left = $owned('bulk-left');
    $stays = $owned('bulk-stays');

    Queue::fake();
    Event::fake([RealtimePush::class]);
    $jobId = app(BulkOperation::class)->submit($actor, 'priority', [$left->identifier(), $stays->identifier()], ['priority' => 'urgent']);
    DB::table('tickets')->where('id', $left->identifier())->update(['assignee_id' => User::factory()->create()->identifier()]);
    app()->call([new App\Jobs\Tickets\TicketBulkJob($jobId), 'handle']);

    expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->pluck('failure_reason', 'ticket_id')->all())
        ->toBe([$left->identifier() => 'target_out_of_scope', $stays->identifier() => null])
        ->and(DB::table('tickets')->where('id', $left->identifier())->value('priority'))->toBe('normal')
        ->and(DB::table('tickets')->where('id', $stays->identifier())->value('priority'))->toBe('urgent');
});

it('"Retry the N that failed" leaves out a ticket that is no longer in the scope instead of refusing them all', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Retry');
    $owned = fn (string $key): Ticket => inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), $key), 'open', ['assignee_id' => $actor->identifier()])[0];
    $left = $owned('bulk-retry-left');
    $stays = $owned('bulk-retry-stays');

    // Both fail: an open ticket cannot be closed.
    $first = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/bulk', ['action' => 'close', 'ticket_ids' => [$left->identifier(), $stays->identifier()]])->assertStatus(201);
    asTenant($tenant, fn () => DB::table('tickets')->where('id', $left->identifier())->update(['assignee_id' => User::factory()->create()->identifier()]));

    $retry = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/bulk-jobs/'.$first->json('bulk_job_ids.0').'/retry');
    $retry->assertStatus(201);
    expect([$retry->json('resolved'), $retry->json('skipped')])->toBe([1, 1]);
    asTenant($tenant, fn () => expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $retry->json('bulk_job_ids.0'))->pluck('ticket_id')->all())->toBe([$stays->identifier()]));
});

it('"select all" takes the NAME of a list, never its stored key, and counts and changes only the person\'s own scope', function (): void {
    [$tenant, , $unassigned] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Select');
    $lead = bulkScopeActor('All', 'Bulk Scope Select Lead');
    $colleague = User::factory()->create();
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'sel-mine'), 'open', ['assignee_id' => $actor->identifier()]);
    [$theirs] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'sel-theirs'), 'open', ['assignee_id' => $colleague->identifier()]);
    foreach ([$mine, $theirs, $unassigned] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }

    $mint = fn (User $who, string $view) => $this->actingAs($who, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => $view]);

    // The stored keys of other people's lists and scopes: refused for everybody, also for scope All.
    foreach (['my_open:'.$colleague->identifier(), 'unassigned:scope:all', 'my_open:'.$lead->identifier()] as $key) {
        expect($mint($lead, $key)->status())->toBe(422, "the stored key {$key} was accepted from the browser");
    }
    // The company's unassigned tickets are not inside scope Own.
    expect($mint($actor, 'unassigned')->status())->toBe(422);
    expect($mint($lead, 'unassigned')->assertStatus(201)->json('count'))->toBe(1);

    // "My open" means the person who asks.
    $token = $mint($actor, 'my_open')->assertStatus(201);
    expect($token->json('count'))->toBe(1);
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections/'.$token->json('id').'/execute', ['action' => 'priority', 'params' => ['priority' => 'urgent']])->assertOk();

    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $mine->identifier())->value('priority'))->toBe('urgent')
        ->and(DB::table('tickets')->whereIn('id', [$theirs->identifier(), $unassigned->identifier()])->pluck('priority')->unique()->all())->toBe(['normal']));
});

it('one ticket that is no longer mine, or does not exist, does not stop the group: the others are done and the answer counts what was left out', function (): void {
    [$tenant, , $hidden] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Mixed');
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'mixed-mine'), 'open', ['assignee_id' => $actor->identifier()]);
    $send = fn (array $ids) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/bulk', ['action' => 'priority', 'ticket_ids' => $ids, 'params' => ['priority' => 'urgent']]);

    foreach ([$hidden->identifier(), (string) Str::uuid7()] as $other) {
        $answer = $send([$other, $mine->identifier()])->assertStatus(201);
        expect([$answer->json('resolved'), $answer->json('skipped')])->toBe([1, 1]);
        asTenant($tenant, fn () => expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $answer->json('bulk_job_ids.0'))->pluck('ticket_id')->all())->toBe([$mine->identifier()]));
    }
    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $mine->identifier())->value('priority'))->toBe('urgent')
        ->and(DB::table('tickets')->where('id', $hidden->identifier())->value('priority'))->toBe('normal'));
});

it('"select all" under the filter bar takes only what the filter shows, at the count and at the action', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Filter');
    [$high] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'filter-high'), 'open', ['assignee_id' => $actor->identifier(), 'priority' => 'high']);
    [$normal] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'filter-normal'), 'open', ['assignee_id' => $actor->identifier()]);
    foreach ([$high, $normal] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }
    $mint = fn (array $filters) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'my_open', 'filters' => $filters]);

    $token = $mint(['priority' => ['high']])->assertStatus(201);
    expect($token->json('count'))->toBe(1)
        ->and($mint(['no_such_filter' => 1])->status())->toBe(422);
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections/'.$token->json('id').'/execute', ['action' => 'priority', 'params' => ['priority' => 'urgent']])->assertOk();

    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $high->identifier())->value('priority'))->toBe('urgent')
        ->and(DB::table('tickets')->where('id', $normal->identifier())->value('priority'))->toBe('normal', 'a ticket that the filter hid was changed'));
});

it('"select all" also works in a saved list, inside the person\'s own scope', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Saved');
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'saved-mine'), 'open', ['assignee_id' => $actor->identifier(), 'priority' => 'high']);
    [$hidden] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'saved-hidden'), 'open', ['priority' => 'high']);
    foreach ([$mine, $hidden] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }
    $viewId = (string) Str::uuid7();
    DB::table('inbox_saved_views')->insert([
        'id' => $viewId, 'tenant_id' => $tenant->identifier(), 'name' => 'Fixture High', 'owner_user_id' => $actor->identifier(),
        'filters' => json_encode(['priority' => ['high']], JSON_THROW_ON_ERROR),
    ]);

    $token = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'saved:'.$viewId])->assertStatus(201);
    expect($token->json('count'))->toBe(1);
});

it('a Team Leader cannot pull a ticket of another department into their own with a group transfer', function (): void {
    [$tenant, , $elsewhere] = ticketFixture('open');
    activateTenant($tenant);
    $leader = bulkScopeActor('Dept', 'Bulk Scope Leader');
    [$ours, $theirs] = asTenant($tenant, function () use ($tenant, $leader, $elsewhere): array {
        $ours = departmentFixture('Leader Department');
        $theirs = departmentFixture('Other Department');
        DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'user_id' => $leader->identifier(), 'department_id' => $ours, 'kind' => 'direct']);
        DB::table('tickets')->where('id', $elsewhere->identifier())->update(['department_id' => $theirs]);

        return [$ours, $theirs];
    });

    $this->actingAs($leader, 'staff')->postJson('https://localhost/inbox/bulk', [
        'action' => 'transfer', 'ticket_ids' => [$elsewhere->identifier()], 'params' => ['department_id' => $ours],
    ])->assertStatus(422);

    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $elsewhere->identifier())->value('department_id'))->toBe($theirs));
});

it('the progress list shows no number of a ticket that is outside the scope by now — the reason stays', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Numbers');
    $owned = fn (string $key): Ticket => inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), $key), 'open', ['assignee_id' => $actor->identifier()])[0];
    $left = $owned('bulk-number-left');
    $stays = $owned('bulk-number-stays');

    // Both fail: an open ticket cannot be closed.
    $job = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/bulk', ['action' => 'close', 'ticket_ids' => [$left->identifier(), $stays->identifier()]])->assertStatus(201)->json('bulk_job_ids.0');
    asTenant($tenant, fn () => DB::table('tickets')->where('id', $left->identifier())->update(['assignee_id' => User::factory()->create()->identifier()]));

    $answer = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/bulk-jobs?ids[]='.$job)->assertOk();
    expect($answer->json('jobs.0.failed_count'))->toBe(2)
        ->and($answer->json('jobs.0.failed'))->toBe([
            ['number' => null, 'reason' => 'illegal_transition'],
            ['number' => (int) $stays->getAttribute('number'), 'reason' => 'illegal_transition'],
        ]);
});

it('Doc 11 BR-02 / N-11: no group action takes a ticket out of the gambling-help queue — not even by an RG-permitted person, and the reason does not name the queue', function (string $action): void {
    [$tenant] = ticketFixture('open');
    bindTenant($tenant);
    app(App\Domain\Org\Seeding\OrganizationSeeder::class)->seed();
    $actor = bulkScopeActor('All', 'Bulk Scope RG '.$action);
    $permissions = (array) $actor->role()->first()?->getAttribute('permissions');
    $actor->role()->first()?->update(['permissions' => [...$permissions, 'customers.rg_flag.view', 'supervision.reassign']]);
    app(CapabilityCacheInvalidator::class)->forgetUser($actor);

    $rg = machineClosedTicket(anotherConversation($tenant->identifier(), 'bulk-rg'), 'open');
    $plain = machineClosedTicket(anotherConversation($tenant->identifier(), 'bulk-plain'), 'open');
    DB::table('tickets')->where('id', $rg->identifier())->update(['queue_id' => DB::table('queues')->where('is_rg', true)->value('id')]);
    DB::table('tickets')->where('id', $plain->identifier())->update(['queue_id' => DB::table('queues')->where('is_rg', false)->value('id')]);
    $before = bulkScopeRow($rg);

    Queue::fake();
    Event::fake([RealtimePush::class]);
    $jobId = app(BulkOperation::class)->submit($actor, $action, [$rg->identifier(), $plain->identifier()], bulkScopeParams($action, $actor));
    app()->call([new App\Jobs\Tickets\TicketBulkJob($jobId), 'handle']);

    expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->pluck('failure_reason', 'ticket_id')->all())
        ->toBe([$rg->identifier() => 'operation_refused', $plain->identifier() => null])
        ->and(bulkScopeRow($rg))->toBe($before, 'a group action moved a gambling-help ticket');
})->with(['transfer', 'assign']);

/** Runs one group action and returns [the reason stored for each ticket, the reasons the summary event carries].
 *
 * @param  list<Ticket>  $tickets
 * @param  array<string, mixed>  $params
 * @return array{0: list<string|null>, 1: list<string|null>}
 */
function bulkReasons(User $actor, string $action, array $tickets, array $params, ?Closure $beforeRun = null): array
{
    Queue::fake();
    Event::fake([RealtimePush::class]);
    $jobId = app(BulkOperation::class)->submit($actor, $action, array_map(fn (Ticket $t): string => $t->identifier(), $tickets), $params);
    $beforeRun?->__invoke();
    app()->call([new App\Jobs\Tickets\TicketBulkJob($jobId), 'handle']);
    $summary = json_decode((string) DB::table('outbox')->where('name', 'ticket.bulk_completed')->whereRaw("payload->>'bulk_job_id' = ?", [$jobId])->value('payload'), true, 16, JSON_THROW_ON_ERROR);

    return [
        DB::table('ticket_bulk_job_items')->where('bulk_job_id', $jobId)->orderBy('position')->pluck('failure_reason')->all(),
        array_column($summary['failed'], 'reason'),
    ];
}

/** One ticket in the gambling-help queue and one in an ordinary queue, both assigned to the person.
 *
 * @return array{0: Ticket, 1: Ticket}
 */
function bulkRgPair(string $tenantId, User $owner): array
{
    app(App\Domain\Org\Seeding\OrganizationSeeder::class)->seed();
    $made = [];
    foreach (['rg' => true, 'plain' => false] as $key => $isRg) {
        [$ticket] = inboxTicketRow($tenantId, anotherConversation($tenantId, 'bulk-pair-'.$key), 'open', ['assignee_id' => $owner->identifier()]);
        DB::table('tickets')->where('id', $ticket->identifier())->update(['queue_id' => DB::table('queues')->where('is_rg', $isRg)->value('id')]);
        $made[] = $ticket;
    }

    return $made;
}

it('Doc 08 BR-03: when a group action refuses tickets for different causes, a person without the RG right reads one and the same reason on each', function (string $action): void {
    [$tenant] = ticketFixture('open');
    bindTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Neutral '.$action);
    [$rg, $plain] = bulkRgPair($tenant->identifier(), $actor);
    $before = bulkScopeRow($rg);

    // The ordinary ticket is refused because it left the scope after the click.
    $reasons = bulkReasons($actor, $action, [$rg, $plain], bulkScopeParams($action, $actor),
        fn () => DB::table('tickets')->where('id', $plain->identifier())->update(['assignee_id' => User::factory()->create()->identifier()]));

    expect($reasons)->toBe([['group_not_changed', 'group_not_changed'], ['group_not_changed', 'group_not_changed']])
        ->and(bulkScopeRow($rg))->toBe($before);
})->with(['transfer', 'assign']);

it('a group action that cannot work at all answers the same for every ticket, with and without the RG right', function (string $action, bool $permitted, string $case): void {
    [$tenant] = ticketFixture('open');
    bindTenant($tenant);
    $actor = bulkScopeActor('All', 'Bulk Impossible '.$action.$case);
    $permissions = (array) $actor->role()->first()?->getAttribute('permissions');
    if ($permitted) {
        $permissions = [...$permissions, 'customers.rg_flag.view', 'supervision.reassign'];
    }
    if ($case === 'no permission') {
        $permissions = array_values(array_diff($permissions, ['tickets.assign', 'tickets.department.change']));
    }
    $actor->role()->first()?->update(['permissions' => $permissions]);
    app(CapabilityCacheInvalidator::class)->forgetUser($actor);
    [$rg, $plain] = bulkRgPair($tenant->identifier(), $actor);

    $params = match ($case) {
        'no permission' => bulkScopeParams($action, $actor),
        'no parameters' => [],
        default => ['assignee_id' => (string) Str::uuid7(), 'department_id' => ' '],
    };
    [$stored, $sent] = bulkReasons($actor, $action, [$rg, $plain], $params);

    expect($stored[0])->not->toBeNull()
        ->and($stored[0])->toBe($stored[1], 'the answer tells which ticket is in the gambling-help queue')
        ->and($sent)->toBe($stored)
        ->and($stored[0] === 'group_not_changed')->toBe(! $permitted);
})->with(['transfer', 'assign'])->with([false, true])->with(['impossible target', 'no parameters', 'no permission']);

it('a refused group action leaves nothing behind for the gambling-help ticket: no event, no audit entry', function (string $action): void {
    [$tenant] = ticketFixture('open');
    bindTenant($tenant);
    $actor = bulkScopeActor('All', 'Bulk Traces '.$action);
    [$rg] = bulkRgPair($tenant->identifier(), $actor);

    bulkReasons($actor, $action, [$rg], bulkScopeParams($action, $actor));

    expect(DB::table('outbox')->whereIn('name', ['ticket.assigned', 'ticket.transferred'])->whereRaw("payload->>'ticket_id' = ?", [$rg->identifier()])->count())->toBe(0)
        ->and(DB::table('audit_log')->whereIn('action_key', ['ticket.assigned', 'ticket.transferred'])->where('entity_id', $rg->identifier())->count())->toBe(0);
})->with(['transfer', 'assign']);

it('"select all" counts by the ticket as it is now: one that was given to a colleague a moment ago is not counted and not changed, also while the list still holds it', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Stale');
    $colleague = User::factory()->create();
    [$stays] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'stale-stays'), 'open', ['assignee_id' => $actor->identifier()]);
    [$left] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'stale-left'), 'open', ['assignee_id' => $actor->identifier()]);
    foreach ([$stays, $left] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }
    $post = fn (string $path, array $body) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections'.$path, $body);

    $before = $post('', ['view_key' => 'my_open'])->assertStatus(201);
    expect($before->json('count'))->toBe(2);
    // The list is not rebuilt.
    asTenant($tenant, fn () => DB::table('tickets')->where('id', $left->identifier())->update(['assignee_id' => $colleague->identifier()]));

    expect($post('', ['view_key' => 'my_open'])->assertStatus(201)->json('count'))->toBe(1);
    $answer = $post('/'.$before->json('id').'/execute', ['action' => 'priority', 'params' => ['priority' => 'urgent']])->assertOk();
    expect([$answer->json('resolved'), $answer->json('skipped')])->toBe([1, 1]);
    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $stays->identifier())->value('priority'))->toBe('urgent')
        ->and(DB::table('tickets')->where('id', $left->identifier())->value('priority'))->toBe('normal'));
});
