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
use App\Domain\Conversations\Outbound\DeliveryStateMachine;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\ErrorClassifier;
use App\Domain\Telegram\Health\HealthRollup;
use App\Domain\Telegram\Health\SilentWebhookVerdict;
use App\Domain\Telegram\Window\WindowSweep;
use App\Domain\Telegram\Window\WindowTracker;
use App\Models\Conversation;
use App\Models\TelegramBot;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Adapters\FakeChannelAdapter;
use Tests\Support\Adapters\ScriptedTelegramApi;

/*
|--------------------------------------------------------------------------
| FR-29 / FS-02 / A-22 — the health rollup, its poll, and transition-only
|--------------------------------------------------------------------------
|
| A-22 is strict: channel.health.changed fires on TRANSITIONS only, never
| heartbeats. The apply-twice test is therefore the load-bearing one here.
*/

/** @return array{bot: TelegramBot, tenant: string} */
function healthBot(): array
{
    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);

    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => random_int(1_000_000, 9_999_999),
        'username' => 'fixture_health_'.Str::random(6),
        'display_name' => 'Health Fixture',
        'mode' => 'business',
        'bot_token' => '8144038600:FAKECREDhealthfixturehealthfixture00',
    ]);

    return ['bot' => $bot, 'tenant' => $tenant->identifier()];
}

/**
 * Seed N outbound messages, $failed of them failed, for the bot's rate. The reason is a fault of the channel; it was
 * `blocked_by_user` until the share stopped counting replies that failed because of one customer.
 */
function healthMessages(string $tenant, string $botId, int $total, int $failed, string $reason = 'network_error'): void
{
    $customer = App\Models\Customer::query()->create([
        'display_name' => 'Health Player', 'username' => '@fixture_health_'.Str::random(6), 'is_shell' => true,
        'created_source' => 'staff',
    ]);
    $conversationId = (string) Str::uuid7();
    DB::table('conversations')->insert([
        'id' => $conversationId, 'tenant_id' => $tenant, 'channel' => 'telegram',
        'channel_ref_id' => $botId, 'external_chat_id' => DB::table('conversations')->where('external_chat_id', 'chat-h')->exists() ? 'chat-'.$conversationId : 'chat-h',
        'customer_id' => $customer->identifier(), 'state' => 'active',
    ]);

    for ($i = 0; $i < $total; $i++) {
        DB::table('messages')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'conversation_id' => $conversationId,
            'direction' => 'out', 'author_type' => 'agent', 'kind' => 'text', 'body' => 'fixture out '.$i,
            'delivery_state' => $i < $failed ? 'failed_final' : 'sent',
            'delivery_error' => $i < $failed ? json_encode(['reason' => $reason]) : null,
        ]);
    }
}

it('FR-29: the rollup reads the registered thresholds — 60% failed is down, 20% degraded, clean is healthy', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 6); // 60% ≥ down_failure_pct (50)
    expect(app(HealthRollup::class)->evaluate($f['bot']))->toBe('down');

    $g = healthBot();
    healthMessages($g['tenant'], $g['bot']->id, 10, 2); // 20% ≥ degraded_failure_pct (10)
    expect(app(HealthRollup::class)->evaluate($g['bot']))->toBe('degraded');

    $h = healthBot();
    healthMessages($h['tenant'], $h['bot']->id, 10, 0);
    expect(app(HealthRollup::class)->evaluate($h['bot']))->toBe('healthy');
});

it('FR-29: a reply that failed because of its customer says nothing about the bot', function (string $reason): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 1, 1, $reason); // a quiet evening: 100 % of the hour
    expect(app(HealthRollup::class)->evaluate($f['bot']))->toBe('healthy');

    // Many of them do not hide an outage: 3 of 5 other replies failed.
    healthMessages($f['tenant'], $f['bot']->id, 20, 20, $reason);
    healthMessages($f['tenant'], $f['bot']->id, 5, 3);
    expect(app(HealthRollup::class)->evaluate($f['bot']))->toBe('down')
        // The page still shows every failed reply by its kind.
        ->and(app(HealthRollup::class)->panelMetrics($f['bot']->id)['failures_by_kind'])->toBe([$reason => 21, 'network_error' => 3]);
})->with(['the customer blocked the bot' => ['blocked_by_user'], 'the reply window of the chat has ended' => ['window_expired']]);

