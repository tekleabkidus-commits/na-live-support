<?php

declare(strict_types=1);

namespace Tests\Support\Redis;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Test job (ADR 0043): when it runs it queues a second job, as most real jobs do, and
 * writes into a file whether the queue took it.
 */
final class QueuesAnotherJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $file, public string $label, public string $onQueueName) {}

    public function handle(): void
    {
        try {
            dispatch((new WritesALine($this->file, $this->label.' leaf-ran'))->onConnection('redis')->onQueue($this->onQueueName));
            file_put_contents($this->file, $this->label." queued-its-leaf\n", FILE_APPEND);
        } catch (Throwable $e) {
            file_put_contents($this->file, $this->label.' COULD-NOT-QUEUE '.$e->getMessage()."\n", FILE_APPEND);

            throw $e;
        }
    }
}
