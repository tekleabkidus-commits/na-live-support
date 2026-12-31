<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\DeliveryStateMachine;
use App\Domain\Conversations\Outbound\LaneRepair;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\SendingReconciler;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| A reply that stays "Queued" for ever (Doc 04 FR-12/FR-15, T-02, T-03)
|--------------------------------------------------------------------------
|
| A lane is a Redis list on the queue cache and nothing else. When that cache loses
| its data (a restart without a disk), every reply that waited in a lane is still
| `queued` in Postgres and in NO lane: the worker never sees it again, and a second
| press on Send returned the first row without putting it back.
|
| "The lane is wiped" below is exactly that loss: the list and the index are deleted.
| Time is always given (no clock in a test): the repair is asked at a later instant.
|
*/

/** The lane fixtures of LaneFifoTest, under names of their own (Pest loads every file into one process). */
function repairLaneFixture(): array
{
    $tenant = createTenant();
    bindTenant($tenant);

    $adapter = new FakeChannelAdapter(new Capabilities(
        maxText: 4096,
        mediaTypes: ['photo'],
        supportsTyping: false,
        supportsEdit: false,
        supportsDelete: false,
        supportsButtons: false,
        replyWindow: ReplyWindow::none(),
    ));

    // A fresh adapter per test, so `sent` counts this test's sends only.
    app()->forgetInstance(AdapterRegistry::class);
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');

    return [$adapter, app(ConversationRepository::class)];
}

function repairLaneConversation(ConversationRepository $repo, string $chat): Conversation
{
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_lane_repair', 'is_shell' => true, 'created_source' => 'staff']);

    return $repo->findOrCreateForInbound('fakechan', 'bot-1', $chat, $customer->identifier());
}

function repairLaneCompose(Conversation $conversation, string $body, ?string $key = null): Message
{
    // Sync test driver: the dispatch inside compose fills the lane inline and its
    // binding middleware clears the ambient context — re-bind.
    $tenantId = app(TenantContext::class)->tenantId();
    $message = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', $body, $key);
    bindTenant($tenantId);

    return $message;
}

/** What the queue cache looks like after it lost its data. */
function wipeLanes(Conversation ...$conversations): void
{
    $tenantId = app(TenantContext::class)->tenantId();
    $redis = Redis::connection('durable');

    foreach ($conversations as $conversation) {
        $redis->command('del', [sprintf('t:%s:lane:%s', $tenantId, $conversation->identifier())]);
    }
    $redis->command('del', [sprintf('t:%s:lanes', $tenantId)]);
}

/** @return list<string> the message ids in the lane, head first */
function laneEntries(Conversation $conversation): array
{
    $entries = Redis::connection('durable')->command('lrange', [
        sprintf('t:%s:lane:%s', app(TenantContext::class)->tenantId(), $conversation->identifier()), 0, -1,
    ]);

    return is_array($entries) ? array_values($entries) : [];
}

/** @return list<string> */
function repairSentBodies(object $adapter): array
{
    return array_map(static fn (object $outbound): string => (string) $outbound->payload->body, $adapter->sent);
}

test('a queued reply that is in no lane goes back into its lane after 2 minutes and is sent ONCE — also when the repair runs twice', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-repair');
    $now = CarbonImmutable::now('UTC');

    $reply = repairLaneCompose($conversation, 'lost reply');
    wipeLanes($conversation);

    // Without a repair the worker has nothing to do, for ever.
    app(LaneWorker::class)->processOnce($now->addMinutes(3));
    expect($adapter->sent)->toHaveCount(0)
        ->and($reply->refresh()->delivery_state)->toBe('queued');

    $repair = app(LaneRepair::class);
    expect($repair->repair($now->addMinutes(3)))->toBe(1)
        ->and(laneEntries($conversation))->toBe([$reply->identifier()]);

    // A second run finds it in its lane and adds nothing (C-09).
    expect($repair->repair($now->addMinutes(4)))->toBe(0)
        ->and(laneEntries($conversation))->toBe([$reply->identifier()]);

    app(LaneWorker::class)->processOnce($now->addMinutes(4));
    app(LaneWorker::class)->processOnce($now->addMinutes(4));

    expect(repairSentBodies($adapter))->toBe(['lost reply'])
        ->and($reply->refresh()->delivery_state)->toBe('sent');

    // And a sent reply is never put back.
    expect($repair->repair($now->addMinutes(10)))->toBe(0)
        ->and(laneEntries($conversation))->toBe([]);
});