it('FR-29: every other failed reply counts, also one that Telegram refused and one without a known reason', function (string $reason): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 1, 1, $reason);
    expect(app(HealthRollup::class)->evaluate($f['bot']))->toBe('down');
})->with(fn (): array => [...array_diff(array_column(DeliveryFailureReason::cases(), 'value'), ['blocked_by_user', 'window_expired']), 'something new', '']);

it('FR-18 / FR-29: a revoked token and an ended connection are no fact about one customer', function (int $http, string $text): void {
    $reason = ErrorClassifier::classify(TelegramApiError::fromResponse('sendMessage', $http, ['description' => $text]))->reason->value;
    expect(['blocked_by_user', 'window_expired'])->not->toContain($reason);
})->with([[401, 'Unauthorized'], [404, 'Not Found'], [400, 'Bad Request: BUSINESS_CONNECTION_INVALID']]);

it('A-22 TRANSITION-ONLY: apply(down) emits ONE closed v2 event + audit; applying the same status again emits NOTHING', function (): void {
    $f = healthBot();
    $rollup = app(HealthRollup::class);

    $rollup->apply($f['bot'], 'down');
    $rollup->apply($f['bot'], 'down'); // the heartbeat that must not exist

    $events = DB::table('outbox')->where('name', 'channel.health.changed')->get();
    expect($events)->toHaveCount(1, 'A-22: one transition, one event — a second apply of the SAME status is a heartbeat');

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $events[0]->payload, true);
    expect(array_keys($payload))->toEqualCanonicalizing(
        ['tenant_id', 'channel', 'channel_ref_id', 'status'],
        'closed payload: no missing OR extra keys',
    );
    expect($payload['status'])->toBe('down')
        ->and($payload['channel'])->toBe('telegram')
        ->and($payload['channel_ref_id'])->toBe($f['bot']->id);

    expect(DB::table('audit_log')->where('action_key', 'telegram.health_rollup_changed')->count())->toBe(1);

    // The row carries the status; health_changed_at is DB time (set in-statement).
    $row = DB::table('telegram_bots')->where('id', $f['bot']->id)->first(['health_status', 'health_changed_at']);
    expect($row->health_status)->toBe('down')->and($row->health_changed_at)->not->toBeNull();
});

it('FS-01 convergence: down writes the sweep-pause redis key; recovery writes it back up', function (): void {
    $f = healthBot();
    $rollup = app(HealthRollup::class);
    $key = sprintf('t:%s:channel-health:telegram:%s', $f['tenant'], $f['bot']->id);

    $rollup->apply($f['bot'], 'down');
    expect(app('redis')->connection('volatile')->command('hget', [$key, 'status']))->toBe('down');

    $rollup->apply($f['bot'], 'healthy');
    expect(app('redis')->connection('volatile')->command('hget', [$key, 'status']))->toBe('up');

    // Two transitions, two events — recovery IS a transition (A-22).
    expect(DB::table('outbox')->where('name', 'channel.health.changed')->count())->toBe(2);
});

it('FS-02 POSITIVE CONTROL: pending growth + silence past threshold on a normally-active bot = broken; inbound continuing = not broken', function (): void {
    // broken: grew, active history, silent past threshold
    $broken = SilentWebhookVerdict::evaluate(previousPending: 3, currentPending: 912, normallyActive: true, silencePastThreshold: true);
    expect($broken->broken)->toBeTrue();

    // control 1: pending grew but inbound continued — suspicious, not broken
    $flowing = SilentWebhookVerdict::evaluate(previousPending: 3, currentPending: 40, normallyActive: true, silencePastThreshold: false);
    expect($flowing->broken)->toBeFalse()->and($flowing->suspicious)->toBeTrue();

    // control 2: a NEVER-active bot does not alarm (F12 owns that case)
    $newBot = SilentWebhookVerdict::evaluate(previousPending: 0, currentPending: 15, normallyActive: false, silencePastThreshold: true);
    expect($newBot->broken)->toBeFalse();

    // control 3: pending flat — nothing
    $flat = SilentWebhookVerdict::evaluate(previousPending: 12, currentPending: 12, normallyActive: true, silencePastThreshold: true);
    expect($flat->broken)->toBeFalse()->and($flat->suspicious)->toBeFalse();
});

