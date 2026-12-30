<?php

declare(strict_types=1);

use App\Domain\Ai\Chatbot\HandoffDecision;
use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Honesty\Disclosure;
use App\Domain\Ai\Honesty\FirstGreeting;
use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Domain\Ai\KillSwitch\SurfaceSwitchedOff;
use App\Domain\Ai\KillSwitch\SwitchScope;
use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Pipeline\NullRouteExecutor;
use App\Domain\Ai\Pipeline\RouteDispatcher;
use App\Domain\Ai\Pipeline\RouteExecutor;
use App\Domain\Ai\Providers\ProviderDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Rg\RgOverride;
use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Adapters\SplitsLongText;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneRepair;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Outbound\RetryOutbound;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\HandOverStoppedAnswer;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use App\Support\Events\ConsumerRegistry;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
 * Doc 09 FR-18 / AC-08, the last metres: an answer the assistant WROTE before Chatbot OFF and that
 * still waits in the sending line (a slow channel, a retry). It does not go out any more, and its
 * customer goes to a person. The FIXED texts of the assistant (the hand-over, gambling help, a
 * blocked topic, a language it does not speak) are nobody's generated answer: they always go out.
 */

/** A channel that cuts a text at "|", as Telegram cuts a long one. */
final class WaitingChannel extends FakeChannelAdapter implements SplitsLongText
{
    public function __construct()
    {
        parent::__construct(new Capabilities(
            maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false,
            supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none(),
        ));
    }

    public function splitText(string $text, string $language): array
    {
        return explode('|', $text);
    }

    /** @return list<string> */
    public function arrived(): array
    {
        return array_map(static fn ($sent): string => (string) $sent->payload->body, $this->sent);
    }
}

/** A provider that answers by task. */
final class WaitingDriver implements ProviderDriver
{
    public string $action = '{"action":"resolve","closing_text":"[FIXTURE] Glad it works."}';

    public float $rgRisk = 0.01;

    public int $asked = 0;

    /** @var (Closure(): void)|null what happens while it is asked (never for the classification) */
    public ?Closure $during = null;

    /** @var (Closure(): void)|null what happens while the hand-over's summary is written */
    public ?Closure $duringSummary = null;

    public function complete(array $payload): ProviderResponse
    {
        app(FixturesOnlyEgress::class)->assertAllowed($payload);
        $prompt = json_encode($payload['messages'], JSON_THROW_ON_ERROR);
        if (str_contains($prompt, 'You are a message classifier')) {
            return new ProviderResponse((string) json_encode(['intent' => 'technical', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => $this->rgRisk, 'confidence' => 0.9]), 10, 10);
        }
        if (str_contains($prompt, 'Decide the next chatbot action')) {
            $this->asked++;
            $this->during?->__invoke();

            return new ProviderResponse($this->action, 10, 10);
        }

        $this->duringSummary?->__invoke();

        return new ProviderResponse('One. Two. Three.', 10, 10);
    }

    public function stream(array $payload, callable $onDelta): ProviderResponse
    {
        return $this->complete($payload);
    }

    public function embeddings(array $payload): ProviderResponse
    {
        $this->asked++;
        $this->during?->__invoke();

        return new ProviderResponse('', 0, 0, [], [array_fill(0, 1024, 0.1)]);
    }
}

/** @return array{0: string, 1: Conversation, 2: WaitingChannel, 3: WaitingDriver} */
function waitingScene(): array
{
    $tenant = activateTenant(createTenant());
    $tenantId = bindTenant($tenant);
    Cache::flush();
    $channel = new WaitingChannel;
    app(AdapterRegistry::class)->register('fakechan', $channel, 'webchat-in', 'webchat-out');

    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('thresholds', 'default', ['chatbot_enabled' => true, 'rg_min' => 0.8, 'handoff_below' => 0.3, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], (string) Str::uuid7()), (string) Str::uuid7());

    $driver = new WaitingDriver;
    app(ProviderRegistry::class)->swap('fake-waiting', $driver);
    $hop = [['provider' => 'fake-waiting', 'model' => 'm']];
    config(['ai.default_routing.fast' => $hop, 'ai.default_routing.strong' => $hop, 'ai.default_routing.embeddings' => $hop]);

    return [$tenantId, anotherConversation($tenantId, 'waiting'), $channel, $driver];
}

