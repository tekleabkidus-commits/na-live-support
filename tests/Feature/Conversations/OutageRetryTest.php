<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Adapters\FakeChannelAdapter;

/**
 * Doc 04 FR-13 together with FR-15, played second by second through an outage of the channel:
 * the first send and five retries (after 1 s, 5 s, 30 s, 2 min, 10 min), and a lane that is
 * held for 10 minutes at most. The last wait ends AFTER that cap.
 */

/** A channel that is away until second `$back`, and remembers what was tried when. */
final class OutageChannel extends FakeChannelAdapter
{
    public int $second = 0;

    /** @var list<string> */
    public array $tried = [];

    /** @var list<string> */
    public array $arrived = [];

    public function __construct(private readonly int $back)
    {
        parent::__construct(new Capabilities(
            maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false,
            supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none(),
        ));
    }

    public function send(OutboundMessage $message): SendResult
    {
        $this->tried[] = $this->second.' '.$message->payload->body;

        if ($this->second < $this->back) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError));
        }

        $this->arrived[] = (string) $message->payload->body;

        return parent::send($message);
    }
}

/**
 * @param  list<string>  $replies
 * @param  int  $parts  the first so many replies are the parts of one split text (Doc 05 EC-09)
 * @return array{OutageChannel, array<string, string>, list<string>} the channel, state by reply, what is left in the lane
 */
function playOutage(int $back, int $until, array $replies, int $parts = 0): array
{
    $tenant = createTenant();
    bindTenant($tenant);
    $channel = new OutageChannel($back);
    app(AdapterRegistry::class)->register('fakechan', $channel, 'webchat-in', 'webchat-out');
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_outage', 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('fakechan', 'bot-1', 'chat-outage', $customer->identifier());

    $rows = [];
    foreach ($replies as $i => $body) {
        $rows[$body] = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', $body);
        bindTenant($tenant);
        if ($i < $parts) {
            $rows[$body]->forceFill(['channel_meta' => ['split' => ['id' => 'fixture-split', 'index' => $i + 1, 'total' => $parts]]])->save();
        }
    }

    $start = CarbonImmutable::parse('2026-12-01T08:00:00Z');
    for ($second = 0; $second <= $until; $second++) {
        $channel->second = $second;
        app(LaneWorker::class)->processOnce($start->addSeconds($second));
    }

    return [
        $channel,
        array_map(static fn ($row): string => (string) $row->refresh()->delivery_state, $rows),
        app(OutboundLanes::class)->entries($conversation->identifier()),
    ];
}

/** @return array{int, int} events, audit entries */
function laneSkipsTold(): array
{
    return [
        DB::table('outbox')->where('name', 'conversation.lane_skipped')->count(),
        DB::table('audit_log')->where('action_key', 'conversation.lane_skipped')->count(),
    ];
}

it('FR-13: sends a reply after an outage of twelve minutes, with the last retry', function () {
    [$channel, $states, $left] = playOutage(back: 720, until: 800, replies: ['one']);

    expect($channel->tried)->toBe(['0 one', '1 one', '6 one', '36 one', '156 one', '756 one'])
        ->and($states)->toBe(['one' => 'sent'])
        ->and($channel->arrived)->toBe(['one'])
        ->and($left)->toBe([])
        // The warning comes once, not in every cycle of the last wait.
        ->and(laneSkipsTold())->toBe([1, 1]);
});

it('FR-13: gives up after the fifth retry', function () {
    [$channel, $states, $left] = playOutage(back: 5000, until: 1500, replies: ['one']);

    expect($channel->tried)->toHaveCount(6)
        ->and($channel->tried[5])->toBe('756 one')
        ->and($states)->toBe(['one' => 'failed_final'])
        ->and($left)->toBe([]);
});

it('FR-15: newer replies pass after ten minutes, and the late one still goes out behind them, once', function () {
    [$channel, $states, $left] = playOutage(back: 180, until: 800, replies: ['one', 'two', 'three']);

    expect($channel->tried)->toBe(['0 one', '1 one', '6 one', '36 one', '156 one', '602 two', '603 three', '756 one'])
        ->and($channel->arrived)->toBe(['two', 'three', 'one'])
        ->and(array_values(array_unique($states)))->toBe(['sent'])
        ->and($left)->toBe([])
        ->and(laneSkipsTold())->toBe([1, 1]);
});

it('FR-15: the parts of a split text stay in their order behind the newer reply', function () {
    [$channel, $states, $left] = playOutage(back: 720, until: 800, replies: ['part 1', 'part 2', 'part 3', 'newer'], parts: 3);

    expect($channel->arrived)->toBe(['newer', 'part 1', 'part 2', 'part 3'])
        ->and(array_values(array_unique($states)))->toBe(['sent'])
        ->and($left)->toBe([])
        ->and(laneSkipsTold())->toBe([1, 1]);
});

it('FR-15: a split text that was passed and then failed does not hold the chat a second time', function () {
    // 44 s after part 1 failed for good, part 2 has left the lane: nothing waits behind it.
    [$channel, $states, $left] = playOutage(back: 5000, until: 800, replies: ['part 1', 'part 2'], parts: 2);

    expect($channel->tried)->toHaveCount(6)
        ->and($states)->toBe(['part 1' => 'failed_final', 'part 2' => 'queued'])
        ->and($left)->toBe([])
        ->and(laneSkipsTold())->toBe([1, 1]);
});
