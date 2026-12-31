<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneRepair;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Outbound\RetryOutbound;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| FR-15 — per-conversation FIFO lanes (Doc 04 S20 step 4; AC-03's head-block
| half — the 10k soak is the step-9 drill; §12's fairness rule)
|--------------------------------------------------------------------------
*/

function laneFixture(): array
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

    $registry = app(AdapterRegistry::class);
    if (! in_array('fakechan', $registry->channels(), true)) {
        $registry->register('fakechan', $adapter, 'webchat-in', 'webchat-out');
    }

    return [$adapter, app(ConversationRepository::class)];
}

function laneConversation(ConversationRepository $repo, string $chat): Conversation
{
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_lane', 'is_shell' => true, 'created_source' => 'staff']);

    return $repo->findOrCreateForInbound('fakechan', 'bot-1', $chat, $customer->identifier());
}

function laneCompose(Conversation $conversation, string $body): Message
{
    // Sync test driver: the dispatch inside compose fills the lane inline and
    // its binding middleware clears the ambient context — re-bind (see
    // OutboundPipelineTest's helper for the full note).
    $tenantId = app(App\Support\Tenancy\TenantContext::class)->tenantId();

    $message = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', $body);

    bindTenant($tenantId);

    return $message;
}

test('FR-15: a lane sends in compose order, one attempt per cycle', function () {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-fifo');
    $now = CarbonImmutable::now('UTC');

    laneCompose($conversation, 'first');
    laneCompose($conversation, 'second');
    laneCompose($conversation, 'third');

    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);

    $bodies = array_map(
        fn ($outbound): string => (string) $outbound->payload->body,
        $adapter->sent,
    );

    expect($bodies)->toBe(['first', 'second', 'third']);
});

test('FR-15: a failed(retryable) head BLOCKS the lane — the message behind it does not overtake', function () {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-block');
    $now = CarbonImmutable::now('UTC');

    $stuck = laneCompose($conversation, 'stuck');
    laneCompose($conversation, 'behind');

    $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
    app(LaneWorker::class)->processOnce($now);

    expect($stuck->refresh()->delivery_state)->toBe('failed_retryable');

    // Same instant (inside backoff): the lane is HELD; 'behind' is not attempted.
    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);

    expect(count($adapter->sent))->toBe(1) // only the failed attempt's record
        ->and(Message::query()->where('body', 'behind')->sole()->delivery_state)->toBe('queued');
});

test('FR-15: past the 10-minute cap the lane SKIPS — head demoted, conversation.lane_skipped + audit emitted, lane drains', function () {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-skip');
    $now = CarbonImmutable::now('UTC');

    $stuck = laneCompose($conversation, 'stuck');
    $behind = laneCompose($conversation, 'behind');

    // The head has been failing for 11 minutes and is mid-backoff (retry not due).
    app(MessageRepository::class)->updateDeliveryState($stuck, 'failed_retryable', [
        'reason' => 'network_error',
        'attempts' => 4,
        'first_failed_at' => $now->subMinutes(11)->toIso8601String(),
        'next_attempt_at' => $now->addMinutes(5)->toIso8601String(),
    ]);

    app(LaneWorker::class)->processOnce($now); // fires the skip

    expect(DB::table('outbox')->where('name', 'conversation.lane_skipped')->count())->toBe(1)
        ->and(DB::table('audit_log')->where('action_key', 'conversation.lane_skipped')->count())->toBe(1)
        ->and(app(OutboundLanes::class)->peekHead($conversation->identifier()))->toBe($behind->identifier());

    app(LaneWorker::class)->processOnce($now); // the lane now drains past the stuck head

    expect($behind->refresh()->delivery_state)->toBe('sent')
        ->and($stuck->refresh()->delivery_state)->toBe('failed_retryable'); // still retrying, from the tail
});

