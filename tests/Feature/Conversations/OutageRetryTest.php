<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Outbound\ChannelHealthTracker;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\DeliveryState;
use App\Domain\Conversations\Outbound\DeliveryStateMachine;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Outbound\SendingReconciler;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\Adapters\FakeChannelAdapter;

/**
 * Doc 04 FR-13 together with FR-15, played second by second through an outage of the channel:
 * the first send and five retries (after 1 s, 5 s, 30 s, 2 min, 10 min), and a lane that is
 * held for 10 minutes at most. The last wait ends AFTER that cap.
 */

/** A channel that is away until second `$back`, and remembers what was tried when. */
class OutageChannel extends FakeChannelAdapter
{
    public int $second = 0;

    /** @var list<string> */
    public array $tried = [];

    /** @var list<string> */
    public array $arrived = [];

    /** @var array<string, DeliveryFailureReason> a reply that fails for itself while the channel works */
    public array $ownFault = [];

    /** @var list<string> replies that our own pacing refuses at the moment */
    public array $paced = [];

    /** "Too many requests", with this many seconds to wait. */
    public ?int $asksToWait = null;

    /** Runs while a send is on its way. */
    public ?Closure $during = null;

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
        if ($this->during !== null) {
            ($this->during)($this->second);
        }

        if ($this->second < $this->back) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError));
        }

        if ($this->asksToWait !== null) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, $this->asksToWait));
        }

        if (in_array($message->payload->body, $this->paced, true)) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, 0));
        }

        if (isset($this->ownFault[$message->payload->body])) {
            return SendResult::failed(new AdapterError($this->ownFault[$message->payload->body]));
        }

        $this->arrived[] = (string) $message->payload->body;

        return parent::send($message);
    }
}

/**
 * @param  list<string>  $replies
 * @param  int  $parts  the first so many replies are the parts of one split text (Doc 05 EC-09)
 * @param  Closure(int, OutageChannel, Conversation): void|null  $each  before each second
 * @return array{OutageChannel, array<string, string>, list<string>} the channel, state by reply, what is left in the lane
 */
function playOutage(int $back, int $until, array $replies, int $parts = 0, ?Closure $each = null): array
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
        if ($each !== null) {
            $each($second, $channel, $conversation);
            bindTenant($tenant);
        }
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

    expect($channel->tried)->toBe(['0 one', '1 one', '6 one', '36 one', '156 one', '602 two', '603 three', '604 one'])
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

/** Another chat with one reply in it. */
function secondChat(string $body, string $endpoint = 'bot-1'): void
{
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_second', 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('fakechan', $endpoint, 'chat-'.$body, $customer->identifier());
    app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', $body);
}

it('FS-01: when the channel is back, the waiting replies go out at once and in order', function () {
    [$channel, $states] = playOutage(180, 260, ['one', 'two', 'three'], each: function (int $second): void {
        if ($second === 200) {
            secondChat('other');
        }
    });

    expect(array_slice($channel->tried, 5))->toBe(['200 other', '201 one', '202 two', '203 three'])
        ->and(array_values(array_unique($states)))->toBe(['sent'])
        ->and(laneSkipsTold())->toBe([0, 0]);
});

it('FS-01: with one chat open, an answer of the channel to the health question is enough', function () {
    [$channel, $states] = playOutage(180, 400, ['one', 'two', 'three'], each: function (int $second): void {
        if ($second === 300) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
            expect(DB::table('outbox')->where('name', 'channel.health.changed')->count())->toBe(1, 'only a reply that arrives says "healthy"');
        }
    });

    expect(array_slice($channel->tried, 5))->toBe(['300 one', '301 two', '302 three'])
        ->and(array_values(array_unique($states)))->toBe(['sent'])
        ->and(DB::table('outbox')->where('name', 'channel.health.changed')->count())->toBe(2)
        ->and(laneSkipsTold())->toBe([0, 0]);
});

it('FS-01: a channel that answers questions but takes no messages brings one try, not one per question', function () {
    $ask = function (int $second): void {
        if ($second === 50 || $second === 60 || $second === 70) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
    };
    [$channel, $states] = playOutage(5000, 75, ['one'], each: $ask);

    // The answer at 50 s brought a try, those at 60 and 70 did nothing; the next one is due at 156 s.
    expect($channel->tried)->toBe(['0 one', '1 one', '6 one', '36 one', '50 one'])
        ->and($states)->toBe(['one' => 'failed_retryable']);
});

