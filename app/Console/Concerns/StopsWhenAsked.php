<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use Illuminate\Console\Command;
use Illuminate\Console\Signals;

/**
 * For a program that runs on and on: it stops when it is asked to (SIGTERM on a deploy, SIGINT
 * at a keyboard), between two steps of its work, and the request is never missed.
 *
 * The framework lets PHP call a signal's handler in the middle of whatever is running. PHP before
 * 8.4.27 throws the signal away when that happens while a call has just failed, and a database
 * that is away makes every call fail: the program then runs on until it is killed. So PHP is told
 * to keep the signals, and the program collects them itself in stopAsked().
 *
 * A signal still ends a sleep() early.
 *
 * @phpstan-require-extends Command
 */
trait StopsWhenAsked
{
    private bool $stopping = false;

    private function listenForStop(): void
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });

        // After trap(), which switches it on. Not under test, where the framework listens to nothing.
        Signals::whenAvailable(static function (): void {
            pcntl_async_signals(false);
        });
    }

    /** Ask this between two steps: it is the only moment at which a request to stop is taken. */
    private function stopAsked(): bool
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }

        return $this->stopping;
    }
}
