<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Outbound\ChannelHealthTracker;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\IllegalDeliveryTransition;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| FR-15 — the order holds also when two workers walk one lane (Doc 04)
|--------------------------------------------------------------------------
|
| `lanes:work` allows one worker per tenant. This is the line behind that one: a worker takes
| out of the lane the entry it decided on, never whatever is in front by then. Each worker is
| a fiber, and the test says at which point it waits for the other one.
|
*/

final class TwoLaneWorkers
{
    /** @var list<string> what the customer got, in order */
    public array $arrived = [];

    private ?string $running = null;

    /** @var array<string, Closure(string): bool> */
    private array $waitsAt = [];

    /** @var array<string, Fiber<mixed, mixed, mixed, mixed>> */
    private array $workers = [];

    public function reached(string $point): void
    {
        if (Fiber::getCurrent() === null || $this->running === null) {
            return;
        }
        $name = $this->running;
        if (($this->waitsAt[$name] ?? null)?->__invoke($point) === true) {
            unset($this->waitsAt[$name]);
            Fiber::suspend();
            $this->running = $name;
        }
    }

    /** Start this worker, or let it go on, until this point (or until its cycles are done). */
    public function run(string $name, ?Closure $until, CarbonImmutable $now, int $cycles = 1): void
    {
        $this->running = $name;
        if ($until !== null) {
            $this->waitsAt[$name] = $until;
        }
        if (isset($this->workers[$name])) {
            $this->workers[$name]->resume();
        } else {
            $worker = app(LaneWorker::class);
            $this->workers[$name] = new Fiber(static function () use ($worker, $cycles, $now): void {
                for ($i = 0; $i < $cycles; $i++) {
                    $worker->processOnce($now);
                }
            });
            $this->workers[$name]->start();
        }
        $this->running = null;
    }
}

/** @return array{TwoLaneWorkers, Conversation, list<Message>} a conversation with m1, m2, … waiting in its lane */
function twoLaneWorkersScene(int $replies): array
{
    $tenant = createTenant();
    bindTenant($tenant);
    $two = new TwoLaneWorkers;
    $adapter = new class($two) extends FakeChannelAdapter
    {
        public function __construct(private readonly TwoLaneWorkers $two)
        {
            parent::__construct(new Capabilities(
                maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false,
                supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none(),
            ));
        }

        public function send(OutboundMessage $message): SendResult
        {
            $this->two->reached('sending '.$message->payload->body);
            $this->two->arrived[] = (string) $message->payload->body;

            return SendResult::sent('fake-out-'.count($this->two->arrived));
        }
    };
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');

    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_lane', 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('fakechan', 'bot-1', 'chat-two-workers', $customer->identifier());
    $messages = [];
    for ($i = 1; $i <= $replies; $i++) {
        $messages[] = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'm'.$i);
        bindTenant($tenant); // the sync job of compose clears it
    }
    Message::retrieved(static fn (Message $message) => $two->reached("read {$message->body} {$message->delivery_state}"));
    Event::listen(static fn (TransactionCommitted $event) => $two->reached('committed'));

    return [$two, $conversation, $messages];
}

test('FR-15: a worker that is late to take out a sent reply takes out that one, not the next: 1, 2, 3, 4', function () {
    [$two, $conversation, $messages] = twoLaneWorkersScene(4);
    $now = CarbonImmutable::now('UTC');
    $commits = 0;

    // A has written m1 as sent and has not taken it out yet; B reads it as sent and will take it out too.
    $two->run('A', static function (string $point) use (&$commits): bool {
        return $point === 'committed' && ++$commits === 2;
    }, $now, cycles: 2);
    $two->run('B', static fn (string $point): bool => $point === 'read m1 sent', $now, cycles: 2);
    // A takes m1 out and is on its way with m2; now B takes out what it decided on, and does its next cycle.
    $two->run('A', static fn (string $point): bool => $point === 'sending m2', $now);
    $two->run('B', null, $now);
    $two->run('A', null, $now);

    for ($i = 0; $i < 4; $i++) {
        app(LaneWorker::class)->processOnce($now);
    }

    expect($two->arrived)->toBe(['m1', 'm2', 'm3', 'm4'])
        ->and(app(OutboundLanes::class)->entries($conversation->identifier()))->toBe([])
        ->and(app(OutboundLanes::class)->activeLanes())->toBe([])
        ->and(array_map(static fn (Message $m): string => (string) $m->refresh()->delivery_state, $messages))->toBe(['sent', 'sent', 'sent', 'sent']);
});

test('FR-15: two workers that skip the same stuck reply move that one to the tail, and the rest keeps its order', function () {
    [$two, $conversation, [$stuck, $second, $third]] = twoLaneWorkersScene(3);
    $now = CarbonImmutable::now('UTC');
    app(MessageRepository::class)->updateDeliveryState($stuck, 'failed_retryable', [
        'reason' => 'network_error', 'attempts' => 4,
        'first_failed_at' => $now->subMinutes(11)->toIso8601String(),
        'next_attempt_at' => $now->addMinutes(5)->toIso8601String(),
    ]);

    $two->run('B', static fn (string $point): bool => $point === 'read m1 failed_retryable', $now);
    $two->run('A', null, $now);
    $two->run('B', null, $now);

    expect(app(OutboundLanes::class)->entries($conversation->identifier()))
        ->toBe([$second->identifier(), $third->identifier(), $stuck->identifier()])
        ->and(DB::table('outbox')->where('name', 'conversation.lane_skipped')->count())->toBe(1);

    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);
    expect($two->arrived)->toBe(['m2', 'm3']);
});