it('FS-01: many replies that arrive wake the waiting ones once', function () {
    [$channel] = playOutage(180, 260, ['one'], each: function (int $second, OutageChannel $channel): void {
        if ($second === 200) {
            foreach (['a', 'b', 'c', 'd'] as $body) {
                secondChat($body);
            }
        }
    });

    $tries = array_values(array_filter($channel->tried, static fn (string $try): bool => str_ends_with($try, ' one')));
    expect($tries)->toHaveCount(6)
        ->and($channel->arrived)->toHaveCount(5);
});

it('FS-01: a reply that waits for a reason of its own is not woken by the others', function (DeliveryFailureReason $reason) {
    [$channel, $states] = playOutage(180, 260, ['one'], each: function (int $second, OutageChannel $channel, Conversation $conversation) use ($reason): void {
        // At its try of second 36 the channel is away; its try at 156 fails for itself.
        if ($second === 200) {
            DB::table('messages')->where('conversation_id', $conversation->identifier())->update([
                'delivery_error' => json_encode(['reason' => $reason->value, 'attempts' => 5, 'first_failed_at' => '2026-12-01T08:00:00+00:00', 'next_attempt_at' => '2026-12-01T08:12:36+00:00']),
            ]);
            secondChat('other');
        }
    });

    expect(array_slice($channel->tried, 5))->toBe(['200 other'])
        ->and($states)->toBe(['one' => 'failed_retryable']);
})->with([DeliveryFailureReason::RateLimited, DeliveryFailureReason::CredentialsUnavailable]);

it('FS-01: another endpoint of the same channel is not woken', function () {
    [$channel, $states] = playOutage(180, 260, ['one'], each: function (int $second): void {
        if ($second === 200) {
            secondChat('other bot', 'bot-2');
        }
    });

    expect(array_slice($channel->tried, 5))->toBe(['200 other bot'])
        ->and($states)->toBe(['one' => 'failed_retryable']);
});

it('FR-13: a reply that alone gets "channel unavailable" is woken by the others once, not again and again', function () {
    [$channel, $states] = playOutage(0, 200, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->ownFault = ['one' => DeliveryFailureReason::ChannelUnavailable];
        if ($second % 20 === 10) {
            secondChat('ok '.$second); // the channel works for the others all the time
        }
    });

    $tries = array_values(array_filter($channel->tried, static fn (string $try): bool => str_ends_with($try, ' one')));
    // Three failures in a row look like an outage (FS-01's threshold), so the next success brings
    // one more try, at 11 s. The waits stay its own: 36 s, then 2 min, then 10 min.
    expect($tries)->toBe(['0 one', '1 one', '6 one', '11 one', '36 one', '156 one'])
        ->and($states)->toBe(['one' => 'failed_retryable']);
});

/** A channel that answers "too many requests" the first few times. */
function busyChannel(OutageChannel $channel, int $times, int $seconds): void
{
    for ($i = 0; $i < $times; $i++) {
        $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, $seconds)));
    }
}

it('Doc 04 FR-13, Doc 05 FR-18: the next try waits for the longer of the step and the time that the channel asks for', function (int $seconds, array $tried) {
    [$channel, $states] = playOutage(0, 130, ['one'], each: function (int $second, OutageChannel $channel) use ($seconds): void {
        if ($second === 0) {
            busyChannel($channel, 3, $seconds);
        }
    });

    expect($channel->tried)->toBe($tried)->and($states)->toBe(['one' => 'sent']);
})->with([
    'longer' => [40, ['0 one', '40 one', '80 one', '120 one']],
    'shorter than the later steps' => [2, ['0 one', '2 one', '7 one', '37 one']],
]);

it('Doc 04 FR-13, Doc 05 FR-18: twenty seconds of "too many requests, retry after 1": every reply arrives once, none is given up', function () {
    [$channel, $states] = playOutage(0, 60, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->asksToWait = $second < 20 ? 1 : null;
        if ($second === 0) {
            foreach (range(1, 20) as $chat) {
                secondChat('reply '.$chat);
            }
        }
    });

    expect($channel->arrived)->toHaveCount(21)
        ->and(array_unique($channel->arrived))->toHaveCount(21)
        ->and($states)->toBe(['one' => 'sent'])
        ->and(Message::query()->where('direction', 'out')->where('delivery_state', '<>', 'sent')->count())->toBe(0);
});