function waitingFlip(bool $off, string $surface = 'chatbot', ?string $channel = null): void
{
    app(KillSwitches::class)->flip($surface, $channel, null, $off, null, (string) Str::uuid7());
}

function waitingEverythingOff(): void
{
    foreach (KillSwitches::SURFACES as $surface) {
        waitingFlip(true, $surface);
    }
}

function waitingText(Conversation $conversation, string $key, string $body): Message
{
    $tenantId = app(TenantContext::class)->tenantId();
    $message = app(ComposeOutbound::class)->compose($conversation, 'ai', null, 'text', $body, $key);
    bindTenant($tenantId); // the lane push ran inline and took the company with it

    return $message;
}

/** The customer's message is there; nobody has decided about it. */
function waitingCustomerMessage(string $tenantId, Conversation $conversation, string $body, string $language = 'en'): string
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert(['id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'direction' => 'in', 'author_type' => 'customer', 'author_id' => $conversation->customer_id, 'kind' => 'text', 'body' => $body, 'language' => $language]);

    return $id;
}

/** The customer writes; the real door decides, answers or hands over. */
function waitingCustomerWrites(string $tenantId, Conversation $conversation, string $body = '[FIXTURE] it works again', string $language = 'en'): string
{
    $id = waitingCustomerMessage($tenantId, $conversation, $body, $language);
    $eventId = (string) Str::uuid7();
    DB::table('events')->insert(['id' => $eventId, 'tenant_id' => $tenantId, 'name' => 'message.received', 'payload' => json_encode(['tenant_id' => $tenantId, 'message_id' => $id, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'kind' => 'text'])]);
    (new ClassifyInboundMessage($eventId))->handle(app(InboundClassification::class));
    bindTenant($tenantId);

    return $id;
}

/** The lane worker, second by second, until the lanes are empty or the time is over. */
function waitingLane(CarbonImmutable $from, int $seconds = 5): void
{
    for ($second = 0; $second <= $seconds; $second++) {
        app(LaneWorker::class)->processOnce($from->addSeconds($second));
    }
}

/** @return list<string> "state reason" of every reply to the customer, in the order they were written */
function waitingStates(Conversation $conversation): array
{
    return Message::query()->where('conversation_id', $conversation->identifier())->where('direction', 'out')->orderBy('id')->get()
        ->map(static fn (Message $m): string => trim($m->delivery_state.' '.($m->delivery_error['reason'] ?? '')))->all();
}

/** The key's id: the real decisions of a turn have one, a text composed here needs only the shape. */
const WAITING_ID = '018f6b2e-0000-7000-8000-00000000a0ff';

// ── FIRST: what must still go out ────────────────────────────────────────────

it('the FIXED texts wait in the line, EVERYTHING goes OFF: each of them still goes out, word for word, at once, on a retry, in parts, and after a lost line', function (): void {
    [, $conversation, $channel] = waitingScene();
    $now = CarbonImmutable::now('UTC');
    $gambling = app(RgOverride::class)->templateFor('en');
    $texts = ['handoff:' => '[FIXTURE] a person takes over|[FIXTURE] second part|[FIXTURE] third part', 'rg-override:' => $gambling, 'deflect:' => '[FIXTURE] no betting advice', 'unsupported:' => '[FIXTURE] only English'];
    foreach ($texts as $key => $text) {
        waitingText($conversation, $key.WAITING_ID, $text);
    }
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError)));
    app(LaneWorker::class)->processOnce($now);
    expect(waitingStates($conversation)[0])->toBe('failed_retryable network_error');

    waitingEverythingOff();
    app(OutboundLanes::class)->remove($conversation->identifier(), (string) app(OutboundLanes::class)->peekHead($conversation->identifier()));
    foreach (app(OutboundLanes::class)->entries($conversation->identifier()) as $entry) {
        app(OutboundLanes::class)->remove($conversation->identifier(), $entry);
    }
    app(LaneRepair::class)->repair($now->addMinutes(3));
    waitingLane($now->addMinutes(3), 12);

    expect(array_slice($channel->arrived(), 1))->toBe(['[FIXTURE] a person takes over', '[FIXTURE] second part', '[FIXTURE] third part', $gambling, '[FIXTURE] no betting advice', '[FIXTURE] only English'])
        ->and(DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->distinct()->pluck('delivery_state')->all())->toBe(['sent']);
});