test('T-03: two workers read the same waiting reply: it is sent once, the slower one ends, and the lane goes on', function () {
    [$two, $conversation] = twoLaneWorkersScene(2);
    $now = CarbonImmutable::now('UTC');

    $two->run('A', static fn (string $point): bool => $point === 'read m1 queued', $now);
    $two->run('B', null, $now);
    expect(fn () => $two->run('A', null, $now))->toThrow(IllegalDeliveryTransition::class);

    app(LaneWorker::class)->processOnce($now);
    app(LaneWorker::class)->processOnce($now);
    expect($two->arrived)->toBe(['m1', 'm2'])
        ->and(app(OutboundLanes::class)->entries($conversation->identifier()))->toBe([]);
});

test('an entry that is gone already is no error, and nothing else leaves the lane or comes back', function () {
    [, $conversation, [$first, $second]] = twoLaneWorkersScene(2);
    $lanes = app(OutboundLanes::class);
    $id = $conversation->identifier();

    $lanes->remove($id, $first->identifier());
    $lanes->remove($id, $first->identifier());
    $lanes->moveToTail($id, $first->identifier());
    expect($lanes->entries($id))->toBe([$second->identifier()])->and($lanes->activeLanes())->toBe([$id]);

    $lanes->remove($id, $second->identifier());
    expect($lanes->entries($id))->toBe([])->and($lanes->activeLanes())->toBe([]);
});

test('FR-15: a later part in front of its stuck earlier part goes to the tail, not the stuck part', function () {
    [$two, $conversation, [$stuck, $later, $next]] = twoLaneWorkersScene(3);
    $now = CarbonImmutable::now('UTC');
    $lanes = app(OutboundLanes::class);
    foreach ([[$stuck, 1], [$later, 2]] as [$part, $index]) {
        DB::table('messages')->where('id', $part->identifier())->update(['channel_meta' => json_encode(['split' => ['id' => 'fixture-split', 'index' => $index, 'total' => 2]])]);
    }
    app(MessageRepository::class)->updateDeliveryState($stuck, 'failed_retryable', [
        'reason' => 'network_error', 'attempts' => 4,
        'first_failed_at' => $now->subMinutes(11)->toIso8601String(),
        'next_attempt_at' => $now->addMinutes(5)->toIso8601String(),
    ]);
    $lanes->moveToTail($conversation->identifier(), $stuck->identifier()); // later, next, stuck

    app(LaneWorker::class)->processOnce($now);
    expect($lanes->entries($conversation->identifier()))->toBe([$next->identifier(), $stuck->identifier(), $later->identifier()]);

    app(LaneWorker::class)->processOnce($now);
    expect($two->arrived)->toBe(['m3']);
});

test('FS-01, FR-15: a skipped reply that goes out when the channel is back is taken out by its id, by the one who sent it', function () {
    [$two, $conversation, [$stuck, $second, $third]] = twoLaneWorkersScene(3);
    $now = CarbonImmutable::now('UTC');
    $lanes = app(OutboundLanes::class);
    $health = app(ChannelHealthTracker::class);
    app(MessageRepository::class)->updateDeliveryState($stuck, 'failed_retryable', [
        'reason' => 'network_error', 'attempts' => 5, 'channel_recoveries' => 0,
        'first_failed_at' => $now->subMinutes(11)->toIso8601String(),
        'next_attempt_at' => $now->addMinutes(5)->toIso8601String(),
    ]);
    foreach (range(1, 3) as $ignored) {
        $health->observeFailure('fakechan', 'bot-1', DeliveryFailureReason::NetworkError);
    }

    // B has read the stuck reply and is slow. A skips it, sends the next one, and that brings the channel back.
    $two->run('B', static fn (string $point): bool => $point === 'read m1 failed_retryable', $now);
    $two->run('A', static fn (string $point): bool => $point === 'sending m1', $now, cycles: 4);
    expect($two->arrived)->toBe(['m2', 'm3'])
        ->and($lanes->entries($conversation->identifier()))->toBe([$stuck->identifier()]);

    $tenantId = app(TenantContext::class)->tenantId();

    // While A sends it, a newer reply arrives and B goes on with what it read: B may not send it again.
    $newer = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'm4');
    bindTenant($tenantId);
    expect(fn () => $two->run('B', null, $now))->toThrow(IllegalDeliveryTransition::class);
    bindTenant($tenantId);
    $two->run('A', null, $now);

    expect($two->arrived)->toBe(['m2', 'm3', 'm1'])
        ->and($lanes->entries($conversation->identifier()))->toBe([$newer->identifier()]);
    app(LaneWorker::class)->processOnce($now);
    expect($two->arrived)->toBe(['m2', 'm3', 'm1', 'm4'])
        ->and($lanes->entries($conversation->identifier()))->toBe([])
        ->and(DB::table('outbox')->where('name', 'conversation.lane_skipped')->count())->toBe(1);
});
