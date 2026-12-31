<?php

declare(strict_types=1);

use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Models\Conversation;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Network\DeadLine;

/*
|--------------------------------------------------------------------------
| `lanes:work` and its lock when the database session is replaced (ADR 0024)
|--------------------------------------------------------------------------
|
| The lock lives as long as the session. A worker whose session was replaced asks for the lock
| again before it touches the next lane; it goes on with it, or it ends and the supervisor
| starts a new one. Real processes; the helpers are those of LaneSupervisorTest (run the folder).
|
*/

const LANE_LOCK = 0x6C616E65;

/** The database session that holds this tenant's lane lock, or null. */
function laneLockSession(Tenant $tenant): ?int
{
    $pid = DB::connection('pgsql_platform')->table('pg_locks')->where('locktype', 'advisory')->where('classid', LANE_LOCK)
        ->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database())')
        ->whereRaw('objid = hashtext(?)::oid', [$tenant->identifier()])->where('granted', true)->value('pid');

    return is_numeric($pid) ? (int) $pid : null;
}

/** End the session under the worker while the worker stands still, then do this, then let it go on. */
function replaceLaneSession(Tenant $tenant, int $workerPid, Closure $meanwhile): void
{
    posix_kill($workerPid, SIGSTOP);
    try {
        // The application role may end its own sessions; five seconds is the longest it waits for the end.
        expect(DB::connection('pgsql')->scalar('SELECT pg_terminate_backend(?, 5000)', [laneLockSession($tenant)]))->toBeTrue();
        $meanwhile();
    } finally {
        posix_kill($workerPid, SIGCONT);
    }
}

function laneReply(Tenant $tenant, string $body): string
{
    DB::connection('pgsql')->beginTransaction();
    bindTenant($tenant);
    $id = app(ComposeOutbound::class)->compose(Conversation::query()->sole(), 'system', null, 'text', $body)->identifier();
    commitFixtures();

    return $id;
}

/** @return list<string> */
function laneTextsAtTelegram(): array
{
    return array_values(array_map(
        static fn (array $call): string => $call['params']['text'],
        array_filter(Http::get('http://mock-telegram:8081/_recorded')->json('calls'), static fn (array $call): bool => $call['method'] === 'sendMessage'),
    ));
}

