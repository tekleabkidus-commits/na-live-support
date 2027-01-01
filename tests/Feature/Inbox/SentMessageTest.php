<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\LimitsRevisions;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageRevision;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| Doc 04 FR-22, FR-23, BR-03, §8; B12-S02 — an agent changes or takes back a sent reply (ADR 0084)
|--------------------------------------------------------------------------
*/

/** The fake channel with a time limit, and with an answer that a test can choose. */
final class RevisableChannel extends FakeChannelAdapter implements LimitsRevisions
{
    public ?DeliveryFailureReason $refuse = null;

    public int $seconds = 48 * 3600;

    public function revisableForSeconds(): int
    {
        return $this->seconds;
    }

    public function editMessage(string $externalChatId, string $externalMessageId, DeliverablePayload $payload, array $channelMeta = []): SendResult
    {
        $result = parent::editMessage($externalChatId, $externalMessageId, $payload, $channelMeta);

        return $this->refuse === null ? $result : SendResult::failed(new AdapterError($this->refuse));
    }

    public function deleteMessage(string $externalChatId, string $externalMessageId, array $channelMeta = []): SendResult
    {
        $result = parent::deleteMessage($externalChatId, $externalMessageId, $channelMeta);

        return $this->refuse === null ? $result : SendResult::failed(new AdapterError($this->refuse));
    }
}

/** @return array{0: Tenant, 1: Conversation, 2: User, 3: RevisableChannel, 4: Message} */
function sentReplyScene(bool $revisable = true): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenant->identifier(), 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
    activateTenant($tenant);
    $adapter = new RevisableChannel(new Capabilities(4096, ['photo'], false, $revisable, $revisable, false, ReplyWindow::none()));
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');
    $agent = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create(['name' => 'Fixture Writer'])));
    bindTenant($tenant);

    return [$tenant, $conversation, $agent, $adapter, sentReply($conversation, $agent)];
}

/** @param array<string, mixed> $attributes */
function sentReply(Conversation $conversation, User $author, array $attributes = []): Message
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert($attributes + [
        'id' => $id, 'tenant_id' => $conversation->getAttribute('tenant_id'), 'conversation_id' => $conversation->identifier(),
        'direction' => 'out', 'author_type' => 'agent', 'author_id' => $author->identifier(), 'kind' => 'text',
        'body' => 'You get 2,500 birr', 'is_internal' => false, 'delivery_state' => 'sent', 'external_message_id' => 'ext-'.Str::random(6),
    ]);

    return Message::query()->findOrFail($id);
}

function changeReply(User $who, Message $message, ?string $body): TestResponse
{
    $address = 'https://localhost/inbox/thread/'.$message->conversation_id.'/messages/'.$message->identifier();
    $request = test()->actingAs($who, 'staff');
    $answer = $body === null ? $request->deleteJson($address) : $request->patchJson($address, ['body' => $body]);
    bindTenant((string) $message->getAttribute('tenant_id'));

    return $answer;
}

/** @return array<string, mixed> the message as the thread shows it to this person */
function shownTo(User $who, Message $message): array
{
    $rows = test()->actingAs($who, 'staff')->getJson('https://localhost/inbox/thread/'.$message->conversation_id)->assertOk()->json('messages');
    bindTenant((string) $message->getAttribute('tenant_id'));

    return collect($rows)->firstWhere('id', $message->identifier());
}

it('the writer changes a sent reply: the customer has the new words, and the old ones are kept and counted', function (): void {
    [, , $agent, $adapter, $reply] = sentReplyScene();
    expect(shownTo($agent, $reply)['revision']['edit'])->toBeNull();

    changeReply($agent, $reply, 'You get 3,500 birr')->assertOk();
    changeReply($agent, $reply, 'You get 3,500 birr')->assertOk(); // the same once more: nothing new

    expect($reply->refresh()->body)->toBe('You get 3,500 birr')
        ->and($adapter->edits)->toHaveCount(1)
        ->and($adapter->edits[0]['payload']->body)->toBe('You get 3,500 birr')
        ->and(MessageRevision::query()->where('message_id', $reply->identifier())->sole()->prior_body)->toBe('You get 2,500 birr')
        ->and(DB::table('audit_log')->where('action_key', 'conversation.message_edited')->where('actor_id', $agent->identifier())->count())->toBe(1)
        ->and(DB::table('outbox')->where('name', 'message.edited')->count())->toBe(1)
        ->and(shownTo($agent, $reply)['versions'])->toBe(2);
});

