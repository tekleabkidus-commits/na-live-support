<?php

declare(strict_types=1);

use App\Events\Realtime\AccessChanged;
use App\Events\Webchat\WidgetConfigPush;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Models\User;
use App\Support\Auth\Sessions\SessionMetadataStore;
use App\Support\Auth\Sessions\SessionRegistry;
use App\Support\Auth\Sessions\TenantPrefixedSessionHandler;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Realtime\LiveConnections;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Request;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 07 SEC-01 / Doc 02 FR-12 — closing ONE person's connection on the REAL Reverb
|--------------------------------------------------------------------------
|
| Reverb 1.11.0 reads the user id of every connection in the app and stops at the first
| one without it. So: with everybody named (staff on private channels, a website visitor),
| exactly the right person is cut. With one nameless connection in the way the close is
| REFUSED — it must be seen as a failure, and the page must still get its second signal.
*/

/** @return resource */
function liveSocket(): mixed
{
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $socket = @stream_socket_client('ssl://reverb:8080', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
    expect($socket)->not->toBeFalse("could not open a websocket to Reverb: {$errstr}");
    stream_set_timeout($socket, 3);
    fwrite($socket, 'GET /app/'.config('reverb.apps.apps.0.key')."?protocol=7&client=pest&version=1.0 HTTP/1.1\r\n"
        ."Host: reverb:8080\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        .'Sec-WebSocket-Key: '.base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n\r\n");

    return $socket;
}

/**
 * @param  resource  $socket
 * @param  array<string, mixed>  $data
 */
function liveSubscribe(mixed $socket, array $data): void
{
    $json = (string) json_encode(['event' => 'pusher:subscribe', 'data' => $data]);
    $mask = random_bytes(4);
    fwrite($socket, "\x81".(strlen($json) < 126 ? chr(0x80 | strlen($json)) : chr(0x80 | 126).pack('n', strlen($json)))
        .$mask.($json ^ str_repeat($mask, intdiv(strlen($json), 4) + 1)));
    $reply = (string) fread($socket, 4096);
    expect(str_contains($reply, 'subscription_succeeded'))->toBeTrue('Reverb refused the subscription: '.substr($reply, 0, 200));
}

/**
 * Connect, and subscribe to a private channel with what OUR broadcaster signs for this user.
 *
 * @return resource
 */
function namedConnection(object $user, string $channel): mixed
{
    $socket = liveSocket();
    preg_match('/socket_id[^0-9]*([0-9]+\.[0-9]+)/', (string) fread($socket, 2048), $m);
    $request = Request::create('/', 'POST', ['channel_name' => $channel, 'socket_id' => $m[1]]);
    $request->setUserResolver(fn () => $user);
    /** @var array{auth: string, channel_data: string} $signed */
    $signed = Broadcast::connection('reverb')->validAuthenticationResponse($request, true);
    liveSubscribe($socket, ['channel' => $channel] + $signed);

    return $socket;
}

/**
 * The Redis of the running stack. The tests keep their keys under a name of their own
 * (REDIS_PREFIX in tests/bootstrap.php), but Reverb is shared: whoever connects here is seen by
 * the stack's own scheduler, which looks for the session under the stack's name.
 */
function stackRedis(): RedisManager
{
    static $prefix = null;
    if ($prefix === null) {
        $answer = asTheStack('config:show', 'database.redis.options.prefix');
        preg_match('/(\S+)\s*$/', $answer->output(), $found);
        $prefix = $found[1] ?? throw new LogicException('the stack did not tell its Redis prefix: '.$answer->output().$answer->errorOutput());
    }
    $settings = config()->array('database.redis');
    $settings['options']['prefix'] = $prefix;

    return new RedisManager(app(), $settings['client'], $settings);
}

/** An artisan command the way the scheduler runs it: a process of its own, with the stack's Redis keys. */
function asTheStack(string ...$command): ProcessResult
{
    return Process::path(base_path())->env(['REDIS_PREFIX' => false])->run(['php', 'artisan', ...array_values($command)]);
}

/**
 * Somebody who is signed in. Whoever is connected WITHOUT a session is cut by the stack's own
 * scheduler, every minute (auth:close-ended-connections) — also in the middle of a test.
 */
function signedInUser(string $tenantId): User
{
    $user = User::factory()->create();
    $sessionId = 'fixture-'.Str::uuid7();
    $connection = config()->string('session.connection');
    $redis = stackRedis();
    (new SessionRegistry($redis, $connection, 2, app(SessionMetadataStore::class)))->register($tenantId, $user->identifier(), $sessionId, CarbonImmutable::now());
    $redis->connection($connection)->setex(TenantPrefixedSessionHandler::keyFor($tenantId, $sessionId), 120, 'fixture');

    return $user;
}

/** @param resource $socket */
function liveSocketClosed(mixed $socket): bool
{
    $deadline = microtime(true) + 2.0;
    while (microtime(true) < $deadline) {
        stream_set_timeout($socket, 0, 200_000);
        fread($socket, 4096);
        if (feof($socket)) {
            return true;
        }
    }

    return false;
}

it('cuts exactly the right person, with staff and a website visitor connected at the same time', function (): void {
    $tenantId = createTenant()->identifier();
    $agent = signedInUser($tenantId);
    $colleague = signedInUser($tenantId);
    $gone = User::factory()->create(); // connected, but without a session
    $visitor = new App\Domain\Auth\Widget\WidgetVisitor((string) Str::uuid7(), $tenantId, (string) Str::uuid7());

    $v = namedConnection($visitor, "private-tenant.{$tenantId}.visitor.{$visitor->visitorId}.thread");
    $a = namedConnection($agent, "private-tenant.{$tenantId}.user.{$agent->identifier()}");
    $c = namedConnection($colleague, "private-tenant.{$tenantId}.user.{$colleague->identifier()}");
    $g = namedConnection($gone, "private-tenant.{$tenantId}.user.{$gone->identifier()}");
    $live = app(LiveConnections::class);
    expect(array_column($live->connected(), 'user_id'))->toContain($agent->identifier(), $colleague->identifier());

    $check = asTheStack('auth:close-ended-connections');
    expect($check->successful())->toBeTrue($check->output().$check->errorOutput())
        ->and(liveSocketClosed($g))->toBeTrue('the every-minute check left somebody connected who has no session')
        ->and(liveSocketClosed($a))->toBeFalse('the every-minute check cut somebody who is signed in')
        ->and(liveSocketClosed($c))->toBeFalse('the every-minute check cut somebody who is signed in')
        ->and(liveSocketClosed($v))->toBeFalse('the every-minute check cut a website visitor');

    expect($live->close([$agent->identifier()]))->toBe([]);

    expect(liveSocketClosed($a))->toBeTrue('the person who lost their rights is still connected')
        ->and(liveSocketClosed($c))->toBeFalse('a colleague was cut as well')
        ->and(liveSocketClosed($v))->toBeFalse('a website visitor was cut as well');
    array_map(fclose(...), [$v, $a, $c, $g]);
})->group('reverb');

it('a website visitor on the public settings channel, as the widget joins it, does not block the close', function (): void {
    $tenantId = createTenant()->identifier();
    $agent = signedInUser($tenantId);

    $widget = liveSocket();
    fread($widget, 2048);
    // widget/src/panel/transport/reverb.ts sends exactly this, unsigned: the channel is public.
    liveSubscribe($widget, ['channel' => WidgetConfigPush::channelFor((string) Str::uuid7()), 'channel_data' => '{"user_id":"visitor"}']);
    $a = namedConnection($agent, "private-tenant.{$tenantId}.user.{$agent->identifier()}");

    expect(app(LiveConnections::class)->close([$agent->identifier()]))->toBe([])
        ->and(liveSocketClosed($a))->toBeTrue('the person who lost their rights is still connected')
        ->and(liveSocketClosed($widget))->toBeFalse('the website visitor was cut as well');
    array_map(fclose(...), [$widget, $a]);
})->group('reverb');

it('with a nameless connection in the way: the refusal is seen, tried again, and the page still gets its second signal', function (): void {
    config(['queue.default' => 'redis', 'broadcasting.default' => 'reverb']);
    Queue::connection('redis')->clear('broadcasts');
    $tenantId = createTenant()->identifier();
    $agent = signedInUser($tenantId);

    $nameless = liveSocket();
    fread($nameless, 2048);
    liveSubscribe($nameless, ['channel' => WidgetConfigPush::channelFor((string) Str::uuid7())]);
    $a = namedConnection($agent, "private-tenant.{$tenantId}.user.{$agent->identifier()}");
    commitFixtures(); // queue dispatch is afterCommit (C-06)

    try {
        (new CloseLiveConnections([$agent->identifier()]))
            ->handle(app(TenantContext::class), app(CapabilityCacheInvalidator::class), app(LiveConnections::class));

        // The signal and the next attempt (delayed) are both waiting on the queue.
        expect(Queue::connection('redis')->size('broadcasts'))->toBe(2, 'the refused close was not noticed');
        Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'broadcasts', '--once' => true]);
        expect((string) fread($a, 4096))->toContain(AccessChanged::NAME);

        // The nameless one leaves; the next attempt cuts the agent.
        fclose($nameless);
        sleep(CloseLiveConnections::BACKOFF[0] + 1);
        Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'broadcasts', '--stop-when-empty' => true]);
        expect(liveSocketClosed($a))->toBeTrue('the second attempt did not cut the connection');
    } finally {
        Queue::connection('redis')->clear('broadcasts');
        cleanupTenants([$tenantId]);
    }
})->group('reverb');
