<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

/** Are the background processes alive and keeping up? (ADR 0026, Doc 01 T-03.) */
final class ProcessChecks
{
    private const BACKLOG_WARN = 100;

    /** name → [seconds without a sign of life, what to do] */
    private const HEARTBEATS = [
        Heartbeat::RELAY => [60, 'Nothing moves from one step to the next without it. Start exactly one process: php artisan outbox:relay'],
        Heartbeat::LANES => [60, 'No reply reaches a customer without it. Start exactly one process: php artisan lanes:supervise'],
        Heartbeat::SCHEDULER => [180, 'Timers and clean-up do not run without it. Turn on the scheduler on one cluster only.'],
    ];

    /**
     * Is the platform moving now? What `/health/platform` asks (PlatformHealth), so nothing that
     * waits for a person belongs here: one lost message must not say "bad" for a day.
     *
     * @return list<Check>
     */
    public function moving(): array
    {
        return [
            new Check('fast cache', static fn (): string => is_string($pong = Redis::connection('volatile')->command('ping')) ? $pong : 'answers', ''),
            ...$this->running(),
            new Check('events move', $this->eventsMove(...), ''),
            new Check('saving', static function (): string {
                WriteProbe::small();

                return 'works';
            }, ''),
        ];
    }

    /**
     * Without these nothing moves at all.
     *
     * @return list<Check>
     */
    private function running(): array
    {
        $checks = [new Check('workers (Horizon)', $this->horizon(...), 'Could not ask Horizon. Check the "queue cache" line above.')];

        foreach (self::HEARTBEATS as $name => [$limit, $todo]) {
            $checks[] = new Check($name, static fn (): string => self::alive($name, $limit, $todo), 'Could not read its sign of life. Check the "queue cache" line above.');
        }

        return $checks;
    }

    /** @return list<Check> */
    public function all(): array
    {
        return [
            ...$this->running(),
            new Check('waiting events', $this->outbox(...), 'Could not count them. Check the database lines above.'),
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

        [$started, $over] = Limits::startedOver('events');
        if ($waiting > 0 && $oldest > $started) {
            throw Finding::problem("{$waiting} event(s) are stuck, the oldest for {$oldest} seconds. The event relay is stopped or too slow.");
        }
        if ($waiting > 0 && $oldest > $over) {
            throw Finding::unclear("{$waiting} event(s) wait, the oldest for {$oldest} seconds. Look again in a minute.");
        }

        return "{$waiting} waiting";
    }

    /**
     * The relay takes events in the order of their ids, and goes past one that it cannot read
     * (OutboxRelay::relayOne). So only an event with nothing relayed after it means a standstill,
     * also when it is the only one: nobody can tell that from a relay that fails at everything.
     */
    private function eventsMove(): string
    {
        try {
            $stands = PlatformConnection::run(
                PlatformActor::PlatformConsole,
                'Doc 18 FR-04: /health/platform asks if events move',
                static fn (): mixed => DB::connection(PlatformConnection::NAME)->scalar(<<<'SQL'
                    SELECT EXISTS (
                        SELECT 1 FROM outbox w
                         WHERE w.relayed_at IS NULL AND w.occurred_at < clock_timestamp() - make_interval(secs => ?)
                           AND NOT EXISTS (SELECT 1 FROM outbox r WHERE r.id > w.id AND r.relayed_at IS NOT NULL))
                    SQL, [Limits::startedOver('events')[0]]),
            );
        } finally {
            // Or each web worker would keep one session open that no company rule holds (as CatalogBootCheck).
            if (DB::connection(PlatformConnection::NAME)->transactionLevel() === 0) {
                DB::disconnect(PlatformConnection::NAME);
            }
        }

        return $stands === true ? throw Finding::problem('Events are stuck.') : 'yes';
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

        [$started, $over] = Limits::startedOver('jobs');
        if ($worst >= $started) {
            throw Finding::problem('Work is piling up: '.implode(', ', $long).'. The workers are stopped or too slow.');
        }
        if ($worst >= $over) {
            throw Finding::unclear('Very long lines: '.implode(', ', $long).'. Look again in a minute.');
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
