<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Copilot\ComposerActions;
use App\Domain\Ai\Copilot\CopilotStreamRelay;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Providers\ProviderDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Ai\Supervisor\DailyDigest;
use App\Domain\Ai\Supervisor\QaPrescore;
use App\Domain\Ai\Supervisor\SentimentWatch;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\CopilotPanelRefresh;
use App\Jobs\Ai\CopilotTaskJob;
use App\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Kb/KbSceneHelpers.php';

/*
 * Doc 09 FR-18 / AC-08: "each scope combination silences exactly its blast radius".
 * KillSwitchTest proves the QUESTION (isOff). This file proves that the WORK asks it: the real
 * task of every surface runs, under every switch, for conversations on two bots and on another
 * channel — silent where told, at work everywhere else.
 */

/** A provider that answers by task, and can do something WHILE it answers (a switch flipped in mid-answer). */
final class SwitchLookDriver implements ProviderDriver
{
    /** @var list<string> the kinds of answer it gave */
    public array $asked = [];

    public ?Closure $during = null;

    public float $rgRisk = 0.01;

    public bool $broken = false;

    public function complete(array $payload): ProviderResponse
    {
        app(FixturesOnlyEgress::class)->assertAllowed($payload);
        $system = json_encode($payload['messages'], JSON_THROW_ON_ERROR);
        [$kind, $content] = match (true) {
            str_contains($system, 'You are a message classifier') => ['classify', ['intent' => 'technical', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => $this->rgRisk, 'confidence' => 0.9]],
            str_contains($system, 'Decide the next chatbot action') => ['chatbot', ['action' => 'resolve', 'closing_text' => 'Glad it works.']],
            str_contains($system, 'Draft a reply the human support AGENT') => ['draft', ['text' => 'A drafted reply.', 'citations' => [], 'confidence' => 0.9]],
            str_contains($system, 'pre-scoring a RESOLVED') => ['qa', ['score' => 80, 'criteria' => [], 'flags' => []]],
            default => ['text', 'One. Two. Three.'],
        };
        $this->asked[] = $kind;
        if ($this->during !== null && $kind !== 'classify') {
            ($this->during)();
        }
        if ($this->broken && $kind !== 'classify') {
            throw new RuntimeException('[FIXTURE] the provider did not answer');
        }

        return new ProviderResponse(is_string($content) ? $content : json_encode($content, JSON_THROW_ON_ERROR), 10, 10);
    }

    public function stream(array $payload, callable $onDelta): ProviderResponse
    {
        return $this->complete($payload);
    }

    public function embeddings(array $payload): ProviderResponse
    {
        return new ProviderResponse('', 0, 0, [], [copilotVector(1)]);
    }
}

function switchLookDriver(): SwitchLookDriver
{
    $driver = new SwitchLookDriver;
    app(ProviderRegistry::class)->swap('fake-look', $driver);
    $hop = [['provider' => 'fake-look', 'model' => 'm']];
    config(['ai.default_routing.fast' => $hop, 'ai.default_routing.strong' => $hop, 'ai.default_routing.embeddings' => $hop]);

    return $driver;
}

/** One conversation on a named channel and bot, its customer's language English, with one message in it. */
function switchConversationOn(string $tenantId, string $channel, string $bot): Conversation
{
    $customerId = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customerId, 'tenant_id' => $tenantId, 'created_source' => 'telegram', 'language' => 'en']);
    $id = (string) Str::uuid7();
    DB::table('conversations')->insert(['id' => $id, 'tenant_id' => $tenantId, 'channel' => $channel, 'channel_ref_id' => $bot, 'external_chat_id' => 'chat-'.Str::random(10), 'customer_id' => $customerId, 'state' => 'active']);

    return Conversation::query()->findOrFail($id);
}

/** @return array{0: string, 1: object, 2: array<string, Conversation>, 3: SwitchLookDriver} */
function switchPlaces(): array
{
    [, $tenantId, , , $actor] = supervisorScene();
    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('thresholds', 'default', ['chatbot_enabled' => true, 'rg_min' => 0.8, 'handoff_below' => 0.3, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], (string) Str::uuid7()), (string) Str::uuid7());

    return [$tenantId, $actor, [
        'telegram bot-a' => switchConversationOn($tenantId, 'telegram', 'bot-a'),
        'telegram bot-b' => switchConversationOn($tenantId, 'telegram', 'bot-b'),
        'webchat widget-1' => switchConversationOn($tenantId, 'webchat', 'widget-1'),
    ], switchLookDriver()];
}