test('§12 fairness: a hot lane cannot starve idle lanes — one attempt per lane per cycle, every lane progresses', function () {
    [$adapter, $repo] = laneFixture();
    $now = CarbonImmutable::now('UTC');

    $hot = laneConversation($repo, 'chat-hot');
    for ($i = 0; $i < 5; $i++) {
        laneCompose($hot, 'hot-'.$i);
    }

    $quiet = [];
    foreach (['a', 'b', 'c'] as $suffix) {
        $conversation = laneConversation($repo, 'chat-quiet-'.$suffix);
        $quiet[] = laneCompose($conversation, 'quiet-'.$suffix);
    }

    // ONE cycle: four lanes, four sends — the hot lane got exactly one attempt.
    expect(app(LaneWorker::class)->processOnce($now))->toBe(4)
        ->and(count($adapter->sent))->toBe(4);

    foreach ($quiet as $message) {
        expect($message->refresh()->delivery_state)->toBe('sent');
    }

    $hotBodies = array_values(array_filter(
        array_map(fn ($outbound): ?string => $outbound->payload->body, $adapter->sent),
        fn (?string $body): bool => $body !== null && str_starts_with($body, 'hot-'),
    ));

    expect($hotBodies)->toBe(['hot-0']); // round-robin, not hot-lane monopoly
});

/** @return list<string> */
function laneSentBodies(FakeChannelAdapter $adapter): array
{
    return array_map(static fn ($outbound): string => (string) $outbound->payload->body, $adapter->sent);
}

test('FR-15: replies leave in the order they were written, in whatever order their jobs fill the lane', function (array $jobs, int $seconds = 0) {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-jobs');
    $lanes = app(OutboundLanes::class);
    $now = CarbonImmutable::now('UTC');
    $ids = [];

    // Every reply is saved; the lane is empty, because no job has come so far.
    foreach (['one', 'two', 'three', 'four'] as $body) {
        $ids[] = $id = laneCompose($conversation, $body)->identifier();
        $lanes->remove($conversation->identifier(), $id);
    }

    $now = $now->addSeconds($seconds);
    // The jobs end in this order, and the worker makes a round after each of them.
    foreach ($jobs as $job) {
        $lanes->push($conversation->identifier(), $ids[$job]);
        app(LaneWorker::class)->processOnce($now);
    }
    foreach (range(1, 8) as $round) {
        app(LaneWorker::class)->processOnce($now);
    }

    expect(laneSentBodies($adapter))->toBe(['one', 'two', 'three', 'four'])
        ->and($lanes->entries($conversation->identifier()))->toBe([]);
})->with(['in order' => [[0, 1, 2, 3]], 'backwards' => [[3, 2, 1, 0]], 'mixed' => [[2, 0, 3, 1]], 'one job for all' => [[3]], 'one job for all, the others lost' => [[3], LaneRepair::WAIT_SECONDS + 1]]);

test('FR-15: an older reply that comes late holds the lane like every head when its send fails', function () {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-late');
    $now = CarbonImmutable::now('UTC');
    $older = laneCompose($conversation, 'older');
    $newer = laneCompose($conversation, 'newer');
    app(OutboundLanes::class)->remove($conversation->identifier(), $older->identifier());

    $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);

    expect($older->refresh()->delivery_state)->toBe('failed_retryable')
        ->and($newer->refresh()->delivery_state)->toBe('queued')
        ->and(app(OutboundLanes::class)->entries($conversation->identifier()))->toBe([$older->identifier(), $newer->identifier()]);

    app(LaneWorker::class)->processOnce($now->addMinute());
    app(LaneWorker::class)->processOnce($now->addMinute());

    expect(laneSentBodies($adapter))->toBe(['older', 'older', 'newer']); // the first of them failed
});