it('EVERYTHING is OFF and the customer writes: the hand-over text arrives; about gambling: the help text arrives, byte for byte — one ticket each', function (string $what): void {
    [$tenantId, $conversation, $channel, $driver] = waitingScene();
    waitingEverythingOff();
    $driver->rgRisk = $what === 'gambling' ? 0.95 : 0.01;
    waitingCustomerWrites($tenantId, $conversation, $what === 'gambling' ? '[FIXTURE] I cannot stop playing and I lost everything' : '[FIXTURE] hello');
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived())->toHaveCount(1)
        ->and($what === 'gambling' ? $channel->arrived()[0] === app(RgOverride::class)->templateFor('en') : str_contains($channel->arrived()[0], mb_substr((string) __('ai.handoff.template', [], 'en'), 0, 20)))->toBeTrue()
        ->and(DB::table('tickets')->where('conversation_id', $conversation->identifier())->count())->toBe(1);
})->with(['an ordinary message', 'gambling']);

// ── The waiting ANSWER does not go out ───────────────────────────────────────

/** What the assistant's own consumers do with the newest event of this name, as the relay would hand it to them. */
function waitingRelay(string $event): void
{
    $tenantId = app(TenantContext::class)->tenantId();
    $id = relayOutboxRow($event);
    foreach (ConsumerRegistry::consumersFor($event) as $class) {
        if (str_starts_with($class, 'App\\Jobs\\Ai\\')) {
            app()->call([new $class($id), 'handle']);
        }
    }
    bindTenant($tenantId);
}

function waitingTickets(Conversation $conversation): int
{
    return DB::table('tickets')->where('conversation_id', $conversation->identifier())->count();
}

function waitingHandoverText(): string
{
    return mb_substr((string) __('ai.handoff.template', [], 'en'), 0, 20);
}

it('an answer that waits for its first send is not sent after Chatbot OFF, and the line goes on behind it', function (string $key): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    waitingText($conversation, $key.WAITING_ID, '[FIXTURE] a generated answer');
    $byAPerson = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', '[FIXTURE] by a person');
    bindTenant($tenantId);
    waitingFlip(true);
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived())->toBe(['[FIXTURE] by a person'])
        ->and(waitingStates($conversation))->toBe(['canceled ai_switched_off', 'sent'])
        ->and(json_decode((string) DB::table('outbox')->where('name', 'message.canceled')->value('payload'), true)['reason'])->toBe('ai_switched_off')
        ->and($byAPerson->refresh()->delivery_state)->toBe('sent');
})->with(['answer:', 'resolve:']);

it('an answer between two tries is stopped at once, not at its next try ten minutes later', function (): void {
    [, $conversation, $channel] = waitingScene();
    waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
    $now = CarbonImmutable::now('UTC');
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, 500)));
    app(LaneWorker::class)->processOnce($now);
    waitingFlip(true);
    app(LaneWorker::class)->processOnce($now->addSeconds(1));

    expect(waitingStates($conversation))->toBe(['failed_final ai_switched_off'])
        ->and($channel->arrived())->toHaveCount(1) // the first try, which the channel refused
        ->and(app(OutboundLanes::class)->entries($conversation->identifier()))->toBe([]);
});