test('the repair leaves alone: a reply still in its lane, a reply younger than 2 minutes, and one older than 24 hours', function () {
    [$adapter, $repo] = repairLaneFixture();
    $now = CarbonImmutable::now('UTC');

    $inLane = repairLaneConversation($repo, 'chat-in-lane');
    $waiting = repairLaneCompose($inLane, 'waits for the rate gate');
    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(0)
        ->and(laneEntries($inLane))->toBe([$waiting->identifier()], 'a reply that was in its lane got a second entry');

    $young = repairLaneConversation($repo, 'chat-young');
    repairLaneCompose($young, 'just written');
    wipeLanes($inLane, $young);
    expect(app(LaneRepair::class)->repair($now->addSeconds(90)))->toBe(0)
        ->and(laneEntries($young))->toBe([]);

    // A reply nobody sent for a day is not sent to the customer out of nowhere.
    expect(app(LaneRepair::class)->repair($now->addHours(25)))->toBe(0)
        ->and(laneEntries($young))->toBe([])
        ->and($adapter->sent)->toHaveCount(0);
});

test('lost replies of one conversation go back in the order they were written (FR-15)', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-order');
    $now = CarbonImmutable::now('UTC');

    repairLaneCompose($conversation, 'first');
    repairLaneCompose($conversation, 'second');
    repairLaneCompose($conversation, 'third');
    wipeLanes($conversation);

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(3);

    for ($i = 0; $i < 3; $i++) {
        app(LaneWorker::class)->processOnce($now->addMinutes(3));
    }

    expect(repairSentBodies($adapter))->toBe(['first', 'second', 'third']);
});

test('a reply that failed and waits for its retry is put back only when its waiting time is over (Doc 04 FR-13 backoff)', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-backoff');
    $now = CarbonImmutable::now('UTC');

    $reply = repairLaneCompose($conversation, 'retry me');

    // Five failed sends, each after its waiting time: the next wait is the last one, 600 s.
    $at = $now;
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
        app(LaneWorker::class)->processOnce($at);
        $at = $at->addSeconds(DeliveryStateMachine::BACKOFF_SECONDS[$attempt - 1]);
    }
    expect($reply->refresh()->delivery_state)->toBe('failed_retryable')
        ->and($reply->delivery_error['attempts'])->toBe(5);
    $nextAttemptAt = CarbonImmutable::parse($reply->delivery_error['next_attempt_at']);

    wipeLanes($conversation);
    $repair = app(LaneRepair::class);

    // Its row is "old enough" by the repair's own clock, but its waiting time is NOT over.
    $early = $nextAttemptAt->subSecond();
    $reply->forceFill(['updated_at' => $early->subMinutes(5)])->save();
    expect($repair->repair($early))->toBe(0)
        ->and(laneEntries($conversation))->toBe([], 'a retry was put back before its waiting time was over');

    // Over: it goes back, and the worker makes the sixth send — the last one FR-13 allows.
    $due = $nextAttemptAt->addSecond();
    expect($repair->repair($due))->toBe(1)
        ->and(laneEntries($conversation))->toBe([$reply->identifier()]);

    $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
    app(LaneWorker::class)->processOnce($due);

    expect($reply->refresh()->delivery_state)->toBe('failed_final')
        ->and($reply->delivery_error['attempts'])->toBe(DeliveryStateMachine::MAX_SEND_ATTEMPTS)
        ->and($adapter->sent)->toHaveCount(DeliveryStateMachine::MAX_SEND_ATTEMPTS, 'the repair gave the reply more attempts than FR-13 allows');

    // Final is final: no repair brings it back, however often it runs.
    expect($repair->repair($due->addHour()))->toBe(0)
        ->and(laneEntries($conversation))->toBe([])
        ->and($adapter->sent)->toHaveCount(DeliveryStateMachine::MAX_SEND_ATTEMPTS);
});

test('a later part of a split text whose earlier part failed is NOT put back: the lane dropped it on purpose (Doc 05 EC-09)', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-split');
    $now = CarbonImmutable::now('UTC');

    $one = repairLaneCompose($conversation, 'part one');
    $two = repairLaneCompose($conversation, 'part two');
    $one->forceFill(['channel_meta' => ['split' => ['id' => 'fixture-split', 'index' => 1, 'total' => 2]]])->save();
    $two->forceFill(['channel_meta' => ['split' => ['id' => 'fixture-split', 'index' => 2, 'total' => 2]]])->save();
    app(MessageRepository::class)->updateDeliveryState($one, 'failed_final', ['reason' => 'network_error', 'attempts' => 5, 'failed_at' => $now->toIso8601String()]);
    wipeLanes($conversation);

    expect(app(LaneRepair::class)->repair($now->addMinutes(30)))->toBe(0)
        ->and(laneEntries($conversation))->toBe([])
        ->and($adapter->sent)->toHaveCount(0);
});

