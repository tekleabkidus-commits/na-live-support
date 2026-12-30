<?php

declare(strict_types=1);

use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Foundation\Tenancy\TenantLifecycle;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Models\Conversation;
use App\Models\TelegramBot;
use App\Models\Tenant;
use App\Support\Audit\AuditActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| ADR 0024 — the `lanes` service, run as the REAL processes it is
|--------------------------------------------------------------------------
|
| `lanes:supervise` is started here exactly as compose starts it, against
| committed fixtures, and everything asserted is what an operator would see:
| processes in /proc, rows in Postgres, calls at (mock) Telegram.
|
*/

/**
 * `php artisan …`, the compose service's own command line. APP_ENV is not inherited:
 * Laravel ignores SIGTERM handlers under `testing`, and stopping clean is asserted here.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function startLaneProcess(array $arguments, array $env = []): Process
{
    $process = new Process(['php', 'artisan', ...$arguments], base_path(), $env + ['APP_ENV' => 'local'], timeout: 60);
    $process->start();

    return $process;
}

/** Pids of the live `lanes:work` processes serving this tenant. @return list<int> */
function laneWorkerPids(string $tenantId): array
{
    $pids = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
        $arguments = explode("\0", (string) @file_get_contents($file));
        if (in_array('lanes:work', $arguments, true) && in_array('--tenant='.$tenantId, $arguments, true)) {
            $pids[] = (int) basename(dirname($file));
        }
    }

    return $pids;
}

function eventually(Closure $condition, string $claim, Process $process, float $seconds = 20): void
{
    $deadline = hrtime(true) + $seconds * 1e9;
    while (hrtime(true) < $deadline) {
        if ($condition()) {
            expect(true)->toBeTrue();

            return;
        }
        usleep(100_000);
    }

    throw new RuntimeException("never happened within {$seconds}s: {$claim}\n".$process->getOutput().$process->getErrorOutput());
}

/** An active tenant with one Telegram bot and one reply waiting in its lane, COMMITTED. */
function laneTenant(int $botNumber, string $token): array
{
    if (DB::connection('pgsql')->transactionLevel() === 0) {
        DB::connection('pgsql')->beginTransaction();
    }

    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => $botNumber, 'username' => 'fixture_lane_bot_'.$botNumber,
        'display_name' => 'Fixture Lane Bot', 'bot_token' => $token, 'mode' => 'direct',
    ]);
    $customerId = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customerId, 'tenant_id' => $tenant->identifier(), 'created_source' => 'telegram', 'language' => 'en']);
    $conversation = Conversation::query()->create([
        'customer_id' => $customerId, 'channel' => 'telegram', 'channel_ref_id' => $bot->id,
        'external_chat_id' => (string) $botNumber,
    ]);
    $message = app(ComposeOutbound::class)->compose($conversation, 'system', null, 'text', 'reply from bot '.$botNumber);
    commitFixtures();

    return [$tenant, $message->identifier()];
}

function laneDeliveryState(Tenant $tenant, string $messageId): ?string
{
    return DB::connection('pgsql_platform')->table('messages')
        ->where('tenant_id', $tenant->identifier())->where('id', $messageId)->value('delivery_state');
}

/** @param list<Tenant> $tenants */
function forgetLaneTenants(array $tenants): void
{
    $ids = array_map(static fn (Tenant $tenant): string => $tenant->identifier(), $tenants);
    DB::connection('pgsql_platform')->table('telegram_bots')->whereIn('tenant_id', $ids)->delete();
    cleanupTenants($ids);
}

