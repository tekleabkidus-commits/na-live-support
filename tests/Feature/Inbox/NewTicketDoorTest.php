<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-03 "+ New ticket" / Doc 06 FR-12 — the agent's own creation door
|--------------------------------------------------------------------------
| From a conversation, never without one; one open ticket per conversation
| (FR-10) with the way to the open one; one press is one ticket; a place
| outside the person's scope is refused (SEC-01); a conversation outside it,
| or another company's, is not there (C-10).
*/

/** @param  list<string>  $permissions */
function newTicketActor(string $level, array $permissions, string $roleName): User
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

const NEW_TICKET_ALL = ['tickets.create', 'tickets.note', 'tickets.priority.change', 'tickets.tags.manage'];

/** @return array{0: App\Models\Tenant, 1: Conversation} a conversation whose only ticket is closed */
function closedScene(array $ticket = []): array
{
    [$tenant, $conversation, $old] = ticketFixture('closed', $ticket);
    activateTenant($tenant);
    app(ListProjector::class)->recomputeTicket($old->identifier());

    return [$tenant, $conversation];
}

it('FR-12: subject, department, queue, priority, tags and the first note land on ONE ticket, with its event and its audit entry; the ticket is in the list', function (): void {
    [$tenant, $conversation] = closedScene();
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket All');
    $department = departmentFixture('Payments');
    $queue = (string) Str::uuid7();
    DB::table('queues')->insert(['id' => $queue, 'tenant_id' => $tenant->getKey(), 'department_id' => $department, 'name' => 'Withdrawals']);

    $made = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', [
        'conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7(),
        'subject' => 'Withdrawal not received', 'priority' => 'high', 'department_id' => $department, 'queue_id' => $queue,
        'tags' => ['withdrawal', ' vip '], 'note' => 'Called us as well. Receipt checks out.',
    ])->assertCreated()->assertJsonPath('visible', true)->assertJsonPath('replayed', false);

    asTenant($tenant, function () use ($made, $conversation, $actor, $department, $queue): void {
        $id = $made->json('ticket_id');
        $row = DB::table('tickets')->where('id', $id)->first();
        expect($row->status)->toBe('new')
            ->and($row->source)->toBe('agent')
            ->and($row->subject)->toBe('Withdrawal not received')
            ->and($row->subject_source)->toBe('staff')
            ->and($row->priority)->toBe('high')
            ->and($row->department_id)->toBe($department)
            ->and($row->queue_id)->toBe($queue)
            ->and($row->tags)->toBe('{withdrawal,vip}')
            ->and(DB::table('conversations')->where('id', $conversation->identifier())->value('open_ticket_id'))->toBe($id)
            ->and(DB::table('ticket_list_items')->where('ticket_id', $id)->exists())->toBeTrue();
        $note = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'note')->first();
        expect((bool) $note->is_internal)->toBeTrue()->and($note->author_id)->toBe($actor->identifier());
        expect(DB::table('outbox')->where('name', 'ticket.created')->where('payload->ticket_id', $id)->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action_key', 'ticket.created')->where('entity_id', $id)->count())->toBe(1);
    });
});

it('a double press (the same key) answers with the FIRST ticket: one ticket, one note, one event', function (): void {
    [$tenant, $conversation] = closedScene();
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Twice');
    $body = ['conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7(), 'note' => 'first note'];

    $first = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', $body)->assertCreated();
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', $body)
        ->assertOk()->assertJsonPath('ticket_id', $first->json('ticket_id'))->assertJsonPath('replayed', true);

    asTenant($tenant, function () use ($conversation): void {
        expect(DB::table('tickets')->where('conversation_id', $conversation->identifier())->count())->toBe(2)
            ->and(DB::table('messages')->where('kind', 'note')->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'ticket.created')->count())->toBe(1);
    });
});

