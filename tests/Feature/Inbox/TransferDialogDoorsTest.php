<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| B1-S04's transfer dialog (Doc 06 FR-22, SEC-01) and FR-23's department path
|--------------------------------------------------------------------------
| What the dialog offers and says is asked from the same rule the door acts
| on: only places inside the person's scope, and whether the assignee stays.
*/

/** @param  list<string>  $permissions */
function transferActor(string $level, array $permissions, string $roleName): User
{
    $role = App\Models\Role::query()->create([
        'name' => $roleName, 'color' => 'role-agent', 'permissions' => ['tickets.view', 'conversations.view', ...$permissions],
        'scopes' => ['tickets' => $level, 'conversations' => $level, 'customers' => $level, 'reports' => $level],
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

function memberOf(User $user, string ...$departments): void
{
    foreach ($departments as $department) {
        DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $user->tenantId(), 'user_id' => $user->identifier(), 'department_id' => $department, 'kind' => 'direct']);
    }
}

/** @return array{0: App\Models\Tenant, 1: Conversation, 2: Ticket, 3: string, 4: string, 5: string} tenant, chat, ticket in A, departments A, B, C */
function transferScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    [$a, $b, $c] = [departmentFixture('Alpha'), departmentFixture('Beta'), departmentFixture('Gamma')];
    Ticket::query()->whereKey($ticket->identifier())->update(['department_id' => $a]);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());

    return [$tenant, $conversation, $ticket->refresh(), $a, $b, $c];
}

const MOVES = ['tickets.department.change', 'tickets.note'];

it('SEC-01: the dialog lists only the departments inside the scope, and says per department whether the assignee stays — as the door then does', function (): void {
    [$tenant, , $ticket, $a, $b, $c] = transferScene();
    $actor = transferActor('Dept', MOVES, 'Transfer Dept');
    memberOf($actor, $a, $b);
    $holder = transferActor('Dept', [], 'Transfer Holder');
    memberOf($holder, $a);
    Ticket::query()->whereKey($ticket->identifier())->update(['assignee_id' => $holder->identifier()]);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());

    $options = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer-options')->assertOk();
    expect($options->json('assignee_name'))->toBe($holder->name);
    $listed = collect($options->json('departments'))->keyBy('id');
    expect($listed->keys()->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all(), 'a department outside the scope is named')
        ->and($listed[$a]['keeps_assignee'])->toBeTrue()
        ->and($listed[$b]['keeps_assignee'])->toBeFalse()
        ->and($listed[$b]['queues'][0]['name'])->toBe('Beta');

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer', ['department_id' => $c])
        ->assertStatus(422)->assertJsonPath('refusal_code', 'target_out_of_scope');
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer', ['department_id' => $b])
        ->assertOk()->assertJsonPath('assignee_kept', false)->assertJsonPath('changed', true)->assertJsonPath('still_visible', true);
    asTenant($tenant, fn () => expect($ticket->fresh()->assignee_id)->toBeNull());
});

it('a Team scope reaches the departments of the team\'s queues — for the mover and for the assignee', function (): void {
    [$tenant, , $ticket, $a, $b, $c] = transferScene();
    $actor = transferActor('Team', MOVES, 'Transfer Team');
    memberOf($actor, $c); // a department membership is not a team's reach
    $team = (string) Str::uuid7();
    DB::table('teams')->insert(['id' => $team, 'tenant_id' => $tenant->getKey(), 'name' => 'Fixture Team']);
    DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getKey(), 'team_id' => $team, 'user_id' => $actor->identifier()]);
    foreach ([$a, $b] as $department) {
        DB::table('queue_teams')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getKey(), 'team_id' => $team, 'queue_id' => DB::table('departments')->where('id', $department)->value('default_queue_id')]);
    }

    $listed = $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer-options')->assertOk()->json('departments');
    expect(collect($listed)->pluck('id')->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all());
});

it('the chosen queue holds the ticket, and routing keeps it there; a queue of another department is unknown', function (): void {
    [$tenant, , $ticket, , $b, $c] = transferScene();
    $actor = transferActor('All', MOVES, 'Transfer Queue');
    $chosen = (string) Str::uuid7();
    DB::table('queues')->insert(['id' => $chosen, 'tenant_id' => $tenant->getKey(), 'department_id' => $b, 'name' => 'Withdrawals']);
    $foreign = DB::table('departments')->where('id', $c)->value('default_queue_id');
    $url = 'https://localhost/inbox/t/'.$ticket->identifier().'/transfer';

    $this->actingAs($actor, 'staff')->postJson($url, ['department_id' => $b, 'queue_id' => $foreign])
        ->assertStatus(422)->assertJsonPath('refusal_code', 'queue_not_found');
    $this->actingAs($actor, 'staff')->postJson($url, ['department_id' => $b, 'queue_id' => $chosen])->assertOk();

    asTenant($tenant, function () use ($ticket, $chosen): void {
        (new TicketTransferredRouter(relayOutboxRow('ticket.transferred')))->handle(app(RoutingPipeline::class));
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('queue_id'))->toBe($chosen, 'routing put the ticket somewhere else than the person said');
    });
});

