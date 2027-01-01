<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Macros\MacroWriter;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-19 / Doc 12 FR-14..FR-16, EC-09, BR-04 — the ready answers' doors
|--------------------------------------------------------------------------
| The list and the words are for THIS person and THIS ticket; an insertion
| sends nothing and counts once; the send door refuses an open placeholder
| before it changes anything; a macro's other steps go with the reply, once,
| each as this person may do it — and what was not done is said.
*/

/** @param  list<string>  $permissions */
function macroActor(string $level, array $permissions, string $roleName): User
{
    $role = App\Models\Role::query()->create([
        'name' => $roleName, 'color' => 'role-agent', 'permissions' => ['tickets.view', 'conversations.view', ...$permissions],
        'scopes' => ['tickets' => $level, 'conversations' => $level, 'customers' => $level, 'reports' => $level],
    ]);
    $user = User::factory()->create(['name' => 'Fixture Agent']);
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** @return array{0: Tenant, 1: Conversation, 2: Ticket, 3: MacroWriter} */
function macroDoorScene(string $status = 'open'): array
{
    [$tenant, $conversation, $ticket] = ticketFixture($status);
    activateTenant($tenant);
    registerFakeChannel();
    app(ListProjector::class)->recomputeTicket($ticket->identifier());

    return [$tenant, $conversation, $ticket, app(MacroWriter::class)];
}

const MACRO_AGENT = ['tickets.reply', 'tickets.note', 'tickets.status.change', 'tickets.priority.change', 'tickets.tags.manage'];

function macrosUrl(Conversation $conversation, string $rest = ''): string
{
    return 'https://localhost/inbox/thread/'.$conversation->identifier().'/macros'.$rest;
}

it('FR-16: personal first, the person\'s own team and the company; not another person\'s, another team\'s or a switched-off one', function (): void {
    [$tenant, $conversation, , $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro List');
    $other = macroActor('All', MACRO_AGENT, 'Macro Other');
    foreach (['Payments', 'Bonuses'] as $name) {
        $teams[$name] = (string) Str::uuid7();
        DB::table('teams')->insert(['id' => $teams[$name], 'tenant_id' => $tenant->getKey(), 'name' => $name]);
    }
    DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->getKey(), 'team_id' => $teams['Payments'], 'user_id' => $agent->identifier()]);
    $me = $agent->identifier();
    $writer->create(['name' => 'Company words', 'scope' => 'tenant', 'kind' => 'saved_reply', 'body' => 'x'], $me);
    $writer->create(['name' => 'Team words', 'scope' => 'team', 'team_id' => $teams['Payments'], 'body' => 'x'], $me);
    $writer->create(['name' => 'Foreign team words', 'scope' => 'team', 'team_id' => $teams['Bonuses'], 'body' => 'x'], $me);
    $mine = $writer->create(['name' => 'የክፍያ ማረጋገጫ ጠይቅ', 'scope' => 'personal', 'owner_id' => $me, 'body' => 'x'], $me);
    $writer->create(['name' => 'Private of another', 'scope' => 'personal', 'owner_id' => $other->identifier(), 'body' => 'x'], $other->identifier());
    $writer->update($writer->create(['name' => 'Switched off', 'scope' => 'tenant', 'body' => 'x'], $me), ['active' => false], $me);

    $all = $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation))->assertOk()->assertJsonPath('total', 3)->assertJsonPath('manage_href', null);
    expect($all->json('macros.0.id'))->toBe($mine)
        ->and(collect($all->json('macros'))->pluck('name')->sort()->values()->all())->toBe(['Company words', 'Team words', 'የክፍያ ማረጋገጫ ጠይቅ'])
        ->and(collect($all->json('macros'))->firstWhere('name', 'Team words')['team'])->toBe('Payments');

    // Letters anywhere in the name, in both scripts; "2 of 3".
    $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation, '?q='.urlencode('wrds')))->assertJsonPath('matched', 2)->assertJsonPath('total', 3);
    $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation, '?q='.urlencode('ክማጠ')))->assertJsonPath('matched', 1);
});