it('FR-13, Doc 05 FR-18: the wait counts from the answer, not from the start of the round, and is never cut short', function (DeliveryFailureReason $reason, ?int $asked, string $next) {
    $tenant = createTenant();
    bindTenant($tenant);
    // The answer comes 29.1 s after the round has begun.
    $channel = new class(0) extends OutageChannel
    {
        public function send(OutboundMessage $message): SendResult
        {
            Illuminate\Support\Carbon::setTestNow('2026-12-01T08:00:29.900Z');

            return parent::send($message);
        }
    };
    app(AdapterRegistry::class)->register('fakechan', $channel, 'webchat-in', 'webchat-out');
    $channel->scriptResult(SendResult::failed(new AdapterError($reason, $asked)));
    secondChat('one');
    bindTenant($tenant);

    Illuminate\Support\Carbon::setTestNow('2026-12-01T08:00:00.800Z');
    try {
        $this->artisan('lanes:work', ['--tenant' => $tenant->identifier(), '--once' => true])->assertSuccessful();
    } finally {
        Illuminate\Support\Carbon::setTestNow();
    }
    bindTenant($tenant);

    $reply = Message::query()->where('body', 'one')->sole();
    expect($reply->delivery_state)->toBe('failed_retryable')
        ->and(CarbonImmutable::parse($reply->delivery_error['next_attempt_at'])->format('H:i:s.v'))->toBe($next);
})->with([
    'the channel asks for 30 s' => [DeliveryFailureReason::RateLimited, 30, '08:00:59.900'],
    'the first step' => [DeliveryFailureReason::NetworkError, null, '08:00:30.900'],
    'our own pacing' => [DeliveryFailureReason::RateLimited, 0, '08:00:30.900'],
]);

it('FR-16: our own pacing uses no attempt, however often it refuses', function () {
    [$channel, $states] = playOutage(0, 30, ['one'], each: function (int $second, OutageChannel $channel): void {
        if ($second === 0) {
            busyChannel($channel, 12, 0);
        }
    });

    expect($channel->tried)->toHaveCount(13)->and($states)->toBe(['one' => 'sent']);
});

it('FR-16: a chat does not hang on our own pacing: after ten minutes the others pass, and the reply goes when the pacing allows it', function () {
    [$channel, $states] = playOutage(0, 25, ['one', 'two'], each: function (int $second, OutageChannel $channel, Conversation $conversation): void {
        $channel->paced = $second < 20 ? ['one'] : [];
        if ($second === 2) {
            // It has been refused for 595 seconds by now.
            DB::table('messages')->where('conversation_id', $conversation->identifier())->where('body', 'one')
                ->update(['delivery_error' => DB::raw("jsonb_set(delivery_error, '{first_failed_at}', '\"2026-12-01T07:50:07+00:00\"')")]);
        }
        // The worker looks several times a second.
        app(LaneWorker::class)->processOnce(CarbonImmutable::parse('2026-12-01T08:00:00Z')->addSeconds($second));
    });

    expect($channel->arrived)->toBe(['two', 'one'])
        ->and($channel->tried)->toContain('9 two', '20 one')
        ->and($states)->toBe(['one' => 'sent', 'two' => 'sent'])
        ->and(laneSkipsTold())->toBe([1, 1]);
});

it('FR-13: "too many requests" from the channel itself uses an attempt each time', function () {
    [$channel, $states] = playOutage(0, 800, ['one'], each: function (int $second, OutageChannel $channel): void {
        if ($second === 0) {
            busyChannel($channel, 12, 3);
        }
    });

    expect($channel->tried)->toBe(['0 one', '3 one', '8 one', '38 one', '158 one', '758 one'])
        ->and($states)->toBe(['one' => 'failed_final']);
});

it('Doc 05 EC-08: a send says how long the reply window stays open, and nothing when there is no window', function (?string $closesAt, ?int $left) {
    [$channel] = playOutage(0, 0, ['one'], each: function (int $second, OutageChannel $channel, Conversation $conversation) use ($closesAt): void {
        DB::table('conversations')->where('id', $conversation->identifier())->update(['reply_window_expires_at' => $closesAt]);
    });

    expect($channel->sent[0]->channelMeta['window_seconds_left'])->toBe($left);
})->with([
    'twenty minutes' => ['2026-12-01T08:20:00Z', 1200],
    'closed a minute ago' => ['2026-12-01T07:59:00Z', -60],
    'no window' => [null, null],
]);