it('another one has the lock by then: the worker ends without a send, and the supervisor starts a new one that sends once', function (): void {
    Http::delete('http://mock-telegram:8081/_recorded');
    [$tenant, $first] = laneTenant(8144039011, '8144039011:FAKECREDaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
    $supervisor = startLaneProcess(['lanes:supervise', '--interval=1'], ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081']);
    $platform = DB::connection('pgsql_platform');
    $lock = [LANE_LOCK, $tenant->identifier()];

    try {
        eventually(fn (): bool => laneDeliveryState($tenant, $first) === 'sent', 'the worker sends', $supervisor);
        [$worker] = laneWorkerPids($tenant->identifier());

        $reply = null;
        replaceLaneSession($tenant, $worker, function () use ($platform, $lock, $tenant, &$reply): void {
            expect($platform->scalar('SELECT pg_try_advisory_lock(?, hashtext(?))', $lock))->toBeTrue();
            $reply = laneReply($tenant, 'the reply that waits');
        });

        eventually(fn (): bool => str_contains($supervisor->getOutput(), sprintf('worker for tenant %s exited (1)', $tenant->identifier())), 'the worker ends with exit code 1', $supervisor);
        expect($supervisor->getOutput())->toContain('the lock is held by another worker now')
            ->and(laneDeliveryState($tenant, $reply))->toBe('queued', 'a worker without its lock sent a reply')
            ->and(laneTextsAtTelegram())->toBe(['reply from bot 8144039011']);

        $platform->scalar('SELECT pg_advisory_unlock(?, hashtext(?))', $lock);
        eventually(fn (): bool => laneDeliveryState($tenant, $reply) === 'sent', 'a new worker sends it', $supervisor);
        expect(laneTextsAtTelegram())->toBe(['reply from bot 8144039011', 'the reply that waits'])
            ->and(laneWorkerPids($tenant->identifier()))->toHaveCount(1)->not->toContain($worker);
    } finally {
        $platform->select('SELECT pg_advisory_unlock_all()');
        $supervisor->stop(10);
        forgetLaneTenants([$tenant]);
    }
});

it('a worker with nothing to send notices it as well', function (): void {
    [$tenant, $first] = laneTenant(8144039013, '8144039013:FAKECREDcccccccccccccccccccccccccccc');
    $worker = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081']);
    $platform = DB::connection('pgsql_platform');

    try {
        eventually(fn (): bool => laneDeliveryState($tenant, $first) === 'sent', 'the worker sends', $worker);
        replaceLaneSession($tenant, (int) $worker->getPid(), function () use ($platform, $tenant): void {
            expect($platform->scalar('SELECT pg_try_advisory_lock(?, hashtext(?))', [LANE_LOCK, $tenant->identifier()]))->toBeTrue();
        });
        // Before its next look for replies that a dead worker left behind (every ten seconds).
        eventually(fn (): bool => ! $worker->isRunning(), 'the worker ends', $worker);
        expect($worker->getExitCode())->toBe(1);
    } finally {
        $platform->select('SELECT pg_advisory_unlock_all()');
        $worker->stop(5);
        forgetLaneTenants([$tenant]);
    }
});

it('ADR 0052: a worker whose line to the database dies ends without a send; the next one waits until the server lets go, about half a minute, and sends once', function (): void {
    Http::delete('http://mock-telegram:8081/_recorded');
    DeadLine::say('clean');
    [$tenant, $first] = laneTenant(8144039014, '8144039014:FAKECREDdddddddddddddddddddddddddddd');
    $command = ['lanes:work', '--tenant='.$tenant->identifier()];
    $telegram = ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081'];
    $worker = startLaneProcess($command, $telegram + DeadLine::SHORT);
    $next = null;

    try {
        eventually(fn (): bool => laneDeliveryState($tenant, $first) === 'sent', 'the worker sends', $worker);
        DeadLine::say('die');
        $reply = laneReply($tenant, 'the reply that waits');

        eventually(fn (): bool => ! $worker->isRunning(), 'the worker ends', $worker);
        expect($worker->getExitCode())->not->toBe(0)
            ->and(laneDeliveryState($tenant, $reply))->toBe('queued')
            ->and(laneLockSession($tenant))->not->toBeNull(); // the server has not noticed yet

        $refused = startLaneProcess([...$command, '--once'], $telegram);
        expect($refused->wait())->toBe(1)->and($refused->getOutput())->toContain('refusing to send twice');

        // The server notices by itself; the other workers of this lane keep out until then.
        for ($i = 0; laneLockSession($tenant) !== null && $i < 200; $i++) {
            usleep(200_000);
        }
        expect(laneLockSession($tenant))->toBeNull('the server still holds the lock of the dead worker');
        $next = startLaneProcess($command, $telegram);
        eventually(fn (): bool => laneDeliveryState($tenant, $reply) === 'sent', 'a new worker sends it', $next);
        expect(laneTextsAtTelegram())->toBe(['reply from bot 8144039014', 'the reply that waits']);
    } finally {
        DeadLine::say('clean');
        $worker->stop(5);
        $next?->stop(5);
        forgetLaneTenants([$tenant]);
    }
});

it('nobody took the lock: the same worker takes it again, each time, and goes on', function (): void {
    Http::delete('http://mock-telegram:8081/_recorded');
    [$tenant, $first] = laneTenant(8144039012, '8144039012:FAKECREDbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
    $worker = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], ['TELEGRAM_API_BASE' => 'http://mock-telegram:8081']);

    try {
        eventually(fn (): bool => laneDeliveryState($tenant, $first) === 'sent', 'the worker sends', $worker);
        foreach (['after the first time', 'after the second time'] as $body) {
            $session = laneLockSession($tenant);
            $reply = null;
            replaceLaneSession($tenant, (int) $worker->getPid(), function () use ($tenant, $body, &$reply): void {
                $reply = laneReply($tenant, $body);
            });
            eventually(fn (): bool => laneDeliveryState($tenant, $reply) === 'sent', $body, $worker);
            expect(laneLockSession($tenant))->not->toBeNull('the worker goes on without its lock')->not->toBe($session);
        }
        expect(laneTextsAtTelegram())->toBe(['reply from bot 8144039012', 'after the first time', 'after the second time']);

        $worker->signal(SIGTERM);
        expect($worker->wait())->toBe(0)->and(laneLockSession($tenant))->toBeNull();
    } finally {
        $worker->stop(5);
        forgetLaneTenants([$tenant]);
    }
});