it('when the channel says no, or nothing, the message stays as the customer has it and the agent is told which', function (DeliveryFailureReason $answer, int $status, string $code, ?string $body): void {
    [, , $agent, $adapter, $reply] = sentReplyScene();
    $adapter->refuse = $answer;

    changeReply($agent, $reply, $body)->assertStatus($status)->assertJsonPath('code', 'revision_refused')->assertJsonPath('refusal_code', $code);

    expect($reply->refresh()->body)->toBe('You get 2,500 birr')
        ->and($reply->edited_at)->toBeNull()->and($reply->deleted_at)->toBeNull()
        ->and(MessageRevision::query()->count())->toBe(0)
        ->and(DB::table('outbox')->whereIn('name', ['message.edited', 'message.deleted'])->count())->toBe(0);
})->with([
    'edit refused' => [DeliveryFailureReason::InvalidContent, 422, 'channel_refused', 'new'],
    'delete refused' => [DeliveryFailureReason::InvalidContent, 422, 'channel_refused', null],
    'edit, no answer' => [DeliveryFailureReason::NetworkError, 503, 'no_answer', 'new'],
    'delete, no answer' => [DeliveryFailureReason::ChannelUnavailable, 503, 'no_answer', null],
]);

it('FR-22: taking a reply back leaves a mark with the name and no words; the words are kept for the audit', function (): void {
    [, , $agent, $adapter, $reply] = sentReplyScene();

    changeReply($agent, $reply, null)->assertOk();
    changeReply($agent, $reply, null)->assertOk();
    $shown = shownTo($agent, $reply);

    expect($adapter->deletes)->toHaveCount(1)
        ->and($shown['body'])->toBeNull()->and($shown['deleted_by'])->toBe('staff')->and($shown['deleted_by_name'])->toBe('Fixture Writer')
        ->and($shown)->not->toHaveKey('revision')
        ->and(MessageRevision::query()->sole()->prior_body)->toBe('You get 2,500 birr');
    changeReply($agent, $reply, 'too late')->assertStatus(422)->assertJsonPath('refusal_code', 'not_sent');
});

it('who may do what: only the writer changes the words; taking back needs telegram.message.delete', function (): void {
    [$tenant, , , $adapter, $reply] = sentReplyScene();
    $colleague = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create()));
    $writer = asTenant($tenant, fn (): User => grantPermissions(User::factory()->create(), ['tickets.view', 'conversations.view', 'tickets.reply'], 'Fixture Agent Only'));
    bindTenant($tenant);
    $own = sentReply(Conversation::query()->sole(), $writer);

    changeReply($colleague, $reply, 'not my words')->assertStatus(422)->assertJsonPath('refusal_code', 'not_yours');
    changeReply($writer, $own, null)->assertForbidden();
    changeReply($writer, $own, 'my own words')->assertOk();
    expect(shownTo($writer, $own)['revision'])->toMatchArray(['edit' => null, 'delete' => 'not_allowed'])
        ->and(shownTo($writer, $own)['versions'])->toBeNull() // no conversations.history.full: the word, and nothing to open
        ->and($adapter->edits)->toHaveCount(1)->and($adapter->deletes)->toBe([]);
    changeReply($colleague, $reply, null)->assertOk();
});

it('the menu and the door agree about every message that cannot be changed', function (array $attributes, string $why): void {
    [, $conversation, $agent, $adapter] = sentReplyScene();
    $message = sentReply($conversation, $agent, $attributes);

    changeReply($agent, $message, 'x')->assertStatus(422)->assertJsonPath('refusal_code', $why);
    $offered = shownTo($agent, $message)['revision']['edit'] ?? $why;
    expect($offered)->toBe($why)->and($adapter->edits)->toBe([]);
})->with([
    'the AI wrote it (FR-23)' => [['author_type' => 'ai', 'author_id' => null], 'ai'],
    'it still waits' => [['delivery_state' => 'queued'], 'not_sent'],
    'it failed' => [['delivery_state' => 'failed_final'], 'not_sent'],
    'a rule sent it' => [['author_type' => 'system', 'author_id' => null], 'not_yours'],
]);

