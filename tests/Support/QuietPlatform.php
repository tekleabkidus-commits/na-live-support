<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Operations\Heartbeat;
use App\Support\Operations\PlatformHealth;
use App\Support\Operations\Uptime;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;

/**
 * A platform on which every process runs, in Redis databases of its own: the stack's real relay,
 * lanes and scheduler write their signs of life every few seconds, and a test that takes one away
 * must not get it back from them.
 */
final class QuietPlatform
{
    private const DATABASE = 9;

    public static function start(): void
    {
        self::use();
        foreach (['durable', 'volatile'] as $store) {
            Redis::connection($store)->command('flushdb');
        }
        Heartbeat::reset();
        foreach ([Heartbeat::RELAY, Heartbeat::LANES, Heartbeat::SCHEDULER] as $name) {
            Heartbeat::beat($name);
        }
        PlatformHealth::reset();
    }

    /** The platform that start() made, from another process. */
    public static function use(): void
    {
        config(['database.redis.durable.database' => self::DATABASE, 'database.redis.volatile.database' => self::DATABASE]);
        self::reconnect();
        self::runningFor(3600);

        app()->instance(MasterSupervisorRepository::class, \Mockery::mock(MasterSupervisorRepository::class, ['all' => [(object) ['name' => 'fixture']]]));
        $supervisors = array_map(static fn (string $name): object => (object) ['name' => 'fixture:'.$name], array_keys(config()->array('horizon.defaults')));
        app()->instance(SupervisorRepository::class, \Mockery::mock(SupervisorRepository::class, ['all' => $supervisors]));
    }

    /** After a change of the Redis settings. */
    public static function reconnect(): void
    {
        Redis::clearResolvedInstance('redis');
        app()->forgetInstance('redis');
        app('cache')->forgetDriver();
    }

    public static function runningFor(?float $seconds): void
    {
        app()->instance(Uptime::class, new class($seconds) extends Uptime
        {
            public function __construct(private readonly ?float $age) {}

            public function seconds(): ?float
            {
                return $this->age;
            }
        });
    }
}
