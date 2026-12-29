<?php

declare(strict_types=1);

use App\Support\Operations\Heartbeat;
use App\Support\Operations\PlatformHealth;
use App\Support\Operations\Uptime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/* Doc 18 FR-04/FR-19 — the one public word for an outside uptime checker: "ok", or "bad" with 503. */

beforeEach(fn () => QuietPlatform::start());

function askHealth(bool $again = true): TestResponse
{
    if ($again) {
        PlatformHealth::reset();
    }

    return test()->get('/health/platform');
}

function expectHealth(string $word): void
{
    $answer = askHealth();
    expect([$answer->getStatusCode(), $answer->getContent()])->toBe([$word === 'ok' ? 200 : 503, $word]);
}

it('says only "ok", and gives no cookie and nothing to keep', function (): void {
    expectHealth('ok');
    $answer = askHealth();
    expect($answer->headers->getCookies())->toBe([])
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('Content-Type'))->toStartWith('text/plain');
});

it('says "bad" with 503 when the workers do not run', function (): void {
    app()->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, ['all' => []]));
    expectHealth('bad');
});

it('says "bad" with 503 when this process gives no sign of life: ', function (string $name, int $limit): void {
    $mark = 'platform:heartbeat:'.str_replace(' ', '-', $name);
    Redis::connection('durable')->command('expire', [$mark, 3600 - $limit + 5]);
    expectHealth('ok');
    Redis::connection('durable')->command('expire', [$mark, 3600 - $limit - 5]);
    expectHealth('bad');
    Redis::connection('durable')->command('del', [$mark]);
    expectHealth('bad');
})->with([[Heartbeat::RELAY, 60], [Heartbeat::LANES, 60], [Heartbeat::SCHEDULER, 180]]);

it('says "bad" when an event waits too long', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        expectHealth('ok');
        PlatformScene::db()->table('outbox')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenantId, 'event_id' => (string) Str::uuid7(), 'name' => 'fixture.health', 'schema_version' => 1,
            'payload' => '{}', 'correlation_id' => (string) Str::uuid7(), 'occurred_at' => PlatformScene::ago(2),
        ]);
        expectHealth('bad');
    });
});

it('says "bad" when a reply waits too long, but not for ever because of one lost reply', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $chat = $scene->chat();
        $scene->reply($chat, 4);
        expectHealth('ok');
        $scene->reply($scene->chat(), 1500);
        expectHealth('ok');
        $scene->reply($scene->chat(), 6);
        expectHealth('bad');
    });
});

it('leaves out what the outside checker is not for: a Telegram account and parked messages', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $bot = $scene->add('telegram_bots', ['telegram_bot_id' => random_int(1, 2_000_000_000), 'username' => 'fixture_health_bot', 'display_name' => 'Fixture', 'bot_token' => 'fixture']);
        $scene->add('telegram_business_connections', ['bot_id' => $bot, 'connection_id' => 'fixture-health', 'account_user_id' => 900001234, 'account_name' => 'Fixture', 'user_chat_id' => 900001234, 'state' => 'paused']);
        $scene->add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'bot-1', 'payload' => '{}', 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 3, 'status' => 'parked']);
        expectHealth('ok');
    });
});

it('says "bad", and not why, when the database or the queue cache is away', function (string $what): void {
    if ($what === 'database') {
        config(['database.connections.pgsql_platform.host' => '127.0.0.1', 'database.connections.pgsql_platform.port' => 1]);
        DB::purge('pgsql_platform');
    } else {
        config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1]);
        QuietPlatform::reconnect();
    }
    try {
        expectHealth('bad');
    } finally {
        DB::purge('pgsql_platform');
    }
})->with(['database', 'queue cache']);

it('does not say "bad" in the first two minutes after a start', function (): void {
    app()->instance(MasterSupervisorRepository::class, Mockery::mock(MasterSupervisorRepository::class, ['all' => []]));
    QuietPlatform::runningFor(119.0);
    expectHealth('ok');
    QuietPlatform::runningFor(120.0);
    expectHealth('bad');
    // Where the start cannot be read, there is no grace: a false alarm is better than silence.
    QuietPlatform::runningFor(null);
    expectHealth('bad');
});

it('keeps its answer for a moment, so asking often costs nothing', function (): void {
    PlatformScene::play(function (): void {
        expectHealth('ok');
        PlatformScene::db()->enableQueryLog();
        foreach (range(1, 20) as $time) {
            askHealth(again: false)->assertOk();
        }
        expect(PlatformScene::db()->getQueryLog())->toBe([]);
        PlatformScene::db()->disableQueryLog();
    });
});

it('reads the age of the machine from the kernel', function (): void {
    $stat = '1 (a (strange) name) S 0 1 1 0 -1 4194560 1 2 3 4 5 6 7 8 20 0 1 0 5000 9 9';
    expect(Uptime::age($stat, "170.50 300.00\n"))->toBe(120.5)
        ->and(Uptime::age('', ''))->toBeNull()
        ->and((new Uptime)->seconds())->toBeGreaterThan(0.0);
});