it('FS-02 through the POLL: getWebhookInfo growth on a silent normally-active bot drives the rollup to down and snapshots the row', function (): void {
    $f = healthBot();
    // Normally active: inbound 1h ago (within 7 days), silent past the 60-min threshold.
    DB::update("UPDATE telegram_bots SET last_inbound_at = clock_timestamp() - interval '2 hours', webhook_pending_updates = 3 WHERE id = ?", [$f['bot']->id]);

    $api = new ScriptedTelegramApi;
    $api->script(['pending_update_count' => 912, 'last_error_message' => null]);
    app()->instance(App\Domain\Telegram\Api\TelegramApi::class, $api);

    try {
        expect(runScheduledCommand('telegram:health-poll'))->toBe(0);
        bindTenant($f['tenant']);

        $row = DB::table('telegram_bots')->where('id', $f['bot']->id)
            ->first(['health_status', 'webhook_pending_updates', 'last_polled_at']);
        expect($row->health_status)->toBe('down', 'FS-02: silent-broken drives the rollup down')
            ->and((int) $row->webhook_pending_updates)->toBe(912)
            ->and($row->last_polled_at)->not->toBeNull();

        expect(DB::table('outbox')->where('name', 'channel.health.changed')->count())->toBe(1);
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FS-01 through the POLL: an answer of Telegram after an outage lets the waiting replies go, and claims nothing', function (bool $answers): void {
    $f = healthBot();
    $tracker = app(ChannelHealthTracker::class);
    for ($i = 0; $i < ChannelHealthTracker::DOWN_AFTER_FAILURES; $i++) {
        $tracker->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::NetworkError);
    }
    // The rollup works from its own numbers and may say "up" in between: that is no recovery.
    app('redis')->connection('volatile')->command('hset', [sprintf('t:%s:channel-health:telegram:%s', $f['tenant'], $f['bot']->id), 'status', 'up']);

    $api = new ScriptedTelegramApi;
    $api->script($answers ? ['pending_update_count' => 0] : TelegramTransportError::forMethod('getWebhookInfo', 'ConnectException', 'connection refused'));
    app()->instance(App\Domain\Telegram\Api\TelegramApi::class, $api);

    try {
        expect(runScheduledCommand('telegram:health-poll'))->toBe(0);
        bindTenant($f['tenant']);

        expect($tracker->recoveries('telegram', $f['bot']->id))->toBe($answers ? 1 : 0)
            ->and(DB::table('outbox')->where('name', 'channel.health.changed')->pluck('payload')->filter(static fn ($p) => str_contains((string) $p, 'healthy')))->toHaveCount(0);
    } finally {
        cleanupTenants([$f['tenant']]);
    }
})->with(['Telegram answers' => [true], 'Telegram does not answer' => [false]]);

/** One poll of the commit, as the scheduler starts it, and one pass of the window sweep after it. */
function pollAndSweep(string $tenant, bool $answers = true): array
{
    $api = new ScriptedTelegramApi;
    $api->script($answers ? ['pending_update_count' => 0] : TelegramTransportError::forMethod('getWebhookInfo', 'ConnectException', 'connection refused'));
    app()->instance(App\Domain\Telegram\Api\TelegramApi::class, $api);
    expect(runScheduledCommand('telegram:health-poll'))->toBe(0);
    bindTenant($tenant);
    $swept = app(WindowSweep::class)->run((int) DB::scalar('SELECT (extract(epoch from clock_timestamp()) * 1000000)::bigint'));

    return [
        'banner' => json_decode((string) DB::table('outbox')->where('name', 'channel.health.changed')->orderByDesc('id')->value('payload'), true)['status'] ?? null,
        'windows' => DB::table('conversations')->orderBy('external_chat_id')->pluck('reply_window_state', 'external_chat_id')->all(),
        'paused' => $swept['paused'],
    ];
}

