<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

/** Are the background processes alive and keeping up? (ADR 0026, Doc 01 T-03.) */
final class ProcessChecks
{
    private const BACKLOG_WARN = 100;

    private const BACKLOG_PROBLEM = 1000;

    /** name → [seconds without a sign of life, what to do] */
    private const HEARTBEATS = [
        Heartbeat::RELAY => [60, 'Nothing moves from one step to the next without it. Start exactly one process: php artisan outbox:relay'],
        Heartbeat::LANES => [60, 'No reply reaches a customer without it. Start exactly one process: php artisan lanes:supervise'],
        Heartbeat::SCHEDULER => [180, 'Timers and clean-up do not run without it. Turn on the scheduler on one cluster only.'],
    ];

    /**
     * Without these nothing moves at all: what `/health/platform` asks (PlatformHealth).
     *
     * @return list<Check>
     */
    public function vital(): array
    {
        $checks = [new Check('workers (Horizon)', $this->horizon(...), 'Could not ask Horizon. Check the "queue cache" line above.')];

        foreach (self::HEARTBEATS as $name => [$limit, $todo]) {
            $checks[] = new Check($name, static fn (): string => self::alive($name, $limit, $todo), 'Could not read its sign of life. Check the "queue cache" line above.');
        }

        return [...$checks, new Check('waiting events', $this->outbox(...), 'Could not count them. Check the database lines above.')];
    }

    /** @return list<Check> */
    public function all(): array
    {
        return [
            ...$this->vital(),
            new Check('waiting jobs', $this->backlog(...), 'Could not count them. Check the "queue cache" line above.'),
            new Check('failed jobs', $this->failedJobs(...), 'Could not count them. Check the database lines above.'),
        ];
    }

    private static function alive(string $name, int $limit, string $todo): string
    {
        $age = Heartbeat::age($name);

        if ($age === null) {
            throw Finding::problem("It is not running. {$todo}");
        }
        if ($age > $limit) {
            throw Finding::problem("It stopped about {$age} seconds ago. {$todo}");
        }

        return "running (last sign of life {$age} seconds ago)";
    }

    private function horizon(): string
    {
        if (app(MasterSupervisorRepository::class)->all() === []) {
            throw Finding::problem('Horizon is not running, so no work is done. Start exactly one process: php artisan horizon');
        }

        $running = [];
        foreach (app(SupervisorRepository::class)->all() as $supervisor) {
            if (is_object($supervisor) && is_string($supervisor->name ?? null)) {
                $running[] = substr((string) strrchr($supervisor->name, ':'), 1);
            }
        }
        $missing = array_diff(array_keys(config()->array('horizon.defaults')), $running);
        if ($missing !== []) {
            throw Finding::problem('These worker groups are not running: '.implode(', ', $missing).'. Look at the worker\'s log and its memory.');
        }

        return count($running).' worker groups running';
    }

    private function outbox(): string
    {
        $row = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor reads the outbox lag',
            static fn (): array => (array) DB::connection(PlatformConnection::NAME)->selectOne(
                'SELECT count(*) AS waiting, coalesce(extract(epoch FROM clock_timestamp() - min(occurred_at)), 0)::int AS oldest FROM outbox WHERE relayed_at IS NULL',
            ),
        );
        $waiting = is_numeric($row['waiting'] ?? null) ? (int) $row['waiting'] : 0;
        $oldest = is_numeric($row['oldest'] ?? null) ? (int) $row['oldest'] : 0;

        if ($waiting > 0 && $oldest > 60) {
            throw Finding::problem("{$waiting} event(s) are stuck, the oldest for {$oldest} seconds. The event relay is stopped or too slow.");
        }

        return "{$waiting} waiting";
    }

    private function backlog(): string
    {
        // No worker group reads `default`; whatever lands there waits for ever, so look.
        $names = ['default'];
        foreach (config()->array('horizon.defaults') as $supervisor) {
            $queues = is_array($supervisor) ? ($supervisor['queue'] ?? []) : [];
            $names = [...$names, ...array_filter(is_array($queues) ? $queues : [], is_string(...))];
        }

        $total = 0;
        $worst = 0;
        $long = [];
        foreach (array_unique($names) as $name) {
            $size = Queue::connection('redis')->size($name);
            $total += $size;
            $worst = max($worst, $size);
            if ($size >= self::BACKLOG_WARN) {
                $long[] = "{$name} ({$size})";
            }
        }

        if ($worst >= self::BACKLOG_PROBLEM) {
            throw Finding::problem('Work is piling up: '.implode(', ', $long).'. The workers are stopped or too slow.');
        }
        if ($long !== []) {
            throw Finding::warning('Long lines: '.implode(', ', $long).'. Look again in a few minutes.');
        }

        return "{$total} waiting in all lines";
    }

    private function failedJobs(): string
    {
        $count = DB::table('failed_jobs')->where('failed_at', '>', DB::raw("now() - interval '24 hours'"))->count();

        return $count === 0
            ? 'none in the last 24 hours'
            : throw Finding::warning("{$count} job(s) failed in the last 24 hours. To see which: php artisan queue:failed");
    }
}