it('the words are filled from THIS ticket; a missing value is named; a customer\'s name goes in as it is written', function (): void {
    [$tenant, $conversation, $ticket, $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro Preview');
    DB::table('customers')->where('id', $conversation->customer_id)->update(['display_name' => 'Abebe $1 \\0']);
    $id = $writer->create(['name' => 'Delay', 'scope' => 'tenant', 'body' => 'Hi {{customer.name}}, {{ticket.number}} within {{custom.payout_eta}}. {{agent.first_name}}'], $agent->identifier());

    $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation, "/{$id}?ticket_id=".$ticket->identifier()))->assertOk()
        ->assertJsonPath('text', 'Hi Abebe $1 \\0, #'.$ticket->number.' within {{custom.payout_eta}}. Fixture')
        ->assertJsonPath('unresolved', ['custom.payout_eta'])
        ->assertJsonPath('variables', ['customer.name' => 'Abebe $1 \\0', 'ticket.number' => '#'.$ticket->number, 'custom.payout_eta' => null, 'agent.first_name' => 'Fixture']);
});

it('C-10 and permission: no reply permission, a chat outside the scope, another company\'s macro, a private one, a ticket of another chat', function (): void {
    [, $foreignChat, , $writer] = macroDoorScene();
    $foreignOwner = macroActor('All', MACRO_AGENT, 'Macro Foreign');
    $foreign = $writer->create(['name' => 'Foreign', 'scope' => 'tenant', 'body' => 'x'], $foreignOwner->identifier());
    [$tenant, $conversation, , $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro Scope All');
    $outside = macroActor('Own', MACRO_AGENT, 'Macro Scope Own');
    $reader = macroActor('All', ['tickets.note'], 'Macro Reader');
    $private = $writer->create(['name' => 'Private', 'scope' => 'personal', 'owner_id' => $outside->identifier(), 'body' => 'x'], $outside->identifier());
    $shared = $writer->create(['name' => 'Number', 'scope' => 'tenant', 'body' => '{{ticket.number}}'], $agent->identifier());
    [, $elsewhere] = conversationFixture();
    [$hidden] = inboxTicketRow($tenant->getKey(), $elsewhere, 'open');
    $body = ['insertion_id' => (string) Str::uuid7()];

    $this->actingAs($reader, 'staff')->getJson(macrosUrl($conversation))->assertForbidden();
    $this->actingAs($reader, 'staff')->postJson(macrosUrl($conversation, "/{$shared}/insert"), $body)->assertForbidden();
    foreach ([[$outside, $conversation, $shared], [$agent, $foreignChat, $shared], [$agent, $conversation, $foreign], [$agent, $conversation, $private], [$agent, $conversation, (string) Str::uuid7()]] as [$who, $chat, $macro]) {
        $this->actingAs($who, 'staff')->getJson(macrosUrl($chat, "/{$macro}"))->assertNotFound();
        $this->actingAs($who, 'staff')->postJson(macrosUrl($chat, "/{$macro}/insert"), $body)->assertNotFound();
    }
    $this->actingAs($outside, 'staff')->getJson(macrosUrl($conversation))->assertNotFound();
    // A ticket that is not of this chat fills nothing in.
    $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation, "/{$shared}?ticket_id=".$hidden->identifier()))->assertOk()->assertJsonPath('unresolved', ['ticket.number']);
    asTenant($tenant, fn () => expect((int) DB::table('macros')->sum('usage_count'))->toBe(0));
});