test('T-03: a repeated Send for a reply that is still queued and in no lane puts the SAME row back — one row, one send', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-resend');
    $now = CarbonImmutable::now('UTC');

    $first = repairLaneCompose($conversation, 'press send', 'idem-resend-1');
    wipeLanes($conversation);

    // The agent sees "Queued" and presses Send again: same key.
    $again = repairLaneCompose($conversation, 'press send', 'idem-resend-1');

    expect($again->identifier())->toBe($first->identifier())
        ->and(Message::query()->where('conversation_id', $conversation->identifier())->where('direction', 'out')->count())->toBe(1)
        ->and(laneEntries($conversation))->toBe([$first->identifier()], 'the repeated Send did not put the queued reply back into its lane');

    // A third press while it IS in its lane adds nothing.
    repairLaneCompose($conversation, 'press send', 'idem-resend-1');
    expect(laneEntries($conversation))->toBe([$first->identifier()]);

    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);
    expect(repairSentBodies($adapter))->toBe(['press send']);

    // After it was sent, the same key queues nothing and sends nothing.
    $late = repairLaneCompose($conversation, 'press send', 'idem-resend-1');
    app(LaneWorker::class)->processOnce($now);

    expect($late->identifier())->toBe($first->identifier())
        ->and(laneEntries($conversation))->toBe([])
        ->and(repairSentBodies($adapter))->toBe(['press send']);
});

test('lanes:work runs the repair: one cycle of the real command brings a lost reply back and sends it', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-command');
    $tenantId = app(TenantContext::class)->tenantId();

    $reply = repairLaneCompose($conversation, 'found by the worker');
    wipeLanes($conversation);

    // The command reads the clock itself, so the clock is set: three minutes later.
    Illuminate\Support\Carbon::setTestNow(CarbonImmutable::now('UTC')->addMinutes(3));
    try {
        $this->artisan('lanes:work', ['--tenant' => $tenantId, '--once' => true])->assertSuccessful();
    } finally {
        Illuminate\Support\Carbon::setTestNow();
    }
    bindTenant($tenantId);

    expect(repairSentBodies($adapter))->toBe(['found by the worker'])
        ->and($reply->refresh()->delivery_state)->toBe('sent');
});

/*
|--------------------------------------------------------------------------
| After the review: never out of order (FR-15), and nothing hidden
|--------------------------------------------------------------------------
*/

/** Only this conversation's lane list is lost; the index and the other lanes stay. */
function wipeOneLane(Conversation $conversation): void
{
    Redis::connection('durable')->command('del', [sprintf('t:%s:lane:%s', app(TenantContext::class)->tenantId(), $conversation->identifier())]);
}

test('FR-15: a lost reply is NOT sent after a newer reply of the same chat has gone — it is marked failed for a person to decide', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-overtaken');
    $now = CarbonImmutable::now('UTC');

    // The worker saw the second answer alone: the first one was not saved yet when it looked for older ones.
    $lost = repairLaneCompose($conversation, 'the first answer');
    wipeLanes($conversation);
    DB::table('messages')->where('id', $lost->identifier())->update(['delivery_state' => 'canceled']); // not there for it
    $newer = repairLaneCompose($conversation, 'the second answer');
    app(LaneWorker::class)->processOnce($now);
    DB::table('messages')->where('id', $lost->identifier())->update(['delivery_state' => 'queued']);
    expect(repairSentBodies($adapter))->toBe(['the second answer']);

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(0)
        ->and(laneEntries($conversation))->toBe([], 'a reply was put back behind a newer one that the customer already has');

    app(LaneWorker::class)->processOnce($now->addMinutes(3));

    expect(repairSentBodies($adapter))->toBe(['the second answer'])
        ->and($lost->refresh()->delivery_state)->toBe('failed_final')
        ->and($lost->delivery_error['reason'])->toBe('overtaken')
        ->and($newer->refresh()->delivery_state)->toBe('sent');

    // Somebody is told: the failure is an event like every other final failure.
    $failed = DB::table('outbox')->where('name', 'message.failed')->where('payload->message_id', $lost->identifier())->first();
    expect($failed)->not->toBeNull()
        ->and(json_decode($failed->payload, true)['reason'])->toBe('overtaken');

    // "Send again" is the normal manual retry (FR-13: failed_final → queued), open for this row.
    app(DeliveryStateMachine::class)->transition($lost, App\Domain\Conversations\Outbound\DeliveryState::Queued);
    expect($lost->refresh()->delivery_state)->toBe('queued');
});

