<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Models\Message;
use Carbon\CarbonImmutable;
use Closure;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

use function Illuminate\Support\artisan_binary;
use function Illuminate\Support\php_binary;

/**
 * One `lanes:send-file` process for each file that is on its way, a few at once for one company. A process, not a queued
 * job: a job can wait or run twice, and a row in `sending` must be sent at once, and once (ADR 0025).
 */
final class FileSendProcesses implements FileSends
{
    /** For one company: each is a PHP process of its own on the small machine that runs the lanes. */
    public const AT_ONCE = 3;

    /** @var list<Process> */
    private array $running = [];

    /** @param Closure(string): void $say where the words of the processes go: nothing is kept here */
    public function __construct(private readonly string $tenantId, private readonly Closure $say) {}

    public function free(): bool
    {
        $this->running = array_values(array_filter($this->running, static fn (Process $process): bool => $process->isRunning()));

        return count($this->running) < self::AT_ONCE;
    }

    public function start(Message $message, CarbonImmutable $now, ?CarbonImmutable $before): bool
    {
        $command = [php_binary(), artisan_binary(), 'lanes:send-file', $message->identifier(), '--tenant='.$this->tenantId, '--now='.$now->format('Y-m-d\TH:i:s.uP')];
        if ($before !== null) {
            $command[] = '--before='.$before->format('Y-m-d\TH:i:s.uP');
        }
        $process = new Process($command, base_path(), timeout: null);
        $process->disableOutput();

        try {
            $process->start(function (string $type, string $words): void {
                ($this->say)($words);
            });
        } catch (ExceptionInterface) {
            return false; // no process to be had: it goes out the old way, and the others wait for it
        }
        $this->running[] = $process;

        return true;
    }

    /** Until none is on its way. A process that is let go of would be ended in the middle of its file. */
    public function finish(): void
    {
        foreach ($this->running as $process) {
            while ($process->isRunning()) {
                usleep(50_000);
            }
        }
        $this->running = [];
    }
}