it('FS-01: when the channel works for some chats only, the others keep all their waits', function () {
    $faulty = ['one', 'x', 'y', 'z'];
    [$channel, $states] = playOutage(0, 800, ['one'], each: function (int $second, OutageChannel $channel) use ($faulty): void {
        if ($second === 0) {
            foreach (array_slice($faulty, 1) as $body) {
                secondChat($body);
            }
        }
        $channel->ownFault = array_fill_keys($faulty, DeliveryFailureReason::ChannelUnavailable);
        if ($second % 5 === 3 && $second < 780) {
            secondChat('ok '.$second); // "the channel is back", again and again
        }
    });

    $tries = array_values(array_filter($channel->tried, static fn (string $try): bool => str_ends_with($try, ' one')));

    // The six sends of FR-13 at their own times, and one more that the first signal brought.
    expect($tries)->toBe(['0 one', '1 one', '4 one', '6 one', '36 one', '156 one', '756 one'])
        ->and($states)->toBe(['one' => 'failed_final']);
});

it('FS-01: a try that the signal brought and that fails costs nothing: the reply still gets its last retry', function () {
    [$channel, $states] = playOutage(500, 800, ['one'], each: function (int $second): void {
        if ($second === 200) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
    });

    expect(array_slice($channel->tried, 4))->toBe(['156 one', '200 one', '756 one'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('EC-08: a reply whose window closed while it waited ends as "window expired" and is asked once', function () {
    [$channel, $states] = playOutage(180, 900, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->ownFault = ['one' => DeliveryFailureReason::WindowExpired];
    });

    expect(array_slice($channel->tried, 5))->toBe(['756 one'])
        ->and($states)->toBe(['one' => 'failed_final'])
        ->and($channel->arrived)->toBe([])
        ->and(DB::table('messages')->where('body', 'one')->value('delivery_error'))->toContain('window_expired');
});

it('FS-01, FR-16: our own pacing may refuse the reply that the signal woke: it goes as soon as the pacing allows it', function () {
    [$channel, $states] = playOutage(180, 800, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->paced = $second < 204 ? ['one'] : [];
        if ($second === 200) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
    });

    // Not at 756 s, its own next time.
    expect(array_slice($channel->tried, 5))->toBe(['200 one', '201 one', '202 one', '203 one', '204 one'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('Doc 05 FR-18: the channel asks for a longer wait in the try that the signal brought: that wait counts', function () {
    [$channel, $states] = playOutage(180, 1200, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->asksToWait = $second < 201 ? 900 : null;
        if ($second === 200) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
    });

    expect(array_slice($channel->tried, 5))->toBe(['200 one', '1100 one'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('FS-01, FR-16: a woken reply that our own pacing held back keeps its own next try when the channel is away again', function () {
    [$channel, $states] = playOutage(180, 760, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->paced = in_array($second, [200, 201], true) ? ['one'] : [];
        $channel->ownFault = $second >= 202 ? ['one' => DeliveryFailureReason::NetworkError] : [];
        if ($second === 200) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
    });

    // 202 s is the free try of the signal; the sixth and last counted one is at 756 s.
    expect(array_slice($channel->tried, 5))->toBe(['200 one', '201 one', '202 one', '756 one'])
        ->and($states)->toBe(['one' => 'failed_final']);
});

it('FS-01: the channel comes back while a send is failing: that reply is tried again too', function () {
    [$channel, $states] = playOutage(157, 800, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->during = static function (int $second): void {
            if ($second === 156) {
                app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
            }
        };
    });

    expect(array_slice($channel->tried, 4))->toBe(['156 one', '157 one'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('FS-01: the second outage is over with an answer too, not only the first', function () {
    [$channel, $states] = playOutage(0, 1500, ['one'], each: function (int $second, OutageChannel $channel): void {
        $away = $second < 150 || ($second >= 400 && $second < 600);
        $channel->during = static fn () => null;
        $channel->ownFault = $away ? ['one' => DeliveryFailureReason::NetworkError, 'two' => DeliveryFailureReason::NetworkError] : [];
        if ($second === 150 || $second === 610) {
            app(ChannelHealthTracker::class)->observeAnswer('fakechan', 'bot-1');
        }
        if ($second === 400) {
            secondChat('two');
        }
    });

    // "two" fails at 400, 401, 406, 436 and 556; its own next time would be 1156.
    expect($channel->tried)->toContain('150 one', '556 two', '610 two')
        ->and($channel->arrived)->toBe(['one', 'two'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('SS-04, FR-15: a worker that dies in a later try does not hold the chat again, and the skip is told once', function () {
    [, $states, $left] = playOutage(back: 5000, until: 700, replies: ['part 1', 'part 2'], parts: 2);
    expect($states['part 1'])->toBe('failed_retryable')->and($left)->toHaveCount(2)->and(laneSkipsTold())->toBe([1, 1]);
    $first = Message::query()->where('body', 'part 1')->sole();
    app(DeliveryStateMachine::class)->transition($first, DeliveryState::Sending, $first->delivery_error);
    Message::query()->whereKey($first->identifier())->update(['updated_at' => '2026-12-01T08:12:00Z']);

    $now = CarbonImmutable::parse('2026-12-01T08:14:00Z');
    app(SendingReconciler::class)->reconcile($now);
    app(LaneWorker::class)->processOnce($now->addSecond()); // one entry per round
    app(LaneWorker::class)->processOnce($now->addSeconds(2));

    expect($first->refresh()->delivery_state)->toBe('failed_final')
        ->and($first->delivery_error['reason'])->toBe('delivery_unknown')
        ->and(app(OutboundLanes::class)->entries($first->conversation_id))->toBe([])
        ->and(laneSkipsTold())->toBe([1, 1]);
});

it('SS-04: a try that is repeated under the same key keeps what the reply remembers of the outage', function () {
    playOutage(0, 0, []);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('fakechan', 'bot-1', 'chat-keyed', Customer::query()->firstOrFail()->identifier());
    $reply = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'one', 'fixture-key');
    $memory = ['lane_skipped_at' => '2026-12-01T08:10:01+00:00', 'woken_at' => '2026-12-01T08:03:20+00:00', 'channel_recoveries' => 1];
    app(DeliveryStateMachine::class)->transition($reply, DeliveryState::Sending, ['attempts' => 5, 'first_failed_at' => '2026-12-01T08:00:00+00:00'] + $memory);
    Message::query()->whereKey($reply->identifier())->update(['updated_at' => '2026-12-01T08:12:00Z']);

    app(SendingReconciler::class)->reconcile(CarbonImmutable::parse('2026-12-01T08:14:00Z'));

    expect($reply->refresh()->delivery_state)->toBe('failed_retryable')
        ->and($reply->delivery_error)->toMatchArray(['attempts' => 5, 'first_failed_at' => '2026-12-01T08:00:00+00:00'] + $memory);
});

it('FR-16: our own pacing holds a reply that has failed before only as long as the pacing lasts, not for a step', function () {
    [$channel, $states] = playOutage(10, 60, ['one'], each: function (int $second, OutageChannel $channel): void {
        $channel->paced = $second < 38 ? ['one'] : [];
    });

    expect($channel->tried)->toBe(['0 one', '1 one', '6 one', '36 one', '37 one', '38 one'])
        ->and($states)->toBe(['one' => 'sent']);
});

it('Doc 05 FR-18: the wait that the channel asks for is never cut short, also between two full seconds', function () {
    playOutage(0, 0, []);
    $channel = app(AdapterRegistry::class)->adapter('fakechan');
    assert($channel instanceof OutageChannel);
    busyChannel($channel, 1, 2);
    secondChat('one');
    $start = CarbonImmutable::parse('2026-12-01T08:00:00.900Z');

    foreach ([0, 1100, 1900, 2000] as $milliseconds) {
        $channel->second = $milliseconds;
        app(LaneWorker::class)->processOnce($start->addMilliseconds($milliseconds));
    }

    expect($channel->tried)->toBe(['0 one', '2000 one']);
});

it('FR-13: when the memory of the outages cannot be read, the reply is not sent, does not say "sending", and goes out later', function () {
    playOutage(0, 0, []);
    $channel = app(AdapterRegistry::class)->adapter('fakechan');
    assert($channel instanceof OutageChannel);
    secondChat('one');
    $reply = Message::query()->where('body', 'one')->firstOrFail();
    $start = CarbonImmutable::parse('2026-12-01T08:00:00Z');

    $away = Mockery::mock(RedisFactory::class);
    $away->shouldReceive('connection')->once()->andThrow(new RedisException('fixture: connection lost'));
    $worker = fn (RedisFactory $memory): LaneWorker => app()->makeWith(LaneWorker::class, [
        'health' => app()->makeWith(ChannelHealthTracker::class, ['redis' => $memory]),
    ]);

    expect(fn () => $worker($away)->processOnce($start))->toThrow(RedisException::class, 'fixture: connection lost')
        ->and($channel->tried)->toBe([])
        ->and($reply->refresh()->delivery_state)->toBe('queued');

    app(LaneWorker::class)->processOnce($start->addSecond());

    expect($channel->tried)->toBe(['0 one'])
        ->and($reply->refresh()->delivery_state)->toBe('sent');
});