it('a long answer that is half out: the rest stays back, all of it, and nothing waits behind it', function (bool $tried): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] part 1|[FIXTURE] part 2|[FIXTURE] part 3');
    app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', '[FIXTURE] by a person');
    bindTenant($tenantId);
    $now = CarbonImmutable::now('UTC');
    app(LaneWorker::class)->processOnce($now);
    if ($tried) {
        $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, 500)));
        app(LaneWorker::class)->processOnce($now);
    }
    waitingFlip(true);
    waitingLane($now->addSeconds(1));

    expect($channel->arrived())->toBe($tried ? ['[FIXTURE] part 1', '[FIXTURE] part 2', '[FIXTURE] by a person'] : ['[FIXTURE] part 1', '[FIXTURE] by a person'])
        ->and(waitingStates($conversation))->toBe(['sent', ...($tried ? ['failed_final ai_switched_off', 'queued'] : ['canceled ai_switched_off', 'canceled']), 'sent'])
        ->and(DB::table('outbox')->where('name', 'conversation.lane_skipped')->count())->toBe(0)
        ->and(app(OutboundLanes::class)->entries($conversation->identifier()))->toBe([]);
    if ($tried) {
        // ON again, and somebody presses "Send again": the text goes on where it stopped, without a hole.
        waitingFlip(false);
        app(RetryOutbound::class)->retry($conversation, Message::query()->where('delivery_state', 'failed_final')->sole(), ticketActor(['tickets.reply']));
        bindTenant($tenantId);
        waitingLane($now->addSeconds(1));
        expect(array_slice($channel->arrived(), -2))->toBe(['[FIXTURE] part 2', '[FIXTURE] part 3']);
    }
})->with(['part 2 never tried' => false, 'part 2 tried once' => true]);

it('an answer that lost its place in the line comes back into it and is stopped there (LaneRepair)', function (): void {
    [, $conversation, $channel] = waitingScene();
    $message = waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
    app(OutboundLanes::class)->remove($conversation->identifier(), $message->identifier());
    waitingFlip(true);
    $later = CarbonImmutable::now('UTC')->addMinutes(3);
    expect(app(LaneRepair::class)->repair($later))->toBe(1);
    waitingLane($later);

    expect($channel->arrived())->toBe([])->and(waitingStates($conversation))->toBe(['canceled ai_switched_off']);
});

it('"Send again" on a failed answer does not go round the switch', function (): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    $message = waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent)));
    waitingLane(CarbonImmutable::now('UTC'), 0);
    expect($message->refresh()->delivery_state)->toBe('failed_final');
    waitingFlip(true);
    app(RetryOutbound::class)->retry($conversation, $message, ticketActor(['tickets.reply']));
    bindTenant($tenantId);
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived())->toHaveCount(1)->and($message->refresh()->delivery_state)->toBe('canceled');
});

it('a switch that is not about this chat, or not about the chatbot, stops nothing here; OFF and ON again before the send neither', function (): void {
    [, $conversation, $channel] = waitingScene();
    waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
    waitingFlip(true, 'copilot');
    waitingFlip(true, 'supervisor');
    waitingFlip(true, 'chatbot', 'telegram');
    waitingFlip(true);
    waitingFlip(false);
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived())->toBe(['[FIXTURE] a generated answer']);
});

// ── … and its customer is not forgotten ──────────────────────────────────────

/** A real turn: the customer wrote, the assistant answered, the answer waits, Chatbot OFF, the line looked at it. */
function waitingStoppedTurn(string $tenantId, Conversation $conversation, bool $relay = true): string
{
    $messageId = waitingCustomerWrites($tenantId, $conversation);
    expect(waitingStates($conversation))->toBe(['queued']);
    waitingFlip(true);
    waitingLane(CarbonImmutable::now('UTC'));
    expect(waitingStates($conversation))->toBe(['canceled ai_switched_off']);
    if ($relay) {
        waitingRelay('message.canceled');
    }

    return $messageId;
}

