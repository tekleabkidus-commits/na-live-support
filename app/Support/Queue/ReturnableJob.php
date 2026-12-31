<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Queue\Jobs\RedisJob;

/** A job in the hand of a worker that can also go back to its place in the line (PatientRedisQueue). */
final class ReturnableJob extends RedisJob
{
    /**
     * @param  bool  $cut  its own work had begun
     * @return bool false: it was no longer reserved for this worker. In every case this worker is done with it.
     */
    public function giveBack(bool $cut): bool
    {
        try {
            return $this->redis instanceof PatientRedisQueue && $this->redis->giveBack($this, $cut);
        } finally {
            // Also when Redis did not answer: the job is then back already, or still reserved and comes back after
            // retry_after. The framework's release() would put a second one beside it.
            $this->released = true;
        }
    }

    /** How often it went back although its own work had begun. */
    public function cuts(): int
    {
        $cuts = $this->payload()['cut'] ?? 0;

        return is_int($cuts) ? $cuts : 0;
    }
}