it('serves every active tenant, picks up a NEW one without a restart, revives a dead worker, drops a paused tenant, and stops clean', function (): void {
    Http::delete('http://mock-telegram:8081/_recorded');
    $tenants = [];
    [$first, $firstReply] = laneTenant(8144039001, '8144039001:FAKECREDaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
    $tenants[] = $first;
    $supervisor = startLaneProcess(['lanes:supervise', '--interval=1'], ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081']);

    try {
        // The reply that used to stay `queued` for ever leaves on its own.
        eventually(fn (): bool => laneDeliveryState($first, $firstReply) === 'sent', 'the first tenant\'s reply is sent', $supervisor);
        expect(laneWorkerPids($first->identifier()))->toHaveCount(1);

        // A tenant created while the service is running.
        [$second, $secondReply] = laneTenant(8144039002, '8144039002:FAKECREDbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $tenants[] = $second;
        eventually(fn (): bool => laneDeliveryState($second, $secondReply) === 'sent', 'a new tenant is served without a restart', $supervisor);

        // Each reply left once, through its own tenant's bot.
        $sends = array_map(
            static fn (array $call): string => $call['token'].' '.$call['params']['text'],
            array_values(array_filter(Http::get('http://mock-telegram:8081/_recorded')->json('calls'), static fn (array $call): bool => $call['method'] === 'sendMessage')),
        );
        expect($sends)->toBe([
            '8144039001:FAKECREDaaaaaaaaaaaaaaaaaaaaaaaaaaaa reply from bot 8144039001',
            '8144039002:FAKECREDbbbbbbbbbbbbbbbbbbbbbbbbbbbb reply from bot 8144039002',
        ]);

        // A crash: only that tenant's worker is replaced.
        [$firstPid] = laneWorkerPids($first->identifier());
        [$secondPid] = laneWorkerPids($second->identifier());
        posix_kill($secondPid, SIGKILL);
        eventually(function () use ($second, $secondPid): bool {
            $pids = laneWorkerPids($second->identifier());

            return count($pids) === 1 && $pids[0] !== $secondPid;
        }, 'the killed worker is replaced', $supervisor);
        expect(laneWorkerPids($first->identifier()))->toBe([$firstPid], 'one tenant\'s crash restarted another tenant\'s worker');

        // Only `active` allows outbound sends.
        DB::connection('pgsql')->beginTransaction();
        asTenant($first, fn () => app(TenantLifecycle::class)->transition($first->refresh(), TenantState::Suspended, AuditActor::System, reason: 'fixture pause'));
        commitFixtures();
        eventually(fn (): bool => laneWorkerPids($first->identifier()) === [], 'the suspended tenant\'s worker stops', $supervisor);
        expect(laneWorkerPids($second->identifier()))->toHaveCount(1);

        // A deploy.
        $supervisor->signal(SIGTERM);
        expect($supervisor->wait())->toBe(0)
            ->and(laneWorkerPids($second->identifier()))->toBe([], 'a worker outlived its supervisor');
    } finally {
        $supervisor->stop(10);
        forgetLaneTenants($tenants);
    }
});

it('one worker per tenant is enforced: a second lanes:work refuses to start, and a killed one leaves nothing locked', function (): void {
    [$tenant] = laneTenant(8144039003, '8144039003:FAKECREDcccccccccccccccccccccccccccc');
    $env = ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081'];
    // This tenant's lock in this database only: pg_locks shows the locks of every database on the server.
    $held = static fn (): bool => DB::connection('pgsql_platform')->table('pg_locks')->where('locktype', 'advisory')->where('classid', 0x6C616E65)
        ->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database())')
        ->whereRaw('objid = hashtext(?)::oid', [$tenant->identifier()])
        ->exists();
    $first = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], $env);

    try {
        eventually($held, 'the first worker takes its lock', $first);

        $second = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier(), '--once'], $env);
        expect($second->wait())->toBe(1)
            ->and($second->getOutput())->toContain('another worker already serves tenant');

        $first->signal(SIGKILL);
        eventually(fn (): bool => ! $held(), 'a killed worker releases its lock', $first);
        $third = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier(), '--once'], $env);
        expect($third->wait())->toBe(0);
    } finally {
        $first->stop(5);
        forgetLaneTenants([$tenant]);
    }
});