it('the customer whose answer was stopped is handed over: the hand-over text ONCE, one ticket — a second event changes nothing', function (): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    $messageId = waitingStoppedTurn($tenantId, $conversation);
    waitingRelay('message.canceled');
    waitingLane(CarbonImmutable::now('UTC'));

    $decision = DB::table('ai_decisions')->where('message_id', $messageId)->where('task', 'classify_message')->value('id');
    expect($channel->arrived())->toHaveCount(1)
        ->and($channel->arrived()[0])->toContain(waitingHandoverText())
        ->and(waitingTickets($conversation))->toBe(1)
        ->and(DB::table('tickets')->where('conversation_id', $conversation->identifier())->value('idempotency_key'))->toBe('handoff:'.$decision);

    // Also when that ticket is done by now: the event is an old one.
    $ticket = Ticket::query()->where('conversation_id', $conversation->identifier())->sole();
    foreach ([TicketStatus::Open, TicketStatus::Resolved] as $status) {
        app(TicketTransitionService::class)->transition($ticket->refresh(), $status, TransitionContext::system());
    }
    bindTenant($tenantId);
    waitingRelay('message.canceled');
    expect(waitingTickets($conversation))->toBe(1);
});

it('the every-minute sweep looks at the same message, before the hand-over or after it, also for a customer who came back: ONE open ticket, ONE hand-over text', function (bool $sweepFirst, bool $cameBack): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    try {
        $old = null;
        if ($cameBack) {
            $old = inboxTicketRow($tenantId, $conversation, 'resolved')[0]->identifier();
        }
        $messageId = waitingStoppedTurn($tenantId, $conversation, relay: false);
        commitFixtures();
        $platform = DB::connection('pgsql_platform');
        $platform->update("UPDATE messages SET created_at = created_at - interval '5 minutes' WHERE conversation_id = ?", [$conversation->identifier()]);
        $platform->update('UPDATE conversations SET last_customer_message_at = (SELECT created_at FROM messages WHERE id = ?) WHERE id = ?', [$messageId, $conversation->identifier()]);
        if ($old !== null) {
            $platform->update("UPDATE tickets SET resolved_at = now() - interval '1 day', last_status_changed_at = now() - interval '1 day' WHERE id = ?", [$old]);
        }
        $sweep = function () use ($tenantId): void {
            Cache::flush();   // no rest: it really looks again
            asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep'));
            bindTenant($tenantId);
        };
        foreach ($sweepFirst ? [$sweep, 'event', $sweep, 'event'] : ['event', $sweep, 'event', $sweep] as $step) {
            $step === 'event' ? waitingRelay('message.canceled') : $step();
        }
        waitingLane(CarbonImmutable::now('UTC'));

        $open = DB::table('tickets')->where('conversation_id', $conversation->identifier())->whereNotIn('status', ['resolved', 'closed', 'spam'])->count();
        expect($open)->toBe(1)
            ->and(waitingTickets($conversation))->toBe($cameBack ? 2 : 1)
            ->and($channel->arrived())->toHaveCount(1)
            ->and($channel->arrived()[0])->toContain(waitingHandoverText());
    } finally {
        if (DB::connection('pgsql')->transactionLevel() > 0) {
            DB::connection('pgsql')->rollBack();
        }
        cleanupTenants([$tenantId]);
    }
})->with(['the sweep first' => [true], 'the event first' => [false]])->with(['a new customer' => [false], 'a customer who came back' => [true]]);

it('N-08: the hand-over text is then the FIRST words of the assistant, so it carries the AI disclosure', function (): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    waitingStoppedTurn($tenantId, $conversation);
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived()[0])->toStartWith(app(Disclosure::class)->greeting('en'));
});