test('FR-15: a reply that must not go by itself is not brought in front', function (string $why) {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-out');
    $lanes = app(OutboundLanes::class);
    $now = CarbonImmutable::now('UTC');
    $older = laneCompose($conversation, 'older');
    $lanes->remove($conversation->identifier(), $older->identifier());

    if ($why === 'a newer one has gone') {
        app(MessageRepository::class)->updateDeliveryState(laneCompose($conversation, 'gone'), 'sent');
        $now = $now->addSeconds(LaneRepair::WAIT_SECONDS + 1); // its job is not expected any more
    } elseif ($why === 'it is a day old') {
        $now = $now->addHours(LaneRepair::MAX_AGE_HOURS)->addMinute();
    } else {
        $split = static fn (int $index): string => json_encode(['split' => ['id' => 'fixture-split', 'index' => $index, 'total' => 2]], JSON_THROW_ON_ERROR);
        $part = laneCompose($conversation, 'part two');
        $lanes->remove($conversation->identifier(), $part->identifier());
        DB::table('messages')->where('id', $older->identifier())->update(['channel_meta' => $split(1), 'delivery_state' => 'failed_final']);
        DB::table('messages')->where('id', $part->identifier())->update(['channel_meta' => $split(2)]);
    }
    laneCompose($conversation, 'newest');

    foreach (range(1, 4) as $round) {
        app(LaneWorker::class)->processOnce($now);
    }

    expect(laneSentBodies($adapter))->toBe(['newest']);
})->with(['a newer one has gone', 'it is a day old', 'the first part of its text failed']);

test('FR-15: two replies that will both go keep their order, also when something newer has gone before them', function (string $older, bool $long) {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-passed');
    $lanes = app(OutboundLanes::class);
    $rows = app(MessageRepository::class);
    $now = CarbonImmutable::now('UTC');
    $one = laneCompose($conversation, 'one');
    $two = laneCompose($conversation, 'two');
    $rows->updateDeliveryState(laneCompose($conversation, 'gone'), 'sent');
    foreach ([$one, $two] as $row) {
        $lanes->remove($conversation->identifier(), $row->identifier());
        if ($older === 'sent again by a person') {
            $rows->updateDeliveryState($row, 'failed_final', ['reason' => 'network_error']);
            app(RetryOutbound::class)->retry($conversation, $row->refresh(), User::factory()->create());
            bindTenant($row->getAttribute('tenant_id'));
            $lanes->remove($conversation->identifier(), $row->identifier());
        }
    }
    $lanes->push($conversation->identifier(), $two->identifier()); // its job was the faster one
    if ($older === 'in the lane, behind') {
        $lanes->push($conversation->identifier(), $one->identifier());
    }
    $now = $long ? $now->addSeconds(LaneRepair::WAIT_SECONDS + 1) : $now;

    foreach (range(1, 4) as $round) {
        app(LaneWorker::class)->processOnce($now);
    }

    expect(laneSentBodies($adapter))->toBe(['one', 'two']);
})->with([
    'its job is on its way' => ['on its way', false],
    'its entry stands behind' => ['in the lane, behind', true],
    'a person sent both again' => ['sent again by a person', true],
]);

test('FR-15: an older reply that came in front holds the chat for ten minutes at most', function () {
    [$adapter, $repo] = laneFixture();
    $conversation = laneConversation($repo, 'chat-ten');
    $start = CarbonImmutable::now('UTC');
    $older = laneCompose($conversation, 'older');
    laneCompose($conversation, 'newer');
    app(OutboundLanes::class)->remove($conversation->identifier(), $older->identifier());
    foreach (range(1, 5) as $try) {
        $adapter->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
    }

    $at = [];
    for ($second = 0; $second <= 700; $second += 10) {
        $before = count($adapter->sent);
        app(LaneWorker::class)->processOnce($start->addSeconds($second));
        foreach (array_slice(laneSentBodies($adapter), $before) as $body) {
            $at[$body][] = $second;
        }
    }

    expect($at['newer'])->toHaveCount(1)
        ->and($at['newer'][0])->toBeGreaterThan(600)->toBeLessThanOrEqual(630)
        // The channel is back with that send, so the one that waited goes right behind it (FS-01), once.
        ->and(array_slice(laneSentBodies($adapter), -2))->toBe(['newer', 'older'])
        ->and($older->refresh()->delivery_state)->toBe('sent');
});