/** A conversation of this bot whose reply window ended a minute ago, still shown as open. */
function endedWindow(array $f, string $chat): string
{
    $of = (string) DB::table('conversations')->where('channel_ref_id', $f['bot']->id)->value('customer_id');
    $id = (string) Str::uuid7();
    DB::table('conversations')->insert([
        'id' => $id, 'tenant_id' => $f['tenant'], 'channel' => 'telegram', 'channel_ref_id' => $f['bot']->id, 'external_chat_id' => $chat,
        'customer_id' => $of, 'state' => 'active', 'reply_window_state' => 'open', 'reply_window_expires_at' => DB::raw("clock_timestamp() - interval '1 minute'"),
    ]);
    app(WindowTracker::class)->index($id, (string) DB::table('conversations')->where('id', $id)->value('reply_window_expires_at'));

    return $id;
}

it('FS-01: an outage in which a low share of the last hour failed stays "down" until a send arrives; no window expires in it', function (int $of): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, $of, 3);
    DB::table('conversations')->where('external_chat_id', 'chat-h')->update(['reply_window_state' => 'open', 'reply_window_expires_at' => DB::raw("clock_timestamp() + interval '20 hours'")]);
    endedWindow($f, 'chat-quiet');
    $wrote = endedWindow($f, 'chat-wrote');
    $sends = app(ChannelHealthTracker::class);
    for ($i = 0; $i < ChannelHealthTracker::DOWN_AFTER_FAILURES; $i++) {
        $sends->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::NetworkError);
    }

    try {
        // Telegram answers the health question all the time; the replies do not arrive.
        foreach (range(1, 2) as $ignored) {
            expect(pollAndSweep($f['tenant']))->toBe(['banner' => 'down', 'windows' => ['chat-h' => 'open', 'chat-quiet' => 'open', 'chat-wrote' => 'open'], 'paused' => 2]);
        }

        // One customer writes, then a send arrives: each window is worked out again.
        $inbound = (string) Str::uuid7();
        DB::table('messages')->insert(['id' => $inbound, 'tenant_id' => $f['tenant'], 'conversation_id' => $wrote, 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => 'fixture in']);
        app(WindowTracker::class)->openFromInbound($wrote, $inbound);
        $sends->observeSuccess('telegram', $f['bot']->id);
        $after = pollAndSweep($f['tenant']);
        expect($after['windows'])->toBe(['chat-h' => 'open', 'chat-quiet' => 'expired', 'chat-wrote' => 'open'])
            ->and($after['banner'])->toBe($of === 10 ? 'degraded' : 'healthy');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
})->with(['30 % failed' => [10], '3 % failed' => [100]]);

/** Three sends in a row did not reach Telegram, the last of them so many minutes ago (database time). */
function rollupFailedSends(array $f, int $minutesAgo = 0): void
{
    for ($i = 0; $i < ChannelHealthTracker::DOWN_AFTER_FAILURES; $i++) {
        app(ChannelHealthTracker::class)->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::NetworkError);
    }
    app('redis')->connection('volatile')->command('hincrby', [rollupHealthKey($f), 'failed_at', -60 * $minutesAgo]);
}

function rollupHealthKey(array $f): string
{
    return sprintf('t:%s:channel-health:telegram:%s', $f['tenant'], $f['bot']->id);
}

function rollupHealthSaid(array $f): string
{
    return app('redis')->connection('volatile')->command('hget', [rollupHealthKey($f), 'status']) ?: 'nothing';
}

function rollupEventsTold(): int
{
    return DB::table('outbox')->where('name', 'channel.health.changed')->count();
}

