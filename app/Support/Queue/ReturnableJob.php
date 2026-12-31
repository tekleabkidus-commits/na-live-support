<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\RedisJob;

/** A job in the hand of a worker that can also go back to its place in the line (PatientRedisQueue). */
final class ReturnableJob extends RedisJob
{
    /**
     * @param  bool  $cut  its own work had begun
     * @return bool false: somebody else has it already. In both cases this worker is done with it.
     */
    public function giveBack(bool $cut): bool
    {
        $given = $this->redis instanceof PatientRedisQueue && $this->redis->giveBack($this, $cut);
        $this->released = true;

        return $given;
    }

    /** How often it went back although its own work had begun. */
    public function cuts(): int
    {
        $cuts = $this->payload()['cut'] ?? 0;

        return is_int($cuts) ? $cuts : 0;
    }
}