it('INSERT NEVER SENDS, and one insertion is one use however often the button is pressed', function (): void {
    [$tenant, $conversation, $ticket, $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro Insert');
    $id = $writer->create(['name' => 'Hello', 'scope' => 'tenant', 'body' => 'Hello {{ticket.number}}'], $agent->identifier());
    $before = asTenant($tenant, fn (): int => DB::table('messages')->count());
    $press = fn (string $insertion) => $this->actingAs($agent, 'staff')
        ->postJson(macrosUrl($conversation, "/{$id}/insert"), ['insertion_id' => $insertion, 'ticket_id' => $ticket->identifier()])->assertOk();

    $first = (string) Str::uuid7();
    $press($first)->assertJsonPath('text', 'Hello #'.$ticket->number);
    $press($first);
    asTenant($tenant, function () use ($id, $before, $ticket): void {
        expect((int) DB::table('macros')->where('id', $id)->value('usage_count'))->toBe(1)
            ->and(DB::table('outbox')->where('name', 'macro.used')->where('payload->ticket_id', $ticket->identifier())->count())->toBe(1)
            ->and(DB::table('messages')->count())->toBe($before);
    });
    $press((string) Str::uuid7());
    asTenant($tenant, fn () => expect((int) DB::table('macros')->where('id', $id)->value('usage_count'))->toBe(2));
    $this->actingAs($agent, 'staff')->postJson(macrosUrl($conversation, "/{$id}/insert"), ['insertion_id' => 'x'])->assertStatus(422);
});

it('BR-04 at the send door: an open placeholder is refused by its own code, BEFORE a resolved ticket is opened again; a note may hold one', function (): void {
    [$tenant, $conversation, $ticket] = macroDoorScene('resolved');
    $agent = macroActor('All', MACRO_AGENT, 'Macro Blank');
    $url = 'https://localhost/inbox/thread/'.$conversation->identifier();

    $this->actingAs($agent, 'staff')->postJson($url.'/reply', ['body' => 'Within {{custom.payout_eta}}.', 'confirm_reopen' => true])
        ->assertStatus(422)->assertJsonPath('code', 'blank_variable')->assertJsonPath('unresolved', ['custom.payout_eta']);
    $this->actingAs($agent, 'staff')->postJson($url.'/note', ['body' => 'Ask for {{custom.payout_eta}}'])->assertCreated();
    asTenant($tenant, function () use ($ticket): void {
        expect($ticket->fresh()->status)->toBe('resolved', 'the ticket was opened again for a reply that never went')
            ->and(DB::table('messages')->where('direction', 'out')->count())->toBe(0);
    });
});

it('FR-14: the other steps go with the reply, after it, once — a repeated send runs nothing and says "check"', function (): void {
    [$tenant, $conversation, $ticket, $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro Steps');
    $id = $writer->create(['name' => 'Steps', 'scope' => 'tenant', 'body' => 'x', 'bundled_actions' => [
        ['type' => 'set_priority', 'value' => 'high'], ['type' => 'add_tags', 'value' => ['withdrawal']], ['type' => 'set_status', 'value' => 'pending_customer'],
    ]], $agent->identifier());
    $url = 'https://localhost/inbox/thread/'.$conversation->identifier().'/reply';
    $send = ['body' => 'We are on it.', 'idempotency_key' => (string) Str::uuid7(), 'ticket_id' => $ticket->identifier(), 'macros' => [$id]];

    // Before the reply nothing of it happens: an insertion is words.
    $this->actingAs($agent, 'staff')->postJson(macrosUrl($conversation, "/{$id}/insert"), ['insertion_id' => (string) Str::uuid7(), 'ticket_id' => $ticket->identifier()])->assertOk();
    asTenant($tenant, fn () => expect($ticket->fresh()->priority)->toBe('normal'));

    $sent = $this->actingAs($agent, 'staff')->postJson($url, $send)->assertCreated();
    expect($sent->json('macro_actions.*.outcome'))->toBe(['applied', 'applied', 'applied'])
        ->and($sent->json('macro_actions.0.label'))->toBe('Priority: High');
    asTenant($tenant, function () use ($ticket): void {
        $now = $ticket->fresh();
        expect($now->priority)->toBe('high')->and($now->status)->toBe('pending_customer')
            ->and(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('priority'))->toBe('high');
        DB::table('tickets')->where('id', $ticket->identifier())->update(['priority' => 'low']); // a colleague, since
    });

    $again = $this->actingAs($agent, 'staff')->postJson($url, $send)->assertCreated()->assertJsonPath('replayed', true);
    expect($again->json('macro_actions.*.outcome'))->toBe(['check', 'check', 'check']);
    asTenant($tenant, fn () => expect($ticket->fresh()->priority)->toBe('low', 'a repeated send ran the steps again'));
});

it('a repeated "Send and resolve" asks to check only what belongs to it: the macro\'s own status was never to be set', function (): void {
    [, $conversation, $ticket, $writer] = macroDoorScene();
    $agent = macroActor('All', MACRO_AGENT, 'Macro Repeat');
    $id = $writer->create(['name' => 'Steps', 'scope' => 'tenant', 'body' => 'x', 'bundled_actions' => [
        ['type' => 'set_status', 'value' => 'pending_customer'], ['type' => 'set_priority', 'value' => 'high'],
    ]], $agent->identifier());
    $url = 'https://localhost/inbox/thread/'.$conversation->identifier().'/reply';
    $send = ['body' => 'Done.', 'idempotency_key' => (string) Str::uuid7(), 'ticket_id' => $ticket->identifier(), 'macros' => [$id], 'then' => 'resolve'];

    $this->actingAs($agent, 'staff')->postJson($url, $send)->assertCreated();
    $this->actingAs($agent, 'staff')->postJson($url, $send)->assertCreated()
        ->assertJsonPath('replayed', true)->assertJsonPath('macro_actions', [['label' => 'Priority: High', 'outcome' => 'check']]);
});

it('EC-09: a step the person may not do is left out and said; "Send and resolve" outranks the macro\'s own status; a macro that is not theirs adds nothing', function (): void {
    [$tenant, $conversation, $ticket, $writer] = macroDoorScene();
    $agent = macroActor('All', ['tickets.reply', 'tickets.status.change', 'tickets.tags.manage'], 'Macro Limited');
    $other = macroActor('All', MACRO_AGENT, 'Macro Owner');
    $id = $writer->create(['name' => 'Steps', 'scope' => 'tenant', 'body' => 'x', 'bundled_actions' => [
        ['type' => 'set_status', 'value' => 'pending_customer'], ['type' => 'set_priority', 'value' => 'high'], ['type' => 'add_tags', 'value' => ['ok']],
    ]], $agent->identifier());
    $private = $writer->create(['name' => 'Not mine', 'scope' => 'personal', 'owner_id' => $other->identifier(), 'body' => 'x', 'bundled_actions' => [
        ['type' => 'add_tags', 'value' => ['smuggled']],
    ]], $other->identifier());

    $this->actingAs($agent, 'staff')->getJson(macrosUrl($conversation, "/{$id}"))->assertOk()
        ->assertJsonPath('actions.*.allowed', [true, false, true]);
    $sent = $this->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/reply', [
        'body' => 'Done.', 'ticket_id' => $ticket->identifier(), 'macros' => [$id, $private], 'then' => 'resolve',
    ])->assertCreated()->assertJsonPath('transition.ok', true);
    expect($sent->json('macro_actions'))->toBe([
        ['label' => 'Priority: High', 'outcome' => 'not_permitted'], ['label' => 'Tag: ok', 'outcome' => 'applied'],
    ]);
    asTenant($tenant, function () use ($ticket): void {
        $row = DB::table('tickets')->where('id', $ticket->identifier())->first();
        expect($row->status)->toBe('resolved')->and($row->priority)->toBe('normal')->and($row->tags)->toBe('{ok}');
    });
});