it('FS-01: after a short outage in which every failed reply is final and nobody sends any more, the bot is well again, not an hour later', function (int $of, string $after): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, $of, 3);
    endedWindow($f, 'chat-quiet');
    rollupFailedSends($f, minutesAgo: 14);

    try {
        expect(pollAndSweep($f['tenant'])['banner'])->toBe('down');
        app('redis')->connection('volatile')->command('hincrby', [rollupHealthKey($f), 'failed_at', -120]);
        $quiet = pollAndSweep($f['tenant']);
        expect($quiet['banner'])->toBe($after)->and($quiet['windows']['chat-quiet'])->toBe('expired')->and(rollupHealthSaid($f))->toBe('up');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
})->with(['3 % failed' => [100, 'healthy'], '30 % failed' => [10, 'degraded']]);

it('FS-01: while replies older than an hour are still tried, the bot stays "down"', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 6, 6);
    endedWindow($f, 'chat-quiet');
    rollupFailedSends($f, minutesAgo: 10); // the longest wait between two tries of one reply

    try {
        pollAndSweep($f['tenant']);
        expect(DB::connection('pgsql_platform')->table('messages')->where('tenant_id', $f['tenant'])->update(['created_at' => DB::raw("created_at - interval '61 minutes'")]))->toBe(6);
        foreach (range(1, 2) as $ignored) {
            expect(app(HealthRollup::class)->evaluate($f['bot']))->toBe('down');
            $during = pollAndSweep($f['tenant']);
            expect($during['banner'])->toBe('down')->and($during['windows']['chat-quiet'])->toBe('open')->and(rollupHealthSaid($f))->toBe('down')
                ->and(DB::table('telegram_bots')->where('id', $f['bot']->id)->value('health_status'))->toBe('down');
        }
        app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
        $after = pollAndSweep($f['tenant']);
        expect($after['banner'])->toBe('healthy')->and($after['windows']['chat-quiet'])->toBe('expired');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FS-01: one chat with six replies in an outage of 100 minutes: "down" as long as they are tried, and well again after it', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 1, 0);
    $away = new class(new Capabilities(maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false, supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none())) extends FakeChannelAdapter
    {
        public int $minute = 0;

        public int $lastTry = 0;

        public function send(OutboundMessage $message): SendResult
        {
            $this->lastTry = $this->minute;

            return SendResult::failed(new AdapterError(DeliveryFailureReason::NetworkError));
        }
    };
    app()->instance(AdapterRegistry::class, $registry = new AdapterRegistry);
    $registry->register('telegram', $away, 'telegram-in', 'telegram-out');
    $conversation = Conversation::query()->where('channel_ref_id', $f['bot']->id)->firstOrFail();
    foreach (range(1, 6) as $n) {
        app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'fixture reply '.$n);
        bindTenant($f['tenant']);
    }

    $start = CarbonImmutable::parse('2026-12-01T08:00:00Z');
    $polls = [];
    try {
        for (; $away->minute <= 130; $away->minute++) {
            foreach (range(0, 50, 10) as $second) {
                app(LaneWorker::class)->processOnce($start->addMinutes($away->minute)->addSeconds($second));
            }
            if ($away->minute % 5 === 0) {
                pollAndSweep($f['tenant']);
                $polls[$away->minute] = DB::table('telegram_bots')->where('id', $f['bot']->id)->value('health_status').' '.rollupHealthSaid($f);
            }
            // A minute passes for the database too.
            DB::connection('pgsql_platform')->table('messages')->where('tenant_id', $f['tenant'])->update(['created_at' => DB::raw("created_at - interval '1 minute'")]);
            app('redis')->connection('volatile')->command('hincrby', [rollupHealthKey($f), 'failed_at', -60]);
        }
        expect($away->lastTry)->toBeGreaterThan(60); // older than the hour that the share of failed replies looks at
        foreach ($polls as $minute => $polled) {
            expect($polled)->toBe($minute <= $away->lastTry + 15 ? 'down down' : 'healthy up', "minute {$minute}");
        }
        expect(rollupEventsTold())->toBe(3); // the sends: down; the first poll: down; once: healthy (A-22)
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FR-13 / FS-01: the longest wait between two tries of a reply is shorter than the time after which failed sends count as past', function (): void {
    expect(max(DeliveryStateMachine::BACKOFF_SECONDS) + 240)->toBeLessThan(ChannelHealthTracker::PAST_AFTER_SECONDS);
});