it('FR-10: with an open ticket nothing is made, and the answer names the open one — only to a person who may open it', function (): void {
    [$tenant, $conversation, $open] = ticketFixture('open', ['subject' => 'Already here']);
    activateTenant($tenant);
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Blocked');
    // Sees an older ticket of this conversation, not the open one.
    $own = newTicketActor('Own', NEW_TICKET_ALL, 'New Ticket Own');
    inboxTicketRow($tenant->getKey(), $conversation, 'closed', ['assignee_id' => $own->identifier()]);
    $body = ['conversation_id' => $conversation->identifier(), 'note' => 'must not stay behind'];

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', $body + ['key' => (string) Str::uuid7()])
        ->assertStatus(409)->assertJsonPath('code', 'open_ticket_exists')
        ->assertJsonPath('open_ticket.id', $open->identifier())->assertJsonPath('open_ticket.subject', 'Already here');
    $this->actingAs($own, 'staff')->postJson('https://localhost/inbox/new-ticket', $body + ['key' => (string) Str::uuid7()])
        ->assertStatus(409)->assertJsonPath('open_ticket', ['id' => null, 'number' => null, 'subject' => null]);

    asTenant($tenant, function () use ($conversation): void {
        expect(DB::table('tickets')->where('conversation_id', $conversation->identifier())->count())->toBe(2)
            ->and(DB::table('messages')->where('kind', 'note')->count())->toBe(0);
    });
});

it('tickets.create is asked; each optional field keeps its own permission; a refusal makes nothing', function (): void {
    [$tenant, $conversation] = closedScene();
    $reader = newTicketActor('All', [], 'New Ticket Reader');
    $plain = newTicketActor('All', ['tickets.create'], 'New Ticket Plain');
    $body = fn (array $more): array => ['conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7()] + $more;

    $this->actingAs($reader, 'staff')->postJson('https://localhost/inbox/new-ticket', $body([]))->assertForbidden();
    $this->actingAs($reader, 'staff')->getJson('https://localhost/inbox/new-ticket/options')->assertForbidden();
    foreach ([['priority' => 'urgent'], ['tags' => ['x']], ['note' => 'n']] as $field) {
        $this->actingAs($plain, 'staff')->postJson('https://localhost/inbox/new-ticket', $body($field))
            ->assertStatus(422)->assertJsonPath('refusal_code', 'field_not_permitted');
    }
    asTenant($tenant, fn () => expect(DB::table('tickets')->count())->toBe(1));
    $this->actingAs($plain, 'staff')->postJson('https://localhost/inbox/new-ticket', $body(['priority' => 'normal']))->assertCreated();
});

it('C-10: a conversation outside the scope and one of another company are not there — at both doors', function (): void {
    [$other, $foreign] = closedScene();
    [$tenant, $conversation] = closedScene();
    $own = newTicketActor('Own', NEW_TICKET_ALL, 'New Ticket Outside');
    $all = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Company');

    foreach ([[$own, $conversation], [$all, $foreign]] as [$actor, $target]) {
        $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', ['conversation_id' => $target->identifier(), 'key' => (string) Str::uuid7()])
            ->assertNotFound()->assertJsonPath('code', 'resource_not_found');
        $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/new-ticket/conversations?conversation_id='.$target->identifier())->assertNotFound();
        $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/new-ticket/conversations?customer_id='.$target->customer_id)->assertNotFound();
    }
    asTenant($tenant, fn () => expect(DB::table('tickets')->count())->toBe(1));
});

it('SEC-01: only places inside the scope are listed and taken; a queue of another department is unknown; Own chooses no place', function (): void {
    [$tenant, $conversation, $old] = ticketFixture('closed');
    activateTenant($tenant);
    $mine = departmentFixture('Mine');
    $other = departmentFixture('Other');
    DB::table('tickets')->where('id', $old->identifier())->update(['department_id' => $mine]);
    $dept = newTicketActor('Dept', NEW_TICKET_ALL, 'New Ticket Dept');
    DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getKey(), 'user_id' => $dept->identifier(), 'department_id' => $mine, 'kind' => 'direct']);
    $own = newTicketActor('Own', NEW_TICKET_ALL, 'New Ticket Own Place');
    $otherQueue = DB::table('queues')->where('department_id', $other)->value('id');
    $body = fn (array $more): array => ['conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7()] + $more;

    $listed = $this->actingAs($dept, 'staff')->getJson('https://localhost/inbox/new-ticket/options')->assertOk()->json('departments');
    expect(array_column($listed, 'id'))->toBe([$mine]);
    $this->actingAs($own, 'staff')->getJson('https://localhost/inbox/new-ticket/options')->assertOk()->assertJsonPath('departments', []);

    $this->actingAs($dept, 'staff')->postJson('https://localhost/inbox/new-ticket', $body(['department_id' => $other]))
        ->assertStatus(422)->assertJsonPath('refusal_code', 'target_out_of_scope');
    $this->actingAs($dept, 'staff')->postJson('https://localhost/inbox/new-ticket', $body(['department_id' => $mine, 'queue_id' => $otherQueue]))
        ->assertStatus(422)->assertJsonPath('refusal_code', 'queue_not_found');
    asTenant($tenant, fn () => expect(DB::table('tickets')->count())->toBe(1));
});