function switchCustomerWrites(string $tenantId, Conversation $conversation, string $body = '[FIXTURE] it works again'): void
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert(['id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'direction' => 'in', 'author_type' => 'customer', 'author_id' => $conversation->customer_id, 'kind' => 'text', 'body' => $body, 'language' => 'en']);
    $eventId = (string) Str::uuid7();
    DB::table('events')->insert(['id' => $eventId, 'tenant_id' => $tenantId, 'name' => 'message.received', 'payload' => json_encode(['tenant_id' => $tenantId, 'message_id' => $id, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'kind' => 'text'])]);
    (new ClassifyInboundMessage($eventId))->handle(app(InboundClassification::class));
}

/** @return array<string, mixed> the card the agent gets */
function switchDraftCard(Conversation $conversation, string $userId, ?string $requestId = null): array
{
    $requestId ??= (string) Str::uuid7();
    (new CopilotTaskJob($requestId, 'draft', $conversation->identifier(), $userId))->handle(app(ComposerActions::class), app(CopilotStreamRelay::class), app(App\Domain\Ai\Concurrency\TenantSemaphore::class), app(App\Support\Cache\TenantCache::class));
    $card = app(App\Support\Cache\TenantCache::class)->get(CopilotTaskJob::cacheKey($requestId));

    return is_array($card) ? $card : [];
}

function switchPanelRefresh(Conversation $conversation, string $userId): void
{
    (new CopilotPanelRefresh($conversation->identifier(), $userId))->handle(app(App\Domain\Ai\Copilot\CopilotPanel::class), app(App\Domain\Ai\Concurrency\TenantSemaphore::class));
}

function switchResolvedYesterday(string $tenantId, Conversation $conversation): string
{
    $ticketId = (string) Str::uuid7();
    DB::table('tickets')->insert(['id' => $ticketId, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'number' => random_int(1, 2_000_000_000), 'status' => 'resolved', 'priority' => 'normal', 'source' => 'agent']);
    asPlatformWorker(fn () => DB::connection('pgsql_platform')->update("UPDATE tickets SET resolved_at = date_trunc('day', clock_timestamp()) - interval '12 hours', created_at = date_trunc('day', clock_timestamp()) - interval '13 hours' WHERE id = ?", [$ticketId]));
    bindTenant($tenantId);

    return $ticketId;
}

dataset('every switch', function (): array {
    $rows = [];
    foreach (['chatbot', 'copilot', 'supervisor'] as $surface) {
        foreach ([[null, null, 'all channels'], ['telegram', null, 'telegram, every bot'], ['telegram', 'bot-a', 'telegram, bot-a']] as [$channel, $bot, $words]) {
            $rows["{$surface} OFF for {$words}"] = [$surface, $channel, $bot];
        }
    }

    return $rows + ['no switch is OFF' => [null, null, null]];
});

it('AC-08, the whole table: the work of all three surfaces stops exactly where the switch says, and goes on everywhere else', function (?string $surface, ?string $channel, ?string $bot): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        if ($surface !== null) {
            app(KillSwitches::class)->flip($surface, $channel, $bot, true, '[FIXTURE] incident', $actor->identifier());
        }
        $silent = static fn (string $task, string $place): bool => $task === $surface
            && ($channel === null || (str_starts_with($place, 'telegram') && ($bot === null || str_ends_with($place, $bot))));

        $seen = [];
        $wanted = [];
        foreach ($places as $place => $conversation) {
            $wanted[$place] = [
                'chatbot' => $silent('chatbot', $place) ? 'a human' : 'the chatbot',
                'copilot' => $silent('copilot', $place) ? 'no draft' : 'a draft',
                'supervisor: sentiment' => $silent('supervisor', $place) ? 'not looked at' : 'reported',
                'supervisor: pre-score' => $silent('supervisor', $place) ? 'not scored' : 'scored',
            ];

            switchCustomerWrites($tenantId, $conversation);
            $handedOver = DB::table('tickets')->where('conversation_id', $conversation->identifier())->exists();
            $answered = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('author_type', 'ai')->where('body', 'like', '%Glad it works.%')->exists();
            $seen[$place]['chatbot'] = match ([$handedOver, $answered]) {
                [true, false] => 'a human', [false, true] => 'the chatbot', default => 'BOTH OR NOBODY',
            };

            $before = count($driver->asked);
            $card = switchDraftCard($conversation, $actor->identifier());
            $seen[$place]['copilot'] = match (true) {
                ($card['text'] ?? null) === 'A drafted reply.' => 'a draft',
                ($card['state'] ?? null) === 'degraded' && count($driver->asked) === $before => 'no draft',
                default => 'SOMETHING ELSE: '.json_encode($card),
            };

            classifyRow($tenantId, $conversation->identifier(), 'technical', -2, 'clock_timestamp()');
            switchResolvedYesterday($tenantId, $conversation);
        }

        $reported = array_column(app(SentimentWatch::class)->run()['items'], 'conversation_id');
        app(QaPrescore::class)->run();
        foreach ($places as $place => $conversation) {
            $seen[$place]['supervisor: sentiment'] = in_array($conversation->identifier(), $reported, true) ? 'reported' : 'not looked at';
            $seen[$place]['supervisor: pre-score'] = DB::table('ai_decisions')->where('conversation_id', $conversation->identifier())->where('action', 'qa_prescore')->exists() ? 'scored' : 'not scored';
        }

        expect($seen)->toBe($wanted);
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with('every switch');

it('AC-08: a chatbot answer that is still being written when the switch goes OFF is not sent — the customer goes to a human', function (): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        $driver->during = fn () => app(KillSwitches::class)->flip('chatbot', 'telegram', 'bot-a', true, '[FIXTURE] stop it now', $actor->identifier());
        switchCustomerWrites($tenantId, $places['telegram bot-a']);

        $bodies = DB::table('messages')->where('conversation_id', $places['telegram bot-a']->identifier())->where('direction', 'out')->pluck('body')->implode("\n");
        expect($driver->asked)->toContain('chatbot')
            ->and($bodies)->not->toContain('Glad it works.')
            ->and(DB::table('tickets')->where('conversation_id', $places['telegram bot-a']->identifier())->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'ai.resolved')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('AC-08: a Copilot draft, a panel summary and a pre-score that are still being written when the switch goes OFF are neither stored nor shown', function (): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        $conversation = $places['telegram bot-a'];
        copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] hello');
        $ticketId = switchResolvedYesterday($tenantId, $conversation);
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticketId);
        $switches = app(KillSwitches::class);

        $driver->during = fn () => $switches->flip('copilot', 'telegram', 'bot-a', true, '[FIXTURE]', $actor->identifier());
        $card = switchDraftCard($conversation, $actor->identifier());
        expect($driver->asked)->toBe(['draft'])
            ->and($card['state'] ?? null)->toBe('degraded')
            ->and($card)->not->toHaveKey('text')
            ->and(DB::table('ai_decisions')->where('conversation_id', $conversation->identifier())->where('surface', 'copilot')->count())->toBe(0);

        $switches->flip('copilot', 'telegram', 'bot-a', false, null, $actor->identifier());
        switchPanelRefresh($conversation, $actor->identifier());
        expect($driver->asked)->toBe(['draft', 'text'], 'the summary was asked for');
        $switches->flip('copilot', 'telegram', 'bot-a', false, null, $actor->identifier());
        Queue::fake();
        $this->actingAs($actor, 'staff')->getJson('https://localhost/inbox/ai/copilot/'.$conversation->identifier().'/panel')
            ->assertOk()->assertJsonPath('off', false)->assertJsonPath('summary', null);
        bindTenant($tenantId);

        $driver->during = fn () => $switches->flip('supervisor', 'telegram', null, true, '[FIXTURE]', $actor->identifier());
        app(QaPrescore::class)->run();
        expect(array_count_values($driver->asked)['qa'] ?? 0)->toBeGreaterThan(0)
            ->and(DB::table('ai_decisions')->where('ticket_id', $ticketId)->where('action', 'qa_prescore')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('FR-18, what looks at the whole company: the hourly scan and the daily digest leave out the data of a switched-off bot, and count it again when it is back on', function (): void {
    [$tenantId, $actor, $places] = switchPlaces();
    try {
        $manager = inboxScopedActor('All', 'Switch Manager');
        grantPermissions($manager, ['tickets.view', 'reports.view', 'reports.supervisor.live'], 'Switch Manager Role');
        foreach (['telegram bot-a' => 7, 'telegram bot-b' => 9] as $place => $n) {
            for ($i = 0; $i < $n; $i++) {
                classifyRow($tenantId, $places[$place]->identifier(), 'withdrawals', $place === 'telegram bot-b' ? -2 : 0, "date_trunc('hour', clock_timestamp()) - interval '30 minutes'");
                classifyRow($tenantId, $places[$place]->identifier(), 'deposits', 0, "date_trunc('day', clock_timestamp()) - interval '10 hours'");
            }
            // The same hour, three days ago: what "now" is compared with.
            for ($i = 0; $i < 7; $i++) {
                classifyRow($tenantId, $places[$place]->identifier(), 'withdrawals', 0, "date_trunc('hour', clock_timestamp()) - interval '3 days 30 minutes'");
            }
        }
        // Tickets come from the read model the digest scopes by.
        foreach (['telegram bot-a', 'telegram bot-b'] as $place) {
            app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket(switchResolvedYesterday($tenantId, $places[$place]));
        }
        $look = function () use ($manager): array {
            $scan = app(AnomalyScan::class)->run();
            $digest = collect(app(DailyDigest::class)->run()['digests'])->firstWhere('user_id', $manager->identifier());
            $facts = json_decode((string) DB::table('ai_decisions')->where('id', $digest['decision_id'])->value('response_payload'), true)['facts'];

            $alerts = collect($scan['alerts'])->keyBy('kind');

            return ['withdrawals this hour' => $alerts['intent']['current'] ?? 0, 'usual at this hour' => $alerts['intent']['baseline'] ?? 0, 'a drop in mood' => $alerts->has('sentiment'), 'deposits yesterday' => $facts['top_intents']['deposits'] ?? 0, 'tickets' => $facts['tickets_created'], 'resolved' => $facts['tickets_resolved']];
        };
        $everything = ['withdrawals this hour' => 16, 'usual at this hour' => 2.0, 'a drop in mood' => true, 'deposits yesterday' => 16, 'tickets' => 2, 'resolved' => 2];
        $switches = app(KillSwitches::class);

        expect($look())->toBe($everything);
        $switches->flip('supervisor', 'telegram', 'bot-b', true, null, $actor->identifier());
        expect($look())->toBe(['withdrawals this hour' => 7, 'usual at this hour' => 1.0, 'a drop in mood' => false, 'deposits yesterday' => 7, 'tickets' => 1, 'resolved' => 1]);
        $switches->flip('supervisor', 'telegram', 'bot-b', false, null, $actor->identifier());
        $switches->flip('chatbot', null, null, true, null, $actor->identifier());
        expect($look())->toBe($everything, 'another surface was switched off, not this one');

        $switches->flip('supervisor', null, null, true, null, $actor->identifier());
        expect(app(AnomalyScan::class)->run()['paused'])->toBe('killswitch')
            ->and(app(DailyDigest::class)->run())->toBe(['paused' => 'killswitch', 'digests' => []]);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('the digest that is being written when the supervisor is switched OFF is not stored — not from the model, and not from the template', function (bool $broken): void {
    [$tenantId, $actor, , $driver] = switchPlaces();
    try {
        $manager = inboxScopedActor('All', 'Switch Manager');
        grantPermissions($manager, ['tickets.view', 'reports.view', 'reports.supervisor.live'], 'Switch Manager Role');
        $driver->during = fn () => app(KillSwitches::class)->flip('supervisor', null, null, true, null, $actor->identifier());
        $driver->broken = $broken;

        expect(app(DailyDigest::class)->run())->toBe(['paused' => 'killswitch', 'digests' => []])
            ->and(DB::table('ai_decisions')->where('action', 'daily_digest')->count())->toBe(0)
            ->and(DB::table('outbox')->where('name', 'ai.digest.ready')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['the provider answers' => [false], 'the provider does not answer' => [true]]);

it('a digest counts again when ONE bot is switched OFF while it is being written, and is stored once', function (): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        $manager = inboxScopedActor('All', 'Switch Manager');
        grantPermissions($manager, ['tickets.view', 'reports.view', 'reports.supervisor.live'], 'Switch Manager Role');
        foreach (['telegram bot-a', 'telegram bot-b'] as $place) {
            app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket(switchResolvedYesterday($tenantId, $places[$place]));
        }
        $driver->during = fn () => app(KillSwitches::class)->flip('supervisor', 'telegram', 'bot-b', true, null, $actor->identifier());
        app(DailyDigest::class)->run();

        $stored = DB::table('ai_decisions')->where('action', 'daily_digest')->pluck('response_payload')->all();
        expect($stored)->toHaveCount(1)
            ->and(json_decode((string) $stored[0], true)['facts']['tickets_created'])->toBe(1);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('the page says it when a digest left a channel or bot out — and only then', function (): void {
    [$tenantId, $actor] = switchPlaces();
    try {
        $manager = inboxScopedActor('All', 'Switch Manager');
        grantPermissions($manager, ['tickets.view', 'reports.view', 'reports.supervisor.live', 'ai.decisions.view'], 'Switch Manager Role');
        $leftOut = function () use ($manager, $tenantId): bool {
            app(DailyDigest::class)->run();
            $page = test()->actingAs($manager->refresh(), 'staff')->get('https://localhost/admin/ai/supervisor')->assertOk();
            bindTenant($tenantId);

            return $page->viewData('page')['props']['digest']['left_out'];
        };
        $switches = app(KillSwitches::class);

        expect($leftOut())->toBeFalse('nothing is off');
        $switches->flip('chatbot', null, null, true, null, $actor->identifier());
        expect($leftOut())->toBeFalse('another surface is off');
        $switches->flip('supervisor', 'telegram', 'bot-b', true, null, $actor->identifier());
        expect($leftOut())->toBeTrue('one bot is off');
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('a supervisor run under an OFF puts nothing aside for later, and the two sentences about it do not promise that', function (): void {
    [$tenantId, $actor, $places] = switchPlaces();
    try {
        switchResolvedYesterday($tenantId, $places['telegram bot-a']);
        app(KillSwitches::class)->flip('supervisor', null, null, true, null, $actor->identifier());
        config(['queue.default' => 'database']);
        // The decision log sends a random sample of its rows as an event (ai.decisions.event_sample_permille): not work for later.
        $events = fn (): int => DB::table('outbox')->where('name', '<>', 'ai.decision.logged')->count();
        $before = $events();
        app(AnomalyScan::class)->run();
        app(QaPrescore::class)->run();
        app(DailyDigest::class)->run();
        // What waits is the note "paused" for the feed, one for each run — not the work.
        expect(DB::table('jobs')->pluck('payload')->map(fn ($job): string => json_decode((string) $job, true)['displayName'])->all())
            ->toBe(array_fill(0, 3, App\Jobs\Ai\PersistAiDecisions::class))
            ->and($events())->toBe($before);

        foreach (['ai.backoffice.off_consequence_supervisor', 'ai.backoffice.paused_body'] as $key) {
            expect(__($key, [], 'en'))->not->toContain('queued')->toContain('not done later')
                ->and(__($key, [], 'am'))->not->toContain('ተሰልፈዋል')->toContain('በኋላ');
        }
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('FR-17: the feed says what the scan compares with, and where the digest arrives', function (string $language, string $hour, string $days, array $gone): void {
    // The scan itself is proven above: "usual at this hour" is the same hour of the last 7 days, divided by 7.
    foreach (['anomaly_intent_body', 'anomaly_volume_body'] as $key) {
        expect(__('ai.backoffice.'.$key, [], $language))->toContain($hour)->toContain($days);
    }
    expect(__('ai.backoffice.anomaly_sentiment_body', [], $language))->toContain($days)->not->toContain($hour);

    // registries/notifications.php: notify.ai.digest goes to the bell, by default to nothing else.
    $all = implode(' ', array_map(static fn (string $k): string => (string) __('ai.backoffice.'.$k, [], $language), ['anomaly_intent_body', 'anomaly_volume_body', 'digest_note']));
    foreach ($gone as $word) {
        expect($all)->not->toContain($word);
    }
})->with([
    'English' => ['en', 'same hour', 'last 7 days', ['4-week', 'weekday', 'email']],
    'Amharic' => ['am', 'ተመሳሳይ ሰዓት', '7 ቀናት', ['4-ሳምንት', 'የሳምንት ቀን', 'ኢሜይል']],
]);

it('the doors tell the agent the truth: the panel says it is off and starts no work, and a request answers with the card that says so — for this bot only', function (): void {
    [$tenant, $tenantId, , , $actor] = copilotScene();
    $driver = switchLookDriver();
    $projector = app(App\Domain\Inbox\ReadModels\ListProjector::class);
    $doors = [];
    foreach (['bot-a', 'bot-b'] as $bot) {
        $conversation = switchConversationOn($tenantId, 'telegram', $bot);
        copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] hello');
        $ticketId = (string) Str::uuid7();
        DB::table('tickets')->insert(['id' => $ticketId, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent']);
        $projector->recomputeTicket($ticketId);
        $doors[$bot] = 'https://localhost/inbox/ai/copilot/'.$conversation->identifier();
    }
    $ask = fn (string $url, string $method = 'GET') => tap($this->actingAs($actor, 'staff')->json($method, $url), fn () => bindTenant($tenant));
    // Written BEFORE the switch: a panel, and a draft card the agent has on the screen.
    $botA = Conversation::query()->where('channel_ref_id', 'bot-a')->firstOrFail();
    $earlier = (string) Str::uuid7();
    switchPanelRefresh($botA, $actor->identifier());
    $artifact = switchDraftCard($botA, $actor->identifier(), $earlier)['artifact_id'];
    $ask($doors['bot-a'].'/panel')->assertOk()->assertJsonPath('summary', 'One. Two. Three.');
    $ask($doors['bot-a'].'/requests/'.$earlier)->assertOk()->assertJsonPath('text', 'A drafted reply.');
    $driver->asked = [];

    app(KillSwitches::class)->flip('copilot', 'telegram', 'bot-a', true, null, $actor->identifier());
    Queue::fake();
    $ask($doors['bot-a'].'/requests/'.$earlier)->assertOk()->assertJsonPath('reason', 'switched_off')->assertJsonMissingPath('text');
    $ask('https://localhost/inbox/ai/copilot/artifacts/'.$artifact.'/insert', 'POST')->assertStatus(409)
        ->assertJsonPath('code', 'operation_refused')->assertJsonPath('detail', __('ai.ui.ai_off_line'))->assertJsonMissingPath('text');
    expect(DB::table('ai_decisions')->where('id', $artifact)->value('outcome'))->toBeNull('nothing was inserted');

    expect($ask($doors['bot-a'].'/switch')->assertOk()->json())->toBe(['off' => true])
        ->and($ask($doors['bot-b'].'/switch')->assertOk()->json())->toBe(['off' => false]);

    $ask($doors['bot-a'].'/panel')->assertOk()->assertJsonPath('off', true)->assertJsonPath('summary', null)->assertJsonPath('chips', null)->assertJsonPath('kb', [])->assertJsonPath('similar_tickets', []);
    Queue::assertNotPushed(CopilotPanelRefresh::class);
    $ask($doors['bot-b'].'/panel')->assertOk()->assertJson(['off' => false]);
    Queue::assertPushed(CopilotPanelRefresh::class, 1);

    $requestId = (string) Str::uuid7();
    $ask($doors['bot-a'].'/requests/'.$requestId)->assertOk()->assertJson(['state' => 'degraded', 'reason' => 'switched_off', 'notices' => ['ai.copilot.notice.degraded']]);
    $ask($doors['bot-b'].'/requests/'.$requestId)->assertOk()->assertJson(['state' => 'pending']);
    expect($driver->asked)->toBe([]);

    // Somebody else's conversation answers like one that does not exist (C-10).
    $ask('https://localhost/inbox/ai/copilot/'.(string) Str::uuid7().'/switch')->assertNotFound();
});

it('the Copilot work that starts by itself obeys the same switch, and ends quietly: ticket subject, and the note a rule asks for', function (): void {
    [, $tenantId, , , $actor] = copilotScene();
    $driver = switchLookDriver();
    $conversation = switchConversationOn($tenantId, 'telegram', 'bot-a');
    copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] my deposit has not arrived');
    $ticketId = (string) Str::uuid7();
    DB::table('tickets')->insert(['id' => $ticketId, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent']);
    $eventId = inboxSeedEvent('ticket.created', ['tenant_id' => $tenantId, 'ticket_id' => $ticketId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id, 'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null]);
    $work = function () use ($eventId, $conversation): void {
        app()->call([new App\Jobs\Ai\GenerateTicketSubject($eventId), 'handle']);
        app()->call([new App\Jobs\Automation\RunAiTaskJob((string) Str::uuid7(), 'summarize_thread', $conversation->identifier()), 'handle']);
    };
    $written = fn (): array => [DB::table('tickets')->where('id', $ticketId)->value('subject'), DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'note')->count()];

    app(KillSwitches::class)->flip('copilot', 'telegram', 'bot-a', true, null, $actor->identifier());
    $work();
    expect($driver->asked)->toBe([])->and($written())->toBe([null, 0]);

    app(KillSwitches::class)->flip('copilot', 'telegram', 'bot-a', false, null, $actor->identifier());
    $work();
    expect($written())->toBe(['One. Two. Three.', 1]);
});

it('the writing tools of the knowledge base belong to no channel: only the all-channels Copilot switch stops them — at the door before anything is made, and in the job quietly', function (): void {
    $s = kbScene();
    $driver = switchLookDriver();
    $author = $s['admin'];
    $switches = app(KillSwitches::class);
    $a = kbArticle($s);
    $copy = fn (): string => (string) DB::table('kb_article_variants')->where('id', $a['variant_id'])->value('working_copy');
    $before = $copy();
    $ask = fn (string $url, array $body = []) => tap($this->actingAs($author, 'staff')->postJson('https://localhost/admin/kb/'.$url, $body), fn () => bindTenant($s['tenant']));
    $source = ['category_id' => $s['category_id'], 'audience' => 'public', 'language' => 'en', 'title' => '[FIXTURE] Terms', 'text' => '[FIXTURE] Some terms.'];
    $simplify = fn () => app()->call([new App\Jobs\Kb\KbAuthoringJob('improve_text', $a['variant_id'], $author->identifier()), 'handle']);
    $amharic = app(App\Domain\Kb\Articles\ArticleWriter::class)->addVariant($a['article_id'], 'am', '[FIXTURE] t', $author->identifier(), 'ai')['variant_id'];
    $translate = fn () => app()->call([new App\Jobs\Kb\KbTranslateVariantJob($amharic, $a['variant_id'], $author->identifier()), 'handle']);

    $switches->flip('copilot', null, null, true, null, $author->identifier());
    Illuminate\Support\Facades\Bus::fake([App\Jobs\Kb\KbAuthoringJob::class, App\Jobs\Kb\KbTranslateVariantJob::class]);
    $articles = DB::table('kb_articles')->count();
    $variants = DB::table('kb_article_variants')->count();
    foreach ([['drafts/from-source', $source], ['variants/'.$a['variant_id'].'/ai/simplify'], ['variants/'.$a['variant_id'].'/ai/faq'], ['articles/'.$a['article_id'].'/translate-all']] as $door) {
        $ask(...$door)->assertStatus(409)->assertJsonPath('detail', __('ai.ui.ai_off_line'));
    }
    $simplify();
    $translate();
    Illuminate\Support\Facades\Bus::assertNothingDispatched();
    expect([DB::table('kb_articles')->count(), DB::table('kb_article_variants')->count(), $copy(), $driver->asked])->toBe([$articles, $variants, $before, []]);

    $switches->flip('copilot', null, null, false, null, $author->identifier());
    $switches->flip('copilot', 'telegram', null, true, null, $author->identifier());
    $switches->flip('supervisor', null, null, true, null, $author->identifier());
    $ask('variants/'.$a['variant_id'].'/ai/simplify')->assertStatus(202);
    $simplify();
    $translate();
    expect(count($driver->asked))->toBeGreaterThanOrEqual(2);
});

it('the look for similar tickets (supervisor work) leaves out the tickets of a switched-off bot', function (): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        $tickets = [];
        foreach (['telegram bot-a', 'telegram bot-b'] as $place) {
            copilotCustomerMessage($tenantId, $places[$place], '[FIXTURE] solved');
            $tickets[$place] = switchResolvedYesterday($tenantId, $places[$place]);
        }
        app(KillSwitches::class)->flip('supervisor', 'telegram', 'bot-a', true, null, $actor->identifier());
        expect(app(App\Domain\Ai\Copilot\TicketSummaryEmbedder::class)->run()['skipped'])->toBe(0, 'it was not taken up at all');
        $has = fn (string $place): bool => DB::table('ai_ticket_summaries')->where('ticket_id', $tickets[$place])->exists();
        expect([$has('telegram bot-a'), $has('telegram bot-b')])->toBe([false, true]);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('a gambling-help sentence is still seen and handed over with every switch OFF (FR-13 outranks every switch)', function (): void {
    [$tenantId, $actor, $places, $driver] = switchPlaces();
    try {
        foreach (KillSwitches::SURFACES as $surface) {
            app(KillSwitches::class)->flip($surface, null, null, true, null, $actor->identifier());
        }
        $driver->rgRisk = 0.95;
        switchCustomerWrites($tenantId, $places['telegram bot-a'], '[FIXTURE] I cannot stop playing and I lost everything');

        expect(DB::table('ai_decisions')->where('conversation_id', $places['telegram bot-a']->identifier())->where('task', 'classify_message')->value('action'))->toBe('rg_override')
            ->and(DB::table('tickets')->where('conversation_id', $places['telegram bot-a']->identifier())->count())->toBe(1);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('the FIRST "since, by, reason" of an OFF stays: a second OFF from an old page changes nothing and is not an event; ON, and a new OFF, are', function (): void {
    [, , , , $actor] = copilotScene();
    $switches = app(KillSwitches::class);
    $second = (string) Str::uuid7();
    $row = fn (): array => (array) DB::table('ai_kill_switches')->where('surface', 'copilot')->first(['id', 'is_off', 'reason', 'flipped_by', 'flipped_at']);
    $count = fn (): array => [DB::table('audit_log')->where('action_key', 'ai.killswitch.changed')->count(), DB::table('outbox')->where('name', 'ai.killswitch.changed')->count()];

    $id = $switches->flip('copilot', null, null, true, '[FIXTURE] the real reason', $actor->identifier());
    $first = $row();
    [$audits, $events] = $count();
    expect($switches->flip('copilot', null, null, true, '[FIXTURE] late', $second))->toBe($id)
        ->and($row())->toBe($first)
        ->and($count())->toBe([$audits, $events]);

    $switches->flip('copilot', null, null, false, null, $second);
    expect($row()['is_off'])->toBeFalse()->and($row()['flipped_by'])->toBe($second)->and($count())->toBe([$audits + 1, $events + 1]);
    $switches->flip('copilot', null, null, true, '[FIXTURE] again', $second);
    expect($row()['reason'])->toBe('[FIXTURE] again')->and($count())->toBe([$audits + 2, $events + 2]);
});

it('the answer to a flip carries the recent activity WITH this flip in it, so the page need not be loaded again', function (): void {
    $scene = copilotScene(['tickets.view', 'ai.killswitch']);
    $flip = fn (bool $off) => $this->actingAs($scene[4], 'staff')->postJson('https://localhost/admin/ai/kill-switches/flip', ['surface' => 'chatbot', 'channel' => 'telegram', 'endpoint_ref' => null, 'off' => $off, 'reason' => null, 'confirm' => true])->assertOk();

    $flip(true)->assertJsonPath('audit.0.surface', 'chatbot')->assertJsonPath('audit.0.off', true)->assertJsonCount(1, 'audit');
});

it('STRUCTURE: every call of a model names the switch it obeys, or stands on this short list with its reason', function (): void {
    $withoutSwitch = [
        // The gambling-help detection rides on it (FR-13), and the chatbot switch is asked right after it (FR-07).
        'Domain/Ai/Pipeline/InboundClassification.php',
        'Domain/Ai/Rg/RgClassifier.php',
        // What a human gets when the chatbot is OFF: the packet's three sentences, and voice and receipts as text (FR-05, FR-11).
        'Domain/Ai/Chatbot/HandoffDecision.php',
        'Jobs/Ai/OcrReceiptConsumer.php',
        'Jobs/Ai/TranscribeVoiceConsumer.php',
        // An admin's preview over five invented dialogs: no customer, nothing sent (FR-18).
        'Jobs/Ai/PersonaPreviewJob.php',
        // Numbers, not words: the search index, and the two searches INSIDE work that asks at its start and at its model call.
        'Domain/Ai/Retrieval/KbIndexer.php',
        'Domain/Ai/Retrieval/HybridRetriever.php',
        'Domain/Ai/Copilot/SimilarTickets.php',
    ];
    $obeys = [];
    $bare = [];
    foreach (Symfony\Component\Finder\Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        $code = (string) file_get_contents($file->getPathname());
        $path = $file->getRelativePathname();
        if (! str_contains($code, 'AiOrchestrator') || $path === 'Domain/Ai/Orchestrator/AiOrchestrator.php') {
            continue;
        }
        // Whatever stands between the brackets: one line or many, a word or a variable.
        preg_match_all('/->execute(?:Streaming|Embeddings)?\((?<args>[^;]*);/s', $code, $calls);
        foreach ($calls['args'] as $args) {
            if (preg_match('/\$scope\b|SwitchScope::/', $args) !== 1) {
                $bare[$path] = true;

                continue;
            }
            preg_match_all("/SwitchScope::(\\w+)\\('(\\w+)'/", $code, $scopes);
            $obeys[$path] = implode(', ', array_unique(array_map(static fn (string $kind, string $surface): string => $surface.' '.$kind, $scopes[1], $scopes[2])));
        }
    }
    ksort($obeys);

    expect(array_keys($bare))->toEqualCanonicalizing($withoutSwitch)
        ->and($obeys)->toBe([
            'Domain/Ai/Chatbot/ChatbotTurn.php' => 'chatbot conversation',
            'Domain/Ai/Copilot/ComposerActions.php' => 'copilot conversation',
            'Domain/Ai/Copilot/CopilotPanel.php' => 'copilot conversation',
            'Domain/Ai/Copilot/TicketSummaryEmbedder.php' => 'supervisor conversationId',
            'Domain/Ai/Supervisor/DailyDigest.php' => 'supervisor wholeCompany',
            'Domain/Ai/Supervisor/QaPrescore.php' => 'supervisor conversationId',
            'Domain/Automation/Ai/AutomationAiTasks.php' => 'copilot conversation',
            'Jobs/Ai/GenerateTicketSubject.php' => 'copilot conversationId',
            'Jobs/Kb/KbAuthoringJob.php' => 'copilot wholeCompany',
            'Jobs/Kb/KbTranslateVariantJob.php' => 'copilot wholeCompany',
        ]);
});