it('FS-01: an outage between two polls does not leave the sends paused when the row never changed', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    endedWindow($f, 'chat-quiet');
    rollupFailedSends($f, minutesAgo: 16);
    expect(rollupHealthSaid($f))->toBe('down');

    try {
        $polled = pollAndSweep($f['tenant']);
        expect($polled['banner'])->toBe('healthy')->and($polled['windows']['chat-quiet'])->toBe('expired')->and(rollupHealthSaid($f))->toBe('up');

        $told = rollupEventsTold();
        pollAndSweep($f['tenant']);
        expect($told)->toBe(2)->and(rollupEventsTold())->toBe(2); // down, healthy, and nothing more (A-22)
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FR-29: a health question that is not answered ends no outage that only the sends have noticed', function (int $minutesAgo): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    endedWindow($f, 'chat-quiet');
    rollupFailedSends($f, $minutesAgo);

    try {
        $polled = pollAndSweep($f['tenant'], answers: false);
        expect($polled['banner'])->toBe('down')->and($polled['windows']['chat-quiet'])->toBe('open')->and(rollupHealthSaid($f))->toBe('down');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
})->with(['the sends still fail' => [0], 'nobody has sent since' => [16]]);

it('FS-01: when the cache loses the entry in an outage, the next poll pauses the window sweep again and announces nothing', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 6); // 60 %: down
    endedWindow($f, 'chat-quiet');
    app(HealthRollup::class)->apply($f['bot'], 'down');
    app('redis')->connection('volatile')->command('del', [rollupHealthKey($f)]);

    try {
        $polled = pollAndSweep($f['tenant']);
        expect($polled['windows']['chat-quiet'])->toBe('open')->and(rollupHealthSaid($f))->toBe('down')->and(rollupEventsTold())->toBe(1)
            ->and(app('redis')->connection('volatile')->command('ttl', [rollupHealthKey($f)]))->toBeGreaterThan(0); // C-07
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FR-29: a health question that is not answered ends no outage of which only the row still knows', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    endedWindow($f, 'chat-quiet');
    app(HealthRollup::class)->apply($f['bot'], 'down');
    app('redis')->connection('volatile')->command('del', [rollupHealthKey($f)]);

    try {
        $polled = pollAndSweep($f['tenant'], answers: false);
        expect($polled['banner'])->toBe('down')->and($polled['windows']['chat-quiet'])->toBe('open')->and(rollupHealthSaid($f))->toBe('down');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('A-22: sends that arrive while the share of failed replies is still high do not make the health go to and fro', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 6); // 60 % of the last hour
    rollupFailedSends($f);

    try {
        pollAndSweep($f['tenant']);
        foreach (range(1, 3) as $ignored) {
            app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
            pollAndSweep($f['tenant']);
        }
        expect(rollupEventsTold())->toBe(3) // the sends: down; the poll: down; the first send that arrives: healthy
            ->and(rollupHealthSaid($f))->toBe('up');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FS-01: failed sends that are past do not count for the next streak', function (): void {
    $f = healthBot();
    rollupFailedSends($f, minutesAgo: 16);
    app(HealthRollup::class)->apply($f['bot'], 'degraded');
    $told = rollupEventsTold();

    app(ChannelHealthTracker::class)->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::NetworkError);
    expect(rollupEventsTold())->toBe($told)->and(rollupHealthSaid($f))->toBe('up');

    rollupFailedSends($f);
    expect(rollupEventsTold())->toBe($told + 1)->and(rollupHealthSaid($f))->toBe('down');
});

it('FS-01: single failed sends with a long time between them still make a streak', function (): void {
    $f = healthBot();
    for ($i = 1; $i <= ChannelHealthTracker::DOWN_AFTER_FAILURES; $i++) {
        expect(rollupEventsTold())->toBe(0);
        app(ChannelHealthTracker::class)->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::DeliveryUnknown); // final at once
        app('redis')->connection('volatile')->command('hincrby', [rollupHealthKey($f), 'failed_at', -1200]);
    }
    expect(rollupEventsTold())->toBe(1)->and(rollupHealthSaid($f))->toBe('down');
});