it('a customer who has never written has no conversation: the list is empty (Doc 05 BR-02), and an open ticket is told before the form', function (): void {
    [$tenant, $conversation, $open] = ticketFixture('open', ['subject' => 'Still open']);
    activateTenant($tenant);
    $actor = newTicketActor('All', [...NEW_TICKET_ALL, 'customers.view'], 'New Ticket Finder');
    $silent = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $silent, 'tenant_id' => $tenant->getKey(), 'display_name' => 'Fixture Silent', 'is_shell' => true, 'created_source' => 'staff']);

    $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/new-ticket/conversations?customer_id='.$silent)
        ->assertOk()->assertJsonPath('conversations', []);
    $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/new-ticket/conversations?customer_id='.$conversation->customer_id)
        ->assertOk()->assertJsonPath('conversations.0.id', $conversation->identifier())
        ->assertJsonPath('conversations.0.open_ticket.id', $open->identifier())
        ->assertJsonPath('conversations.0.open_ticket.subject', 'Still open');
});

it('Doc 11 FR-07/FR-08: routing runs as for any new ticket and keeps the queue the person chose; without one it takes the department\'s own', function (): void {
    [$tenant, $conversation] = closedScene();
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $chosen = (string) Str::uuid7();
    DB::table('queues')->insert(['id' => $chosen, 'tenant_id' => $tenant->getKey(), 'department_id' => $payments, 'name' => 'Withdrawals']);
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Routed');

    $id = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', [
        'conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7(), 'department_id' => $payments, 'queue_id' => $chosen,
    ])->assertCreated()->json('ticket_id');

    asTenant($tenant, function () use ($id, $chosen): void {
        (new TicketCreatedRouter(relayOutboxRow('ticket.created')))->handle(app(RoutingPipeline::class));
        expect(DB::table('tickets')->where('id', $id)->value('queue_id'))->toBe($chosen, 'routing put the ticket somewhere else than the person said')
            ->and(DB::table('routing_decisions')->where('ticket_id', $id)->count())->toBe(1);
    });
});

it('N-11: for a customer of the special team the ticket is made, the chosen queue is not taken, and the answer says nothing about it', function (): void {
    [$tenant, $conversation] = closedScene();
    app(OrganizationSeeder::class)->seed();
    DB::table('customers')->where('id', $conversation->customer_id)->update(['rg_flag' => true]);
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $queue = (string) DB::table('departments')->where('id', $payments)->value('default_queue_id');
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Held');

    $made = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', [
        'conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7(), 'department_id' => $payments, 'queue_id' => $queue,
    ])->assertCreated();
    expect(array_keys($made->json()))->toBe(['ticket_id', 'number', 'conversation_id', 'replayed', 'visible']);

    asTenant($tenant, function () use ($made): void {
        expect(DB::table('tickets')->where('id', $made->json('ticket_id'))->value('queue_id'))->toBeNull();
        (new TicketCreatedRouter(relayOutboxRow('ticket.created')))->handle(app(RoutingPipeline::class));
        expect(DB::table('tickets')->where('id', $made->json('ticket_id'))->value('queue_id'))
            ->toBe((string) DB::table('queues')->where('is_rg', true)->value('id'));
    });
});

it('FS-03: when the number counter stays busy the door says "later" (429), and nothing is left behind', function (): void {
    [$tenant, $conversation] = closedScene();
    $actor = newTicketActor('All', NEW_TICKET_ALL, 'New Ticket Busy');
    App\Models\Ticket::creating(static fn () => throw new App\Domain\Tickets\Creation\SequenceContention(2000));

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/new-ticket', ['conversation_id' => $conversation->identifier(), 'key' => (string) Str::uuid7(), 'note' => 'x'])
        ->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After', '1');
    asTenant($tenant, fn () => expect(DB::table('tickets')->count())->toBe(1)
        ->and(DB::table('conversations')->where('id', $conversation->identifier())->value('open_ticket_id'))->toBeNull());
});