it('a double press moves once: one event, one audit entry, one note; the note stays internal', function (): void {
    [$tenant, $conversation, $ticket, , $b] = transferScene();
    $actor = transferActor('All', MOVES, 'Transfer Twice');
    $body = ['department_id' => $b, 'note' => 'Receipt is in the chat.'];
    $url = 'https://localhost/inbox/t/'.$ticket->identifier().'/transfer';

    $this->actingAs($actor, 'staff')->postJson($url, $body)->assertOk()->assertJsonPath('changed', true);
    $this->actingAs($actor, 'staff')->postJson($url, $body)->assertOk()->assertJsonPath('changed', false);

    asTenant($tenant, function () use ($conversation, $ticket): void {
        $notes = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'note')->get();
        expect($notes)->toHaveCount(1)->and((bool) $notes[0]->is_internal)->toBeTrue()
            ->and(DB::table('outbox')->where('name', 'ticket.transferred')->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action_key', 'ticket.transferred')->where('entity_id', $ticket->identifier())->count())->toBe(1);
    });
});

it('a note needs its own permission, and without it nothing moves', function (): void {
    [$tenant, , $ticket, $a, $b] = transferScene();
    $actor = transferActor('All', ['tickets.department.change'], 'Transfer No Note');

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer', ['department_id' => $b, 'note' => 'x'])
        ->assertStatus(422)->assertJsonPath('refusal_code', 'field_not_permitted');
    asTenant($tenant, fn () => expect($ticket->fresh()->department_id)->toBe($a));
});

it('C-10 and permissions at the two reading doors', function (): void {
    [, , $ticket] = transferScene();
    $outside = transferActor('Own', [...MOVES, 'tickets.escalate'], 'Transfer Outside');
    $reader = transferActor('All', [], 'Transfer Reader');

    foreach (['transfer-options', 'escalation-targets'] as $door) {
        $this->actingAs($outside, 'staff')->getJson('https://localhost/inbox/t/'.$ticket->identifier().'/'.$door)->assertNotFound();
        $this->actingAs($outside, 'staff')->getJson('https://localhost/inbox/t/'.Str::uuid7().'/'.$door)->assertNotFound();
        $this->actingAs($reader, 'staff')->getJson('https://localhost/inbox/t/'.$ticket->identifier().'/'.$door)->assertForbidden();
    }
});

it('N-11: the dialog of a held ticket looks like any other, and the move is refused in the one calm sentence', function (): void {
    [$tenant, $conversation, $ticket, , $b] = transferScene();
    app(OrganizationSeeder::class)->seed();
    $actor = transferActor('All', MOVES, 'Transfer Held');
    $url = 'https://localhost/inbox/t/'.$ticket->identifier();
    $before = $this->actingAs($actor, 'staff')->getJson($url.'/transfer-options')->assertOk()->json();
    asTenant($tenant, fn () => DB::table('customers')->where('id', $conversation->customer_id)->update(['rg_flag' => true]));

    expect($this->actingAs($actor, 'staff')->getJson($url.'/transfer-options')->assertOk()->json())->toBe($before);
    $this->actingAs($actor, 'staff')->postJson($url.'/transfer', ['department_id' => $b, 'note' => 'must not stay behind'])
        ->assertStatus(409)->assertJsonPath('code', 'operation_refused');
    asTenant($tenant, fn () => expect(DB::table('messages')->where('kind', 'note')->count())->toBe(0));
});

