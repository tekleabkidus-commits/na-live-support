<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesTenantOption;
use App\Domain\Conversations\Outbound\LaneWorker;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * One reply with a file, sent beside the lane worker that started this (FileSendProcesses). Nothing else starts it: the
 * row must say `sending` since a moment ago, and only the worker that holds the lane writes that.
 *
 * It has no lock of its own. When the worker dies, this one sends its file and writes the answer down; the next worker
 * leaves a row in `sending` alone until no live send can still have it (SendingReconciler).
 */
final class LanesSendFile extends Command
{
    use ResolvesTenantOption;

    protected $signature = 'lanes:send-file {message : The reply, which says `sending`} {--tenant= : Its tenant} {--now= : The time of the round that took it up} {--before= : The time of its next try, when it is tried before that}';

    protected $description = 'Send one reply that has a file (started by lanes:work only)';

    protected $hidden = true;

    public function handle(LaneWorker $worker): int
    {
        $this->bindTenantFromOption();
        $before = $this->option('before');

        return $worker->finishSend(
            (string) $this->argument('message'),
            CarbonImmutable::parse((string) $this->option('now')),
            is_string($before) ? CarbonImmutable::parse($before) : null,
        ) ? self::SUCCESS : self::FAILURE;
    }
}