it('N-08: the disclosure is said again when the first words never arrived, or will be stopped; once they are out it is not repeated', function (): void {
    [, $conversation, $channel] = waitingScene();
    $first = fn (): bool => str_starts_with(app(FirstGreeting::class)->prefixIfFirst($conversation->identifier(), 'en', '[FIXTURE] text'), app(Disclosure::class)->greeting('en'));
    $now = CarbonImmutable::now('UTC');

    waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] part 1|[FIXTURE] part 2');
    expect($first())->toBeFalse('it waits and will go out');
    waitingFlip(true);
    expect($first())->toBeTrue('it waits and will be stopped');
    waitingLane($now);
    expect(waitingStates($conversation))->toBe(['canceled ai_switched_off', 'canceled'])->and($first())->toBeTrue('it was stopped');
    waitingFlip(false);

    waitingText($conversation, 'answer:018f6b2e-0000-7000-8000-00000000a0f1', '[FIXTURE] blocked|[FIXTURE] part 2, which waits behind it');
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::BlockedByUser)));
    waitingLane($now, 0);
    expect($first())->toBeTrue('part 1, with the greeting, failed for good');

    waitingText($conversation, 'answer:018f6b2e-0000-7000-8000-00000000a0f2', '[FIXTURE] arrived');
    waitingLane($now->addMinutes(11), 2); // the line goes on after ten minutes
    waitingFlip(true);
    expect($first())->toBeFalse('the customer has read it');
});

it('N-08: a fixed text that was written behind the waiting first answer, before the OFF, still brings the disclosure', function (string $says, string $language, string $first): void {
    [$tenantId, $conversation, $channel, $driver] = waitingScene();
    waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
    $driver->action = '{"action":"handoff","reason":"customer_request"}';
    waitingCustomerWrites($tenantId, $conversation, $says, $language);
    expect(waitingStates($conversation))->toBe(['queued', 'queued']);
    waitingFlip(true);
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived()[0])->toStartWith(app(Disclosure::class)->greeting('en'))->toContain(mb_substr((string) __($first, [], 'en'), 0, 20));
})->with([
    'the hand-over' => ['[FIXTURE] I want a person', 'en', 'ai.handoff.template'],
    'a blocked topic' => ['[FIXTURE] what should I bet on?', 'en', 'ai.deflection.template'],
    'a language it does not speak' => ['[FIXTURE] bonjour', 'fr', 'ai.unsupported_language.template'],
]);

it('N-08/N-10: the gambling-help text goes out word for word and is no disclosure: the next words of the assistant bring it', function (string $text): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    waitingText($conversation, 'rg-override:'.WAITING_ID, $text === 'approved' ? app(RgOverride::class)->templateFor('en') : '[FIXTURE] help 1|[FIXTURE] help 2');
    waitingCustomerWrites($tenantId, $conversation); // that ticket is done; an ordinary question
    waitingLane(CarbonImmutable::now('UTC'));
    $arrived = $channel->arrived();

    expect(array_slice($arrived, 0, -1))->toBe($text === 'approved' ? [app(RgOverride::class)->templateFor('en')] : ['[FIXTURE] help 1', '[FIXTURE] help 2'])
        ->and(end($arrived))->toBe(app(Disclosure::class)->greeting('en')."\n\n[FIXTURE] Glad it works.")
        ->and(app(FirstGreeting::class)->prefixIfFirst($conversation->identifier(), 'en', '[FIXTURE] next'))->toBe('[FIXTURE] next', 'said once, not again');
})->with(['approved', 'in parts']);

it('a long answer of which part 1 is out, or one that was tried: the customer is handed over as well', function (): void {
    [$tenantId, $conversation, $channel, $driver] = waitingScene();
    $driver->action = '{"action":"resolve","closing_text":"[FIXTURE] part 1|[FIXTURE] part 2"}';
    waitingCustomerWrites($tenantId, $conversation);
    $now = CarbonImmutable::now('UTC');
    app(LaneWorker::class)->processOnce($now);
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, 500)));
    app(LaneWorker::class)->processOnce($now);
    waitingFlip(true);
    waitingLane($now->addSeconds(1));
    waitingRelay('message.failed');

    expect(waitingStates($conversation))->toBe(['sent', 'failed_final ai_switched_off', 'queued'])->and(waitingTickets($conversation))->toBe(1);
});

