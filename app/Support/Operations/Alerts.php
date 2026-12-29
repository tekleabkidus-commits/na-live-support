<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One email when a problem starts and one when it ends, however often `ops:doctor` runs (Doc 18 NFR-03). */
final class Alerts
{
    public function __construct(private readonly OpenProblems $known, private readonly AlertMail $mail) {}

    /**
     * @param  array<string, string>  $problems  what is wrong now: name of the check => sentence
     * @param  array<string, string>  $fine  what was looked at and is not wrong
     * @param  list<string>  $old  what is not repaired, but no longer calls for help
     * @param  list<string>|null  $notSeen  checks left out of this run, so nothing is known about
     *                                      them; null when it is not known what was missed
     */
    public function report(array $problems, array $fine, array $old, ?array $notSeen): void
    {
        $address = $this->mail->address();
        if ($address === null) {
            return;
        }

        $known = $this->known->all();
        $started = array_diff_key($problems, array_flip($known));
        $solved = [];
        foreach ($known as $name) {
            if (isset($problems[$name]) || in_array($name, $old, true)) {
                continue;
            }
            if (isset($fine[$name])) {
                $solved[$name] = $fine[$name];
            } elseif ($notSeen !== null && ! in_array($name, $notSeen, true)) {
                $solved[$name] = 'nothing to check any more'; // for example a bot that was removed
            }
        }

        // Forgotten without a word: "solved" would be wrong, and the next fault must be told.
        $forgotten = array_values(array_intersect($known, $old));
        if ($forgotten !== []) {
            $this->known->close($forgotten);
        }

        // Remembered only after it was sent: what could not be sent is tried again in a minute.
        if ($started !== []) {
            $this->attempt(function () use ($address, $started): void {
                $this->mail->started($address, $started);
                $this->known->open(array_keys($started));
            });
        }
        if ($solved !== []) {
            $this->attempt(function () use ($address, $solved): void {
                $this->mail->solved($address, $solved);
                $this->known->close(array_keys($solved));
            });
        }
    }

    /** @param Closure(): void $work */
    private function attempt(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // Only the class: the message of a mail error can hold the address and the login (C-13).
            Log::error('ops:doctor could not send its email', ['error' => $e::class]);
        }
    }
}
