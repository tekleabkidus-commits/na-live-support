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
    asTenant($tenant, fn () => expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $retry->json('bulk_job_ids.0'))->pluck('ticket_id')->all())->toBe([$stays->identifier()]));
});

it('"select all" counts and changes only the tickets inside the scope, whatever list name the browser sends', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $actor = bulkScopeActor('Own', 'Bulk Scope Select');
    $colleague = User::factory()->create();
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'sel-mine'), 'open', ['assignee_id' => $actor->identifier()]);
    [$theirs] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'sel-theirs'), 'open', ['assignee_id' => $colleague->identifier()]);
    foreach ([$mine, $theirs] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }

    $mint = fn (string $key) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => $key]);
    expect($mint('my_open:'.$colleague->identifier())->status())->toBe(422, 'a colleague\'s own list was counted for me');

    $token = $mint('my_open:'.$actor->identifier());
    $token->assertStatus(201);
    expect($token->json('count'))->toBe(1);
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections/'.$token->json('id').'/execute', ['action' => 'priority', 'params' => ['priority' => 'urgent']])->assertOk();

    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $mine->identifier())->value('priority'))->toBe('urgent')
        ->and(DB::table('tickets')->where('id', $theirs->identifier())->value('priority'))->toBe('normal'));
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