it('waits instead of dying while the database is not there yet, and still stops clean', function (): void {
    $supervisor = startLaneProcess(['lanes:supervise', '--interval=1'], ['DB_DATABASE' => 'na_no_such_database_test']);

    try {
        eventually(fn (): bool => str_contains($supervisor->getOutput(), 'not readable yet'), 'the supervisor says it is waiting', $supervisor);
        sleep(2);
        expect($supervisor->isRunning())->toBeTrue();
        $supervisor->signal(SIGTERM);
        expect($supervisor->wait())->toBe(0);
    } finally {
        $supervisor->stop(5);
    }
});

it('the stack starts it: compose.yaml runs lanes:supervise, keeps it alive, checks its health', function (): void {
    /** @var array{services: array<string, array<string, mixed>>} $stack */
    $stack = Yaml::parseFile(base_path('docker/compose.yaml'));
    $service = $stack['services']['lanes'] ?? [];

    expect($service['command'] ?? null)->toBe(['php', 'artisan', 'lanes:supervise'])
        ->and($service['restart'] ?? null)->toBe('unless-stopped')
        ->and(implode(' ', $service['healthcheck']['test'] ?? []))->toContain('lanes[:]supervise');

    // Two supervisors would fight over the tenants; the harness overlay must not add one.
    $overlay = (string) file_get_contents(base_path('docker/compose.harness.yaml'));
    expect(preg_match('/^\s+(command|entrypoint):.*lanes/m', $overlay))->toBe(0);
});

it('SS-04/ADR 0025: a worker killed in mid-send — the next worker never sends that message again, and the lane moves on', function (): void {
    Http::delete('http://mock-telegram:8081/_recorded');
    [$tenant, $lost] = laneTenant(8144039004, '8144039004:FAKECREDdddddddddddddddddddddddddddd');
    $work = ['lanes:work', '--tenant='.$tenant->identifier()];

    // A Telegram that takes the message and never answers.
    $silent = new Process(['php', base_path('tests/Support/Telegram/failing-peer.php'), 'silent'], timeout: 60);
    $silent->start();
    $silent->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
    $first = startLaneProcess($work, ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081', 'TELEGRAM_EGRESS_PROXY' => 'http://'.strtok($silent->getOutput(), "\n")]);
    $next = null;

    try {
        eventually(fn (): bool => str_contains($silent->getOutput(), 'arrived POST'), 'the message is on its way to Telegram', $first);
        $first->signal(SIGKILL);
        $first->wait();
        expect(laneDeliveryState($tenant, $lost))->toBe('sending', 'the crash this test needs did not happen');

        // A second reply waits behind it.
        DB::connection('pgsql')->beginTransaction();
        bindTenant($tenant);
        $behind = app(ComposeOutbound::class)->compose(Conversation::query()->sole(), 'system', null, 'text', 'the reply behind')->identifier();
        commitFixtures();

        // Still inside the time a live send may take: hands off.
        $next = startLaneProcess($work, ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081']);
        sleep(2);
        expect(laneDeliveryState($tenant, $lost))->toBe('sending')
            ->and(laneDeliveryState($tenant, $behind))->toBe('queued', 'a reply overtook the undecided one');

        // The minute passes (the row is made older; the RUNNING worker must notice by its timer).
        DB::connection('pgsql_platform')->table('messages')->where('tenant_id', $tenant->identifier())->where('id', $lost)
            ->update(['updated_at' => DB::raw("now() - interval '61 seconds'")]);
        eventually(fn (): bool => laneDeliveryState($tenant, $behind) === 'sent', 'the lane moves again', $next);

        $row = DB::connection('pgsql_platform')->table('messages')->where('tenant_id', $tenant->identifier())->where('id', $lost)->first();
        expect($row->delivery_state)->toBe('failed_final')
            ->and(json_decode($row->delivery_error, true)['reason'])->toBe('delivery_unknown');

        $texts = array_column(array_column(array_filter(Http::get('http://mock-telegram:8081/_recorded')->json('calls'), static fn (array $call): bool => $call['method'] === 'sendMessage'), 'params'), 'text');
        expect($texts)->toBe(['the reply behind'], 'the lost message was sent a second time')
            ->and(substr_count($silent->getOutput(), 'arrived POST'))->toBe(1);
    } finally {
        $first->stop(1);
        $next?->stop(5);
        $silent->stop(1);
        forgetLaneTenants([$tenant]);
    }
});

it('FR-13: a worker told to stop while a send is on its way writes the answer down first: one try, counted, tried again later', function (): void {
    [$tenant, $reply] = laneTenant(8144039005, '8144039005:FAKECREDeeeeeeeeeeeeeeeeeeeeeeeeeeee');
    $peer = new Process(['php', base_path('tests/Support/Telegram/failing-peer.php'), 'late502'], timeout: 60);
    $peer->start();
    $peer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
    $worker = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], [
        'TELEGRAM_API_BASE' => 'http://mock-telegram:8081', 'TELEGRAM_EGRESS_PROXY' => 'http://'.strtok($peer->getOutput(), "\n"),
    ]);

    try {
        eventually(fn (): bool => str_contains($peer->getOutput(), 'arrived POST'), 'the reply is on its way to Telegram', $worker);
        expect(laneDeliveryState($tenant, $reply))->toBe('sending');
        $worker->signal(SIGTERM);
        expect($worker->wait())->toBe(0);

        $row = DB::connection('pgsql_platform')->table('messages')->where('tenant_id', $tenant->identifier())->where('id', $reply)->first();
        $error = json_decode($row->delivery_error, true);
        expect($row->delivery_state)->toBe('failed_retryable')
            ->and($error['reason'])->toBe('channel_unavailable')
            ->and($error['attempts'])->toBe(1)
            ->and($error)->toHaveKey('next_attempt_at')
            ->and(substr_count($peer->getOutput(), 'arrived POST'))->toBe(1);
    } finally {
        $worker->stop(5);
        $peer->stop(1);
        forgetLaneTenants([$tenant]);
    }
});