test('FR-13: a reply that a person has sent again is not failed for a newer one, however long its job waits; its later parts with it', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-sent-again');
    $now = CarbonImmutable::now('UTC');
    $tenantId = app(TenantContext::class)->tenantId();
    $parts = [repairLaneCompose($conversation, 'part one'), repairLaneCompose($conversation, 'part two')];
    foreach ($parts as $i => $part) {
        DB::table('messages')->where('id', $part->identifier())->update(['channel_meta' => json_encode(['split' => ['id' => 'fixture-split', 'index' => $i + 1, 'total' => 2]])]);
    }
    $rows = app(MessageRepository::class);
    $rows->updateDeliveryState($parts[0]->refresh(), 'failed_final', ['reason' => 'network_error']);
    $rows->updateDeliveryState(repairLaneCompose($conversation, 'newer'), 'sent');

    app(App\Domain\Conversations\Outbound\RetryOutbound::class)->retry($conversation, $parts[0], App\Models\User::factory()->create());
    bindTenant($tenantId);
    wipeLanes($conversation); // its job has not come yet

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(2);
    foreach (range(1, 3) as $round) {
        app(LaneWorker::class)->processOnce($now->addMinutes(3));
    }

    expect(repairSentBodies($adapter))->toBe(['part one', 'part two'])
        ->and($parts[0]->refresh()->delivery_state)->toBe('sent')
        ->and($parts[1]->refresh()->delivery_state)->toBe('sent');
});

test('FR-15: a lost reply goes back IN FRONT of a newer one that still waits in the lane', function () {
    [, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-insert');
    $now = CarbonImmutable::now('UTC');

    $older = repairLaneCompose($conversation, 'one');
    wipeLanes($conversation);
    $newer = repairLaneCompose($conversation, 'two');
    expect(laneEntries($conversation))->toBe([$newer->identifier()]);

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(1)
        ->and(laneEntries($conversation))->toBe([$older->identifier(), $newer->identifier()]);
});

test('FR-15: a newer lost reply does not go back before an older one that waits for its retry', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-behind-retry');
    $now = CarbonImmutable::now('UTC');

    $older = repairLaneCompose($conversation, 'retry me');
    $at = $now;
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
        app(LaneWorker::class)->processOnce($at);
        $at = $at->addSeconds(DeliveryStateMachine::BACKOFF_SECONDS[$attempt - 1]);
    }
    $nextAttemptAt = CarbonImmutable::parse($older->refresh()->delivery_error['next_attempt_at']);
    $newer = repairLaneCompose($conversation, 'after it');
    wipeLanes($conversation);

    $early = $nextAttemptAt->subSecond();
    $older->forceFill(['updated_at' => $early->subMinutes(5)])->save();
    $newer->forceFill(['updated_at' => $early->subMinutes(5)])->save();
    $repair = app(LaneRepair::class);

    expect($repair->repair($early))->toBe(0)
        ->and(laneEntries($conversation))->toBe([], 'the newer reply went back while the older one still waits for its retry');

    expect($repair->repair($nextAttemptAt->addSecond()))->toBe(2)
        ->and(laneEntries($conversation))->toBe([$older->identifier(), $newer->identifier()]);
});

test('more than 200 waiting replies that need nothing do not hide a lost one behind them', function () {
    [, $repo] = repairLaneFixture();
    $busy = repairLaneConversation($repo, 'chat-busy');
    $now = CarbonImmutable::now('UTC');

    // 201 replies that are in their lane (a channel that is down for a while).
    for ($i = 0; $i <= LaneRepair::BATCH; $i++) {
        repairLaneCompose($busy, 'waiting '.$i);
    }

    $other = repairLaneConversation($repo, 'chat-behind-the-batch');
    $lost = repairLaneCompose($other, 'lost');
    wipeOneLane($other);

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(1)
        ->and(laneEntries($other))->toBe([$lost->identifier()]);
});