it('somebody is there already: a person answered (here or on the phone), or the chat has an open ticket — nothing is sent and no ticket is made', function (string $who): void {
    [$tenantId, $conversation] = waitingScene();
    $messageId = waitingStoppedTurn($tenantId, $conversation, relay: false);
    match ($who) {
        'an agent' => app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', '[FIXTURE] I am here'),
        'the phone' => DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'direction' => 'in', 'author_type' => 'agent', 'kind' => 'text', 'body' => '[FIXTURE] typed on the phone']),
        'a ticket' => app(HandoffDecision::class)->handoff('low_confidence', (string) Str::uuid7(), $conversation, $messageId, 'en', []),
    };
    bindTenant($tenantId);
    $before = [waitingTickets($conversation), count(waitingStates($conversation))];
    waitingRelay('message.canceled');

    expect([waitingTickets($conversation), count(waitingStates($conversation))])->toBe($before);
})->with(['an agent', 'the phone', 'a ticket']);

it('N-10/N-11: gambling help at the same moment wins — its own text and ticket, no second one, whoever comes first', function (bool $eventFirst): void {
    [$tenantId, $conversation, $channel, $driver] = waitingScene();
    waitingStoppedTurn($tenantId, $conversation, relay: false);
    $driver->rgRisk = 0.95;
    if ($eventFirst) {
        $id = waitingCustomerMessage($tenantId, $conversation, '[FIXTURE] I cannot stop playing');
        $looks = (new HandOverStoppedAnswer(relayOutboxRow('message.canceled')))->withFakeQueueInteractions();
        app()->call([$looks, 'handle']);
        $looks->assertReleased(10);
        expect(waitingTickets($conversation))->toBe(0);
        app(InboundClassification::class)->classify($id);
        bindTenant($tenantId);
    } else {
        waitingCustomerWrites($tenantId, $conversation, '[FIXTURE] I cannot stop playing');
    }
    waitingRelay('message.canceled');
    waitingLane(CarbonImmutable::now('UTC'));

    expect($channel->arrived())->toBe([app(RgOverride::class)->templateFor('en')])
        ->and(DB::table('tickets')->where('conversation_id', $conversation->identifier())->pluck('idempotency_key')->map(static fn ($key): string => mb_substr((string) $key, 0, 3))->all())->toBe(['rg:']);
})->with(['the sentence is decided first' => false, 'the stopped answer is looked at first' => true]);

it('N-11: gambling help that is decided and has no ticket YET keeps its place', function (): void {
    [$tenantId, $conversation, , $driver] = waitingScene();
    waitingStoppedTurn($tenantId, $conversation, relay: false);
    $driver->rgRisk = 0.95;
    app()->bind(RouteExecutor::class, NullRouteExecutor::class); // its worker stops right after the decision
    waitingCustomerWrites($tenantId, $conversation, '[FIXTURE] I cannot stop playing');
    app()->bind(RouteExecutor::class, RouteDispatcher::class);
    waitingRelay('message.canceled');

    expect(DB::table('ai_decisions')->where('conversation_id', $conversation->identifier())->where('action', 'rg_override')->count())->toBe(1)
        ->and(waitingTickets($conversation))->toBe(0);
});

