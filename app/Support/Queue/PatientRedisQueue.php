<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\RedisJob;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\RedisQueue;
use Throwable;

/**
 * Horizon's queue, and one more door: a job whose database is away goes back to the place it was taken from, with
 * the number of tries it had before (ADR 0054).
 *
 * The framework's own release() does neither: it counts the try and puts the job behind everything that waits, so a
 * later message of the same chat would be stored first.
 *
 * WHERE IT GOES. At its first pop each job gets a number (`line`) from a counter of its queue, in the same step that
 * takes it. Several workers can hold one job each when the database goes; whoever gives back first, the front of the
 * queue has them in the order of these numbers again. The counter is the queue's own: no clock decides (C-11).
 */
final class PatientRedisQueue extends RedisQueue
{
    /** Only jobs that were given back stand at the front with a number; this many are looked at, at most. */
    private const FRONT = 100;

    /** The framework's pop, and the number of the job in the line. */
    private const POP = <<<'LUA'
local job = redis.call('lpop', KEYS[1])
local reserved = false

if(job ~= false) then
    reserved = cjson.decode(job)
    reserved['attempts'] = reserved['attempts'] + 1
    if not reserved['line'] then
        reserved['line'] = redis.call('incr', KEYS[4])
    end
    reserved = cjson.encode(reserved)
    redis.call('zadd', KEYS[2], ARGV[1], reserved)
    redis.call('lpop', KEYS[3])
end

return {job, reserved}
LUA;

    /**
     * One step: either the job is still reserved for this worker and is then at the front, or nothing happens. A
     * worker that dies before it leaves the job reserved, and it comes back as after every dead worker.
     * `given_back` also keeps two reservations of one job apart: with the same number of tries they would be one text.
     */
    private const GIVE_BACK = <<<'LUA'
if redis.call('zrem', KEYS[2], ARGV[1]) == 0 then
    return 0
end

local job = cjson.decode(ARGV[1])
job['attempts'] = job['attempts'] - 1
job['given_back'] = (job['given_back'] or 0) + 1
if ARGV[2] == '1' then
    job['cut'] = (job['cut'] or 0) + 1
end
local text = cjson.encode(job)

local mine = job['line'] or 0
local front = redis.call('lrange', KEYS[1], 0, ARGV[3] - 1)
local behind = false
for _, other in ipairs(front) do
    local line = cjson.decode(other)['line']
    if not line or line > mine then
        break
    end
    behind = other
end

if behind then
    redis.call('linsert', KEYS[1], 'after', behind, text)
else
    redis.call('lpush', KEYS[1], text)
end
redis.call('rpush', KEYS[3], 1)

return 1
LUA;

    /**
     * @param  string|null  $queue
     * @param  int  $index
     */
    #[\Override]
    public function pop($queue = null, $index = 0): ?RedisJob
    {
        $job = parent::pop($queue, $index);

        return $job instanceof RedisJob
            ? new ReturnableJob($this->container, $this, $job->getRawBody(), $job->getReservedJob(), $job->getConnectionName(), $job->getQueue())
            : null;
    }

    /** @return bool false: it was no longer reserved for this worker */
    public function giveBack(ReturnableJob $job, bool $cut): bool
    {
        $queue = $this->getQueueRedisKey($job->getQueue());

        $ask = fn (): bool => $this->script(self::GIVE_BACK, [$queue, $queue.':reserved', $queue.':notify'], [$job->getReservedJob(), $cut ? '1' : '0', self::FRONT]) === 1;

        try {
            $given = $ask();
        } catch (Throwable $e) {
            report($e);
            $given = $ask(); // when the first one was carried out, this one finds nothing reserved and changes nothing
        }

        if ($given) {
            try {
                $this->event($this->getQueue($job->getQueue()), new JobReleased($job->getReservedJob(), 0));
            } catch (Throwable $e) {
                report($e); // it is for the page of Horizon only
            }
        }

        return $given;
    }

    /**
     * @param  string  $queue
     * @param  bool  $block
     * @return array<int, mixed>
     */
    #[\Override]
    protected function retrieveNextJob($queue, $block = true): array
    {
        /** @var array{0?: string|false|null, 1?: string|false|null} $next */
        $next = $this->script(self::POP, [$queue, $queue.':reserved', $queue.':notify', $queue.':line'], [$this->availableAt($this->retryAfter ?? 0)]);

        return [$next[0] ?? null, $next[1] ?? null];
    }

    /**
     * @param  list<string>  $keys
     * @param  list<int|string>  $arguments
     */
    private function script(string $lua, array $keys, array $arguments): mixed
    {
        return $this->getConnection()->command('eval', [$lua, [...$keys, ...$arguments], count($keys)]);
    }
}
