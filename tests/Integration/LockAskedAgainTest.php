<?php

declare(strict_types=1);

use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Sms/PipelineSupport.php';

/*
|--------------------------------------------------------------------------
| A walk over the tenants asks for its lock again when its session was replaced
|--------------------------------------------------------------------------
|
| Three commands that run alone (RunsAlone) go on after a tenant that failed. Their lock lives as
| long as the database session. Before each tenant they look whether the session is still the one
| that has the lock: if not, they ask again, and without the lock they end. The helpers are those
| of ScheduledRunsAloneTest (run the folder).
|
*/

const WALKS = ['telegram:window-sweep', 'telegram:health-poll', 'sms:circuit-probe'];

/** The query of the work itself, once per tenant. */
const WALK_QUERY = [
    'telegram:window-sweep' => '/^select "channel", "channel_ref_id", "reply_window_expires_at"/',
    'telegram:health-poll' => '/^select "health_status" from "telegram_bots"/',
    'sms:circuit-probe' => '/^select \* from "sms_gateways" where "circuit_state"/',
];

/** Tenants with work for this command, in the order of the walk. @return list<string> */
function walkTenants(string $command, int $count): array
{
    $tenants = [];
    for ($i = 0; $i < $count; $i++) {
        if ($command === 'sms:circuit-probe') {
            $tenant = activateTenant(createTenant());
            bindTenant($tenant);
            $gateway = app(FixtureGatewaySeeder::class)->seed('00000000-0000-7000-8000-0000000000aa')['geezsms'];
            commitFixtures();
            $platform = DB::connection('pgsql_platform');
            $platform->table('sms_gateways')->insert([
                'id' => (string) Str::uuid7(), 'name' => 'Fixture Walk Gateway', 'circuit_state' => 'open', 'health' => 'down',
                'circuit_opened_at' => DB::raw("clock_timestamp() - interval '5 minutes'"),
            ] + (array) $platform->table('sms_gateways')->where('id', $gateway->identifier())->first());
            $tenants[] = $tenant->identifier();

            continue;
        }
        $scene = windowEndingIn($command === 'telegram:window-sweep' ? '1 second' : '1 day');
        if ($command === 'telegram:health-poll') {
            DB::table('telegram_bots')->where('id', $scene['bot'])->update(['health_status' => 'down']);
        }
        $tenants[] = $scene['tenant'];
    }
    commitFixtures();
    if ($command === 'telegram:window-sweep') {
        DB::select('SELECT pg_sleep(1.1)'); // every window has ended
    }
    if ($command === 'telegram:health-poll') {
        config(['telegram.api_base' => 'http://mock-telegram:8081']);
        app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
        app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    }
    sort($tenants);

    return $tenants;
}

/** How often the command did its work for this tenant. */
function walkDone(string $command, string $tenant): int
{
    return match ($command) {
        'telegram:window-sweep' => outboxCount($tenant, 'telegram.window.expired'),
        'telegram:health-poll' => outboxCount($tenant, 'channel.health.changed'),
        default => DB::connection('pgsql_platform')->table('audit_log')->where('tenant_id', $tenant)->where('action_key', 'sms.gateway.circuit_changed')->count(),
    };
}

/**
 * Run the walk; at the first query of the work of each tenant, do what the test names for it.
 *
 * @param  array<string, Closure(): void>  $at
 * @return array{exit: int, output: string, warnings: list<string>, asked: int}
 */
function walkWith(string $command, array $at): array
{
    $warnings = [];
    $asked = 0;
    Log::listen(static function ($line) use (&$warnings): void {
        if (($line->context['metric'] ?? null) === 'scheduler.lock_lost') {
            $warnings[] = $line->message;
        }
    });
    DB::listen(static function ($event) use ($command, &$at, &$asked): void {
        if (str_contains($event->sql, 'pg_try_advisory_lock') && $event->connectionName === 'pgsql') {
            $asked++;
        }
        $tenant = app(TenantContext::class)->tenantIdOrNull();
        if ($tenant !== null && isset($at[$tenant]) && preg_match(WALK_QUERY[$command], $event->sql) === 1) {
            $do = $at[$tenant];
            unset($at[$tenant]);
            $do();
        }
    });
    $exit = asPlatformWorker(static fn (): int => Artisan::call($command));
    expect($at)->toBe([], 'a tenant was never worked on');

    return ['exit' => $exit, 'output' => Artisan::output(), 'warnings' => $warnings, 'asked' => $asked];
}

/** End the session of the walk, as a restart of the database does. */
function endWalkSession(): void
{
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    $session = DB::connection('pgsql')->getPdo()->query('SELECT pg_backend_pid()')->fetchColumn();
    expect(DB::connection('pgsql_second')->scalar('SELECT pg_terminate_backend(?, 5000)', [$session]))->toBeTrue();
}

function walkLockIsFree(string $command): bool
{
    return (bool) DB::connection('pgsql_platform')->scalar('SELECT pg_try_advisory_xact_lock(?, hashtext(?))', [0x73776570, $command]);
}

afterEach(function (): void {
    DB::connection('pgsql_platform')->select('SELECT pg_advisory_unlock_all()');
    DB::purge('pgsql_second');
});

it('another run has the lock by then: the walk ends there, says so, and leaves the other tenants alone', function (string $command): void {
    [$first, $second, $third] = $tenants = walkTenants($command, 3);
    try {
        $r = walkWith($command, [
            $first => endWalkSession(...), // the lock comes back
            $second => static function () use ($command): void { // and goes again: another run has it
                endWalkSession();
                expect(DB::connection('pgsql_platform')->scalar('SELECT pg_try_advisory_lock(?, hashtext(?))', [0x73776570, $command]))->toBeTrue();
            },
        ]);

        expect(walkDone($command, $third))->toBe(0, 'the walk went on without its lock')
            ->and($r['exit'])->toBe(1)
            ->and($r['output'])->toContain('another run has the lock now')
            ->and($r['warnings'])->toHaveCount(1);
    } finally {
        cleanupTenants($tenants);
    }
})->with(WALKS);

it('nobody took the lock: the walk has it again for the other tenants, and gives it back once', function (string $command): void {
    [$first, $second, $third] = $tenants = walkTenants($command, 3);
    $beside = null;
    try {
        $r = walkWith($command, [$first => endWalkSession(...), $second => static function () use ($command, &$beside): void {
            $beside = anotherRun($command)->getOutput();
        }]);

        expect($beside)->toContain('is already running')
            ->and(walkDone($command, $second))->toBe(1)
            ->and(walkDone($command, $third))->toBe(1)
            ->and($r['asked'])->toBe(2, 'it asks once more for the one replaced session, not for every tenant')
            ->and($r['warnings'])->toBe([])
            ->and(walkLockIsFree($command))->toBeTrue();
    } finally {
        cleanupTenants($tenants);
    }
})->with(WALKS);

it('the session stays: the walk asks for the lock once, and it is free afterwards', function (string $command): void {
    $tenants = walkTenants($command, 3);
    try {
        $r = walkWith($command, []);

        expect($r['asked'])->toBe(1)
            ->and($r['exit'])->toBe(0)
            ->and(array_map(static fn (string $t): int => walkDone($command, $t), $tenants))->toBe([1, 1, 1])
            ->and(walkLockIsFree($command))->toBeTrue();
    } finally {
        cleanupTenants($tenants);
    }
})->with(WALKS);