it('the row of the decision can be late or lost: a young message waits for it (it can be about gambling), an older one is handed over without it', function (string $ago, int $tickets): void {
    [$tenantId, $conversation] = waitingScene();
    commitFixtures(); // the time of a message is the database's own; only the platform can set it
    bindTenant($tenantId);
    try {
        // The last message before the answer is one that nobody has decided about, and the answer names an unknown decision.
        $id = waitingCustomerMessage($tenantId, $conversation, '[FIXTURE] I cannot stop playing');
        asPlatformWorker(fn () => DB::connection('pgsql_platform')->update('UPDATE messages SET created_at = clock_timestamp() - CAST(? AS interval) WHERE id = ?', [$ago, $id]));
        bindTenant($tenantId);
        waitingText($conversation, 'answer:'.WAITING_ID, '[FIXTURE] a generated answer');
        waitingFlip(true);
        waitingLane(CarbonImmutable::now('UTC'));
        $job = (new HandOverStoppedAnswer(relayOutboxRow('message.canceled')))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        expect(waitingTickets($conversation))->toBe($tickets)->and($job->job->isReleased())->toBe($tickets === 0);
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['young' => ['5 seconds', 0], 'two minutes old' => ['2 minutes', 1]]);

it('N-11: the sentence about gambling comes while the summary is written: no ticket is made that would take its place', function (): void {
    [$tenantId, $conversation, , $driver] = waitingScene();
    waitingStoppedTurn($tenantId, $conversation, relay: false);
    $driver->duringSummary = fn () => waitingCustomerMessage($tenantId, $conversation, '[FIXTURE] I cannot stop playing');
    $job = (new HandOverStoppedAnswer(relayOutboxRow('message.canceled')))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(10);

    expect(waitingTickets($conversation))->toBe(0)->and(waitingStates($conversation))->toBe(['canceled ai_switched_off']);
});

it('an answer that failed for another reason hands nobody over', function (): void {
    [$tenantId, $conversation, $channel] = waitingScene();
    waitingCustomerWrites($tenantId, $conversation);
    $channel->scriptResult(SendResult::failed(new AdapterError(DeliveryFailureReason::BlockedByUser)));
    waitingLane(CarbonImmutable::now('UTC'));
    waitingRelay('message.failed');

    expect(waitingStates($conversation))->toBe(['failed_final blocked_by_user'])->and(waitingTickets($conversation))->toBe(0);
});

it('a hand-over that cannot be done is said out loud, with the message and no word of the customer', function (): void {
    [$tenantId] = waitingScene();
    $log = Log::spy();
    $job = new HandOverStoppedAnswer(WAITING_ID);
    $job->failed(new RuntimeException('[FIXTURE] what the customer wrote'));

    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $line, array $facts): bool => $line === 'ai.handoff.not_carried_out'
        && $facts['tenant_id'] === $tenantId && $facts['event_id'] === WAITING_ID && ! str_contains((string) json_encode($facts), 'customer wrote'));
});

// ── Every provider of the chain is a new question ────────────────────────────

it('OFF comes while the first provider fails: the second one is not asked', function (string $call): void {
    [, $conversation, , $driver] = waitingScene();
    $second = new WaitingDriver;
    app(ProviderRegistry::class)->swap('fake-second', $second);
    $chain = [['provider' => 'fake-waiting', 'model' => 'm'], ['provider' => 'fake-second', 'model' => 'm']];
    config(['ai.default_routing.strong' => $chain, 'ai.default_routing.fast' => $chain, 'ai.default_routing.embeddings' => $chain]);
    $off = false;
    $driver->during = function () use (&$off): void {
        if ($off) {
            waitingFlip(true);
        }
        throw new RuntimeException('[FIXTURE] the provider did not answer');
    };
    $orchestrator = app(AiOrchestrator::class);
    $scope = SwitchScope::conversation('chatbot', $conversation);
    $messages = [['role' => 'system', 'content' => 'Decide the next chatbot action'], ['role' => 'user', 'content' => '[FIXTURE] hello']];
    $ask = fn () => match ($call) {
        'answer' => $orchestrator->execute('chatbot_turn', $messages, $scope),
        'stream' => $orchestrator->executeStreaming('chatbot_turn', $messages, static fn (string $delta) => null, $scope),
        'embeddings' => $orchestrator->executeEmbeddings(['[FIXTURE] hello'], $scope),
    };

    $ask();
    expect($second->asked)->toBe(1, 'ON: the chain goes on, as before');
    $off = true;
    expect($ask)->toThrow(SurfaceSwitchedOff::class);
    expect($second->asked)->toBe(1);
})->with(['answer', 'stream', 'embeddings']);