it('the panel row: the thread names the department and the queue; the special queue only for people who may see that flag', function (): void {
    [$tenant, $conversation, $ticket, $a] = transferScene();
    app(OrganizationSeeder::class)->seed();
    $plain = transferActor('All', [], 'Panel Plain');
    $permitted = transferActor('All', ['customers.rg_flag.view'], 'Panel Permitted');
    $queue = DB::table('departments')->where('id', $a)->value('default_queue_id');
    $special = DB::table('queues')->where('is_rg', true)->first(['id', 'name']);
    $row = fn (User $who): array => $this->actingAs($who, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk()->json('tickets.0');

    asTenant($tenant, fn () => DB::table('tickets')->where('id', $ticket->identifier())->update(['queue_id' => $queue]));
    expect($row($plain))->toMatchArray(['department_name' => 'Alpha', 'queue_id' => $queue, 'queue_name' => 'Alpha']);

    asTenant($tenant, fn () => DB::table('tickets')->where('id', $ticket->identifier())->update(['queue_id' => $special->id]));
    expect($row($plain))->toMatchArray(['department_name' => 'Alpha', 'queue_id' => null, 'queue_name' => null])
        ->and($row($permitted))->toMatchArray(['queue_id' => $special->id, 'queue_name' => $special->name]);
});

it('Doc 08 BR-03: a ticket in the special department, or escalated to it, names no department to people without that permission — at no door of the page', function (): void {
    [$tenant, $conversation, $ticket] = transferScene();
    app(OrganizationSeeder::class)->seed();
    $plain = transferActor('All', MOVES, 'Place Plain');
    $permitted = transferActor('All', [...MOVES, 'customers.rg_flag.view'], 'Place Permitted');
    $special = DB::table('queues')->where('is_rg', true)->first(['id', 'name', 'department_id']);
    asTenant($tenant, fn () => DB::table('tickets')->where('id', $ticket->identifier())->update([
        'queue_id' => $special->id, 'department_id' => $special->department_id,
        'escalation' => json_encode(['path' => 'department', 'target' => $special->department_id, 'reason' => 'x'], JSON_THROW_ON_ERROR),
    ]));
    $row = fn (User $who): array => $this->actingAs($who, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk()->json('tickets.0');

    expect($row($plain))->toMatchArray(['department_id' => null, 'department_name' => null, 'queue_id' => null, 'queue_name' => null])
        ->and($row($plain)['escalation']['target_name'])->toBeNull()
        ->and($row($permitted))->toMatchArray(['department_id' => $special->department_id, 'queue_id' => $special->id, 'queue_name' => $special->name])
        ->and($row($permitted)['department_name'])->not->toBeNull()
        ->and($row($permitted)['escalation']['target_name'])->toBe($row($permitted)['department_name']);
    $options = $this->actingAs($plain, 'staff')->getJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer-options')->assertOk();
    expect($options->json())->not->toHaveKey('department_id');
});

it('the row never joins a department with the queue of another one: after a move that keeps the assignee no queue is named', function (): void {
    [$tenant, $conversation, $ticket, $a, $b] = transferScene();
    $actor = transferActor('All', MOVES, 'Row After Move');
    asTenant($tenant, fn () => DB::table('tickets')->where('id', $ticket->identifier())->update([
        'queue_id' => DB::table('departments')->where('id', $a)->value('default_queue_id'), 'assignee_id' => $actor->identifier(),
    ]));

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer', ['department_id' => $b])
        ->assertOk()->assertJsonPath('assignee_kept', true);

    expect($this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk()->json('tickets.0'))
        ->toMatchArray(['department_id' => $b, 'department_name' => 'Beta', 'queue_id' => null, 'queue_name' => null]);
});

it('FR-23: an escalation can name a department; the banner then names it, and an unknown one is refused', function (): void {
    [$tenant, $conversation, $ticket, , $b] = transferScene();
    $actor = transferActor('All', ['tickets.escalate'], 'Escalate To Department');
    $url = 'https://localhost/inbox/t/'.$ticket->identifier();

    $targets = $this->actingAs($actor, 'staff')->getJson($url.'/escalation-targets')->assertOk();
    expect(array_column($targets->json('departments'), 'id'))->toContain($b)
        ->and(array_column($targets->json('people'), 'id'))->toContain($actor->identifier());

    $body = ['path' => 'department', 'reason' => 'Finance batch stuck since 08:00.'];
    $this->actingAs($actor, 'staff')->postJson($url.'/escalate', $body + ['target_id' => (string) Str::uuid7()])->assertStatus(422);
    $this->actingAs($actor, 'staff')->postJson($url.'/escalate', $body + ['target_id' => $b])->assertOk()->assertJsonPath('status', 'escalated');
    $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())
        ->assertJsonPath('tickets.0.escalation.path', 'department')->assertJsonPath('tickets.0.escalation.target_name', 'Beta');
    asTenant($tenant, fn () => expect($ticket->fresh()->department_id)->not->toBe($b, 'an escalation adds a reviewer; it does not move the ticket'));
});
