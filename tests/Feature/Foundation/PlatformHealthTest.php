<?php

declare(strict_types=1);

use App\Support\Operations\Heartbeat;
use App\Support\Operations\PlatformHealth;
use App\Support\Operations\Uptime;
use Illuminate\Database\Events\QueryExecuted;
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

/** An event in the outbox, some minutes old. */
function waitingEvent(PlatformScene $scene, int $minutesAgo, bool $relayed = false): void
{
    PlatformScene::db()->table('outbox')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenantId, 'event_id' => (string) Str::uuid7(), 'name' => 'fixture.health', 'schema_version' => 1,
        'payload' => '{}', 'correlation_id' => (string) Str::uuid7(), 'occurred_at' => PlatformScene::ago($minutesAgo), 'relayed_at' => $relayed ? PlatformScene::ago(0) : null,
        'relay_attempts' => 3,
    ]);
    usleep(2000); // the ids are in order from one millisecond to the next
}

it('says "bad" when no event moves, but not because of one that nobody can read', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        waitingEvent($scene, 0);
        expectHealth('ok');
        waitingEvent($scene, 2);
        expectHealth('bad');
        // The relay goes past it: the platform moves.
        waitingEvent($scene, 1, relayed: true);
        expectHealth('ok');
        waitingEvent($scene, 2);
        expectHealth('bad');
    });
});

it('leaves out what waits for a person: a lost reply, a Telegram account and parked messages', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $scene->reply($scene->chat(), 6);
        $bot = $scene->add('telegram_bots', ['telegram_bot_id' => random_int(1, 2_000_000_000), 'username' => 'fixture_health_bot', 'display_name' => 'Fixture', 'bot_token' => 'fixture']);
        $scene->add('telegram_business_connections', ['bot_id' => $bot, 'connection_id' => 'fixture-health', 'account_user_id' => 900001234, 'account_name' => 'Fixture', 'user_chat_id' => 900001234, 'state' => 'paused', 'confirmed_at' => PlatformScene::ago(60)]);
        $scene->add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'bot-1', 'payload' => '{}', 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 3, 'status' => 'parked']);
        expectHealth('ok');
    });
});

it('says "bad", and not why, when the database or one of the two caches is away', function (string $what): void {
    if ($what === 'database') {
        config(['database.connections.pgsql_platform.host' => '127.0.0.1', 'database.connections.pgsql_platform.port' => 1]);
        DB::purge('pgsql_platform');
    } else {
        config(["database.redis.{$what}.host" => '127.0.0.1', "database.redis.{$what}.port" => 1]);
        QuietPlatform::reconnect();
    }
    try {
        expectHealth('bad');
    } finally {
        DB::purge('pgsql_platform');
    }
})->with(['database', 'durable', 'volatile']);

it('says "bad" when nothing can be saved to the database, and leaves nothing behind when it can', function (): void {
    expectHealth('ok');
    expect(DB::table('cache')->count())->toBe(0);

    DB::statement('SET TRANSACTION READ ONLY'); // the test's own transaction: Postgres itself refuses
    expectHealth('bad');
});

it('asks for a write only when it looks, not each time somebody asks', function (): void {
    $writes = 0;
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        $writes += (int) str_contains(strtolower($query->sql), 'insert into');
    });
    expectHealth('ok');
    foreach (range(1, 20) as $time) {
        askHealth(again: false)->assertOk();
    }
    expect($writes)->toBe(1);
});

it('keeps no connection of the platform login open', function (): void {
    expectHealth('ok');
    expect(DB::connection('pgsql_platform')->getRawPdo())->toBeNull();
});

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

it('answers one address 60 times a minute, and another one still', function (): void {
    foreach (range(1, 60) as $time) {
        askHealth(again: false)->assertOk();
    }
    $answer = askHealth(again: false);
    expect([$answer->getStatusCode(), $answer->getContent()])->toBe([429, '']);
    test()->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->get('/health/platform')->assertOk();
});

it('leaves its own reason in the log when it reads across companies', function (): void {
    $reasons = [];
    Illuminate\Support\Facades\Log::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$reasons): void {
        if ($line->message === 'platform_admin connection opened') {
            $reasons[] = $line->context['reason'];
        }
    });
    expectHealth('ok');
    expect($reasons)->toBe(['Doc 18 FR-04: /health/platform asks if events move']);
});

it('reads the age of the machine from the kernel', function (): void {
    $stat = '1 (a (strange) name) S 0 1 1 0 -1 4194560 1 2 3 4 5 6 7 8 20 0 1 0 5000 9 9';
    expect(Uptime::age($stat, "170.50 300.00\n"))->toBe(120.5)
        ->and(Uptime::age('', ''))->toBeNull()
        // Two clocks that do not belong together: "just started" for ever would switch every check off.
        ->and(Uptime::age($stat, "49.99 300.00\n"))->toBeNull()
        ->and((new Uptime)->seconds())->toBeGreaterThan(0.0);
});