test('a lane that kept its rows and lost its index entry is found again', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-no-index');
    $now = CarbonImmutable::now('UTC');

    $reply = repairLaneCompose($conversation, 'in a lane nobody visits');
    Redis::connection('durable')->command('del', [sprintf('t:%s:lanes', app(TenantContext::class)->tenantId())]);

    app(LaneWorker::class)->processOnce($now);
    expect($adapter->sent)->toHaveCount(0);

    // Nothing is put back (the row IS in its lane), but the lane is in the index again.
    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(0)
        ->and(laneEntries($conversation))->toBe([$reply->identifier()]);

    app(LaneWorker::class)->processOnce($now->addMinutes(3));

    expect(repairSentBodies($adapter))->toBe(['in a lane nobody visits']);
});

test('a reply that waits in a lane is not sent to a customer who was blocked in the meantime (Doc 08 T-06, the customer-level guard)', function () {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-blocked-customer');
    $now = CarbonImmutable::now('UTC');

    $reply = repairLaneCompose($conversation, 'must not go');
    // The customer is blocked and the cascade has not reached this conversation yet.
    DB::table('customers')->where('id', $conversation->customer_id)->update(['blocked' => true]);

    app(LaneWorker::class)->processOnce($now);

    expect($adapter->sent)->toHaveCount(0)
        ->and($reply->refresh()->delivery_state)->toBe('canceled')
        ->and(laneEntries($conversation))->toBe([]);
});

test('FR-15: a lost reply is NOT sent after the account owner answered from the phone — but a note or a new customer message does not stop it', function () {
    [$adapter, $repo] = repairLaneFixture();
    $now = CarbonImmutable::now('UTC');
    $tenantId = app(TenantContext::class)->tenantId();
    $inbound = static fn (Conversation $conversation, string $author, string $kind): bool => DB::table('messages')->insert([
        'id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(),
        'direction' => 'in', 'author_type' => $author, 'kind' => $kind, 'body' => '[FIXTURE] later', 'is_internal' => $kind === 'note',
    ]);

    $answered = repairLaneConversation($repo, 'chat-phone-answer');
    $stale = repairLaneCompose($answered, 'too late now');
    $noted = repairLaneConversation($repo, 'chat-note-only');
    $stillWanted = repairLaneCompose($noted, 'still wanted');
    wipeLanes($answered, $noted);

    $inbound($answered, 'agent', 'text');   // the owner typed on the phone
    $inbound($noted, 'agent', 'note');      // an internal note
    $inbound($noted, 'customer', 'text');   // the customer wrote again

    expect(app(LaneRepair::class)->repair($now->addMinutes(3)))->toBe(1)
        ->and(laneEntries($answered))->toBe([], 'a reply was put back after the owner had already answered from the phone')
        ->and($stale->refresh()->delivery_state)->toBe('failed_final')
        ->and($stale->delivery_error['reason'])->toBe('overtaken')
        ->and(laneEntries($noted))->toBe([$stillWanted->identifier()]);

    app(LaneWorker::class)->processOnce($now->addMinutes(3));
    expect(repairSentBodies($adapter))->toBe(['still wanted']);
});

test('ADR 0025, EC-04: the worker died in the middle of a send and the customer is blocked: the reply still says what is known of it', function (bool $customer, ?string $accepted, string $state, ?string $reason) {
    [$adapter, $repo] = repairLaneFixture();
    $conversation = repairLaneConversation($repo, 'chat-blocked');
    $reply = repairLaneCompose($conversation, 'fixture');
    app(MessageRepository::class)->updateDeliveryState($reply, 'sending');
    if ($accepted !== null) {
        app(MessageRepository::class)->recordExternalMessageId($reply, $accepted);
    }
    $customer
        ? Customer::query()->whereKey($conversation->customer_id)->update(['blocked' => true])
        : Conversation::query()->whereKey($conversation->identifier())->update(['state' => 'blocked']);
    $now = CarbonImmutable::now('UTC');

    app(LaneWorker::class)->processOnce($now);
    expect($reply->refresh()->delivery_state)->toBe('sending');

    app(SendingReconciler::class)->reconcile($now->addMinutes(5));
    app(LaneWorker::class)->processOnce($now->addMinutes(5));

    expect($reply->refresh()->delivery_state)->toBe($state)
        ->and($reply->delivery_error['reason'] ?? null)->toBe($reason)
        ->and(laneEntries($conversation))->toBe([])
        ->and($adapter->sent)->toBe([]);
})->with([
    'the chat is blocked, no answer known' => [false, null, 'failed_final', 'delivery_unknown'],
    'the customer is blocked, no answer known' => [true, null, 'failed_final', 'delivery_unknown'],
    'the chat is blocked, the channel had accepted it' => [false, 'fixture-out-1', 'sent', null],
]);