it('FR-29: the banner says "degraded" again after an outage between two polls, once', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 2); // 20 %

    try {
        expect(pollAndSweep($f['tenant'])['banner'])->toBe('degraded');
        rollupFailedSends($f);
        app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
        expect(pollAndSweep($f['tenant'])['banner'])->toBe('degraded')->and(rollupEventsTold())->toBe(4); // degraded, down, healthy, degraded
        app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
        pollAndSweep($f['tenant']);
        expect(rollupEventsTold())->toBe(4);
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FS-01: when the "healthy" of a send was lost on its way, the next poll says it', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    rollupFailedSends($f, minutesAgo: 16);
    app('redis')->connection('volatile')->command('hset', [rollupHealthKey($f), 'status', 'up', 'streak', 0]);

    try {
        expect(pollAndSweep($f['tenant'])['banner'])->toBe('healthy');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('A-22: a "down" that was never told is taken back without a second "healthy"', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    rollupFailedSends($f);
    app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
    app('redis')->connection('volatile')->command('hset', [rollupHealthKey($f), 'status', 'down']);
    app(HealthRollup::class)->apply($f['bot'], 'healthy');

    expect(rollupHealthSaid($f))->toBe('up')->and(rollupEventsTold())->toBe(2); // down, healthy
});

it('FR-29: after a send has arrived, a health question that is not answered shows "degraded", not an old "down"', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);
    rollupFailedSends($f);

    try {
        pollAndSweep($f['tenant']);
        app(ChannelHealthTracker::class)->observeSuccess('telegram', $f['bot']->id);
        expect(pollAndSweep($f['tenant'], answers: false)['banner'])->toBe('degraded')
            ->and(DB::table('telegram_bots')->where('id', $f['bot']->id)->value('health_status'))->toBe('degraded');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('FS-01: an answer of Telegram lets the waiting replies go in the next outage too, when the one before ended without a send', function (): void {
    $f = healthBot();
    $sends = app(ChannelHealthTracker::class);
    rollupFailedSends($f, minutesAgo: 16);
    $sends->observeAnswer('telegram', $f['bot']->id);
    app(HealthRollup::class)->apply($f['bot'], 'degraded');
    $before = $sends->recoveries('telegram', $f['bot']->id);

    rollupFailedSends($f);
    $sends->observeAnswer('telegram', $f['bot']->id);
    $sends->observeAnswer('telegram', $f['bot']->id);
    expect($sends->recoveries('telegram', $f['bot']->id))->toBe($before + 1);
});

it('FS-01: the pause does not run out in an outage that lasts longer than the entry in the cache', function (): void {
    $f = healthBot();
    app(HealthRollup::class)->apply($f['bot'], 'down');
    app('redis')->connection('volatile')->command('expire', [rollupHealthKey($f), 60]);

    app(HealthRollup::class)->apply($f['bot'], 'down');
    expect(app('redis')->connection('volatile')->command('ttl', [rollupHealthKey($f)]))->toBeGreaterThan(3600)->and(rollupEventsTold())->toBe(1);
});

it('FS-01: a poll that was worked out before the sends failed does not take their "down" back', function (): void {
    $f = healthBot();
    $status = app(HealthRollup::class)->evaluate($f['bot']);
    rollupFailedSends($f);

    app(HealthRollup::class)->apply($f['bot'], $status);
    expect($status)->toBe('healthy')->and(rollupHealthSaid($f))->toBe('down')->and(rollupEventsTold())->toBe(1);
});

it('C-07: when the database is away, a failed send leaves no entry without an end in the cache', function (): void {
    $f = healthBot();
    DB::beginTransaction();
    try {
        try {
            DB::select('SELECT 1/0');
        } catch (QueryException) {
            // from here on this transaction answers no question
        }
        expect(fn () => app(ChannelHealthTracker::class)->observeFailure('telegram', $f['bot']->id, DeliveryFailureReason::NetworkError))->toThrow(QueryException::class);
    } finally {
        DB::rollBack();
    }
    expect(app('redis')->connection('volatile')->command('exists', [rollupHealthKey($f)]))->toBe(0);
});

it('FR-29: a health question that is not answered never counts as healthy, and never ends an outage', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 10, 0);

    try {
        expect(pollAndSweep($f['tenant'], answers: false)['banner'])->toBe('degraded')
            ->and(pollAndSweep($f['tenant'], answers: false)['banner'])->toBe('degraded')
            ->and(DB::table('outbox')->where('name', 'channel.health.changed')->count())->toBe(1)
            ->and(pollAndSweep($f['tenant'])['banner'])->toBe('healthy');

        // An outage after which nobody sends for an hour: Telegram has to answer before it can be over.
        app(HealthRollup::class)->apply($f['bot'], 'down');
        endedWindow($f, 'chat-quiet');
        $away = pollAndSweep($f['tenant'], answers: false);
        expect($away['banner'])->toBe('down')->and($away['windows']['chat-quiet'])->toBe('open')->and($away['paused'])->toBe(1);
        $back = pollAndSweep($f['tenant']);
        expect($back['banner'])->toBe('healthy')->and($back['windows']['chat-quiet'])->toBe('expired');
    } finally {
        cleanupTenants([$f['tenant']]);
    }
});