it('a channel without the ability, a time that is over, a text that is too long, a blocked chat', function (): void {
    [, $conversation, $agent, $adapter, $reply] = sentReplyScene();

    changeReply($agent, $reply, str_repeat('a', 4097))->assertStatus(422)->assertJsonPath('refusal_code', 'too_long');
    changeReply($agent, $reply, 'Dear {{first_name}}')->assertStatus(422)->assertJsonPath('refusal_code', 'blank_variable');
    $adapter->seconds = 0;
    changeReply($agent, $reply, 'x')->assertStatus(422)->assertJsonPath('refusal_code', 'too_late');
    changeReply($agent, $reply, null)->assertStatus(422)->assertJsonPath('refusal_code', 'too_late');
    $adapter->seconds = 100;
    expect(shownTo($agent, $reply)['revision']['seconds_left'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
    $conversation->forceFill(['state' => 'blocked'])->save();
    changeReply($agent, $reply, 'x')->assertStatus(422)->assertJsonPath('refusal_code', 'blocked');
    expect($adapter->edits)->toBe([]);
});

it('Doc 16: what stops new replies stops new words in an old one too; taking it back stays possible', function (string $switch, string $why): void {
    [$tenant, $conversation, $agent, $adapter, $reply] = sentReplyScene();
    if ($switch === 'held') {
        app(App\Domain\Modules\StopControls::class)->hold(true, $agent->identifier(), 'a wrong amount went out');
    } else {
        $channels = new AdapterRegistry;
        $channels->register('telegram', $adapter, 'webchat-in', 'webchat-out');
        app()->instance(AdapterRegistry::class, $channels);
        $conversation->forceFill(['channel' => 'telegram'])->save();
        app(App\Domain\Modules\ModuleSwitches::class)->flip('telegram.enabled', false, $agent->identifier(), null, app(App\Domain\Modules\ModuleCatalog::class)->dependents('telegram.enabled'), 'CLOSE ALL');
    }
    bindTenant($tenant);

    changeReply($agent, $reply, 'You get 9,999 birr')->assertStatus(422)->assertJsonPath('refusal_code', $why);
    expect($adapter->edits)->toBe([])->and($reply->refresh()->body)->toBe('You get 2,500 birr')
        ->and(shownTo($agent, $reply)['revision'])->toMatchArray(['edit' => $why, 'delete' => null])
        ->and(__('inbox.thread.revision_'.$why))->not->toContain('revision_');
    changeReply($agent, $reply, null)->assertOk();
    expect($adapter->deletes)->toHaveCount(1);
})->with(['everything is held' => ['held', 'held'], 'the channel is switched off' => ['off', 'channel_off']]);

it('T-02: the web chat can do neither, and says so', function (): void {
    [, , $agent, , $reply] = sentReplyScene(revisable: false);

    expect(shownTo($agent, $reply)['revision'])->toMatchArray(['edit' => 'channel_cannot', 'delete' => 'channel_cannot']);
    changeReply($agent, $reply, 'x')->assertStatus(422)->assertJsonPath('refusal_code', 'channel_cannot');
});

it('C-10: a customer\'s message, a note, a message of another chat and another company are the one 404', function (): void {
    [$tenant, $conversation, $agent, , $reply] = sentReplyScene();
    $incoming = sentReply($conversation, $agent, ['direction' => 'in', 'author_type' => 'customer', 'delivery_state' => null]);
    $note = sentReply($conversation, $agent, ['kind' => 'note', 'is_internal' => true, 'direction' => 'in', 'delivery_state' => null]);
    changeReply($agent, $incoming, 'x')->assertNotFound();
    changeReply($agent, $note, 'x')->assertNotFound();
    $this->actingAs($agent, 'staff')->patchJson('https://localhost/inbox/thread/'.$conversation->identifier().'/messages/not-an-id', ['body' => 'x'])->assertNotFound();
    bindTenant($tenant);
    $elsewhere = sentReply(anotherConversation($tenant->identifier()), $agent);
    $this->actingAs($agent, 'staff')->patchJson('https://localhost/inbox/thread/'.$conversation->identifier().'/messages/'.$elsewhere->identifier(), ['body' => 'x'])->assertNotFound();

    [$other] = ticketFixture('open');
    activateTenant($other);
    $stranger = asTenant($other, fn (): User => grantAllPermissions(User::factory()->create()));
    $this->actingAs($stranger, 'staff')->patchJson('https://localhost/inbox/thread/'.$conversation->identifier().'/messages/'.$reply->identifier(), ['body' => 'x'])->assertNotFound();
    bindTenant($tenant);
    expect($reply->refresh()->body)->toBe('You get 2,500 birr');
});

it('the list of conversations follows: a changed reply shows its new words in every row of the chat, one that was taken back shows none', function (): void {
    [$tenant, $conversation, $agent, , $reply] = sentReplyScene();
    [$older] = inboxTicketRow($tenant->identifier(), $conversation, 'closed');
    $rows = fn (): array => DB::table('ticket_list_items')->where('conversation_id', $conversation->identifier())->pluck('snippet')->unique()->values()->all();
    foreach (DB::table('tickets')->where('conversation_id', $conversation->identifier())->pluck('id') as $id) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($id);
    }
    expect(DB::table('ticket_list_items')->where('ticket_id', $older->identifier())->exists())->toBeTrue()->and($rows())->toBe(['You get 2,500 birr']);

    changeReply($agent, $reply, 'You get 3,500 birr')->assertOk();
    runListProjector(relayOutboxRow('message.edited'));
    expect($rows())->toBe(['You get 3,500 birr']);

    changeReply($agent, $reply, null)->assertOk();
    runListProjector(relayOutboxRow('message.deleted'));
    expect($rows())->not->toContain('You get 3,500 birr')->not->toContain('You get 2,500 birr');
});