it('SS-04, FR-13: a worker told to stop does not begin the send of the next chat', function (): void {
    [$tenant, $first] = laneTenant(8144039006, '8144039006:FAKECREDffffffffffffffffffffffffffff');
    DB::connection('pgsql')->beginTransaction();
    bindTenant($tenant);
    $conversation = Conversation::query()->sole();
    $other = app(App\Domain\Conversations\Storage\ConversationRepository::class)->findOrCreateForInbound($conversation->channel, $conversation->channel_ref_id, '8144039907', $conversation->customer_id);
    $second = app(ComposeOutbound::class)->compose($other, 'system', null, 'text', 'the reply of another chat')->identifier();
    commitFixtures();
    $peer = new Process(['php', base_path('tests/Support/Telegram/failing-peer.php'), 'late502'], timeout: 60);
    $peer->start();
    $peer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
    $worker = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], [
        'TELEGRAM_API_BASE' => 'http://mock-telegram:8081', 'TELEGRAM_EGRESS_PROXY' => 'http://'.strtok($peer->getOutput(), "\n"),
    ]);

    try {
        eventually(fn (): bool => str_contains($peer->getOutput(), 'arrived POST'), 'a reply is on its way to Telegram', $worker);
        $worker->signal(SIGTERM);
        expect($worker->wait())->toBe(0);

        $states = [laneDeliveryState($tenant, $first), laneDeliveryState($tenant, $second)];
        sort($states);
        expect($states)->toBe(['failed_retryable', 'queued'])
            ->and(substr_count($peer->getOutput(), 'arrived POST'))->toBe(1);
    } finally {
        $worker->stop(5);
        $peer->stop(1);
        forgetLaneTenants([$tenant]);
    }
});
