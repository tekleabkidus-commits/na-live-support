<?php

declare(strict_types=1);

namespace Tests\Support\Redis;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Test job (ADR 0043): writes one line into a file, so a test can see that it ran. */
final class WritesALine implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $file, public string $line) {}

    public function handle(): void
    {
        file_put_contents($this->file, $this->line."\n", FILE_APPEND);
    }
}