it('NFR (FR-29 rollup ≤1 s): evaluate + panel metrics + apply complete inside the budget (dev-hardware-indicative)', function (): void {
    $f = healthBot();
    healthMessages($f['tenant'], $f['bot']->id, 50, 5);

    $rollup = app(HealthRollup::class);
    $start = hrtime(true);
    $status = $rollup->evaluate($f['bot']);
    $rollup->panelMetrics($f['bot']->id);
    $rollup->apply($f['bot'], $status);
    $ms = (hrtime(true) - $start) / 1e6;

    fwrite(STDERR, sprintf("[dev-hardware-indicative] FR-29 rollup pass: %.1f ms (budget 1000 ms) %s\n", $ms, $ms <= 1000 ? 'WITHIN' : 'OVER'));
    expect($ms)->toBeLessThan(1000.0);
});

it('FR-22 wiring: the telegram:window-sweep command sweeps a due window across tenant scope (the step-8 gap, closed)', function (): void {
    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);

    $customer = App\Models\Customer::query()->create([
        'display_name' => 'Sweep CLI Player', 'username' => '@fixture_cli_'.Str::random(6), 'is_shell' => true,
        'created_source' => 'staff',
    ]);
    $conversationId = (string) Str::uuid7();
    DB::table('conversations')->insert([
        'id' => $conversationId, 'tenant_id' => $tenant->identifier(), 'channel' => 'telegram',
        'channel_ref_id' => 'bot-cli', 'external_chat_id' => 'chat-cli',
        'customer_id' => $customer->identifier(), 'state' => 'active',
    ]);
    DB::statement("UPDATE conversations SET reply_window_expires_at = clock_timestamp() - interval '1 minute', reply_window_state = 'open' WHERE id = ?", [$conversationId]);
    $expiry = DB::table('conversations')->where('id', $conversationId)->value('reply_window_expires_at');
    app(WindowTracker::class)->index($conversationId, (string) $expiry);

    try {
        expect(runScheduledCommand('telegram:window-sweep'))->toBe(0);
        bindTenant($tenant);

        expect(DB::table('conversations')->where('id', $conversationId)->value('reply_window_state'))->toBe('expired');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});
