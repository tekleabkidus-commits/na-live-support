<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Closure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * One email when a problem starts and one when it ends, however often `ops:doctor` runs
 * (Doc 18 NFR-03), and only a few in one hour when something goes on and off all the time.
 */
final class Alerts
{
    /** An email could not be sent: the rest of this run does not wait for the mail server again. */
    private bool $mailFailed = false;

    public function __construct(private readonly OpenProblems $known, private readonly AlertMail $mail) {}

    /**
     * @param  array<string, string>  $problems  what is wrong now: name of the check => sentence
     * @param  array<string, string>  $fine  what was looked at and is not wrong
     * @param  list<string>  $old  what is not repaired, but no longer calls for help
     * @param  list<string>|null  $notSeen  checks left out of this run, so nothing is known about
     *                                      them; null when it is not known what was missed
     * @param  array<string, int>  $marks  Finding::$mark of a problem that has one
     * @param  bool  $halfWay  the run goes on after this: only what started. What is over is no alarm, and
     *                         one incident must not cost more emails of the hour than it needs
     * @param  list<string>  $counts  the names whose mark is a number of things (Finding::$isCount)
     */
    public function report(array $problems, array $fine, array $old, ?array $notSeen, array $marks = [], bool $halfWay = false, array $counts = []): void
    {
        $address = $this->mail->address();
        if ($address === null) {
            return;
        }

        $known = $this->known->all();
        $started = array_filter($problems, static fn (string $name): bool => ! isset($known[$name]) || self::isNews($marks[$name] ?? 0, $known[$name], in_array($name, $counts, true)), ARRAY_FILTER_USE_KEY);
        $solved = [];
        foreach (array_keys($known) as $name) {
            if (isset($problems[$name]) || in_array($name, $old, true)) {
                continue;
            }
            if (isset($fine[$name])) {
                $solved[$name] = $fine[$name];
            } elseif ($notSeen !== null && ! in_array($name, $notSeen, true)) {
                $solved[$name] = 'nothing to check any more'; // for example a bot that was removed
            }
        }

        // Most of it went away by itself: the next fault is measured from here, not from the old number.
        $fewer = array_filter(array_intersect_key($marks, $known, array_flip($counts)), static fn (int $now, string $name): bool => $now <= intdiv($known[$name], 2), ARRAY_FILTER_USE_BOTH);
        if ($fewer !== []) {
            $this->known->open($fewer);
        }

        // Forgotten without a word: "solved" would be wrong, and the next fault must be told.
        $forgotten = array_values(array_intersect(array_keys($known), $old));
        if ($forgotten !== []) {
            $this->known->close($forgotten);
        }

        $limit = config()->integer('operations.emails_per_hour');
        $held = $this->known->held();
        if ($halfWay) {
            // The held ones come in the summary, at the end of the run when everything was looked at.
            [$started, $solved] = [array_diff_key($started, array_flip($held)), []];
        } elseif ($held !== []) {
            // Gone, or only old by now: there is nothing left to say about these.
            $silent = array_values(array_filter($held, static fn (string $name): bool => ! isset($problems[$name]) && ! isset($fine[$name])
                && (in_array($name, $old, true) || ($notSeen !== null && ! in_array($name, $notSeen, true)))));
            $this->known->release($silent);
            // What was not looked at in this run stays held.
            $held = array_keys(array_intersect_key($problems + $fine, array_flip($held)));
            if ($held !== [] && $this->known->emails() < $limit) {
                $this->summary($address, $held, $started, $solved, $problems, $fine, $marks, $limit);

                return;
            }
        }

        $this->tell($started, $limit, function (array $lines, bool $isLast) use ($address, $marks): void {
            $addresses = $this->mail->started($address, $lines, $isLast);
            $this->known->open(self::marksOf($lines, $marks));
            self::log($lines, [], $addresses);
        });
        $this->tell($solved, $limit, function (array $lines, bool $isLast) use ($address): void {
            $addresses = $this->mail->solved($address, $lines, $isLast);
            $this->known->close(array_keys($lines));
            self::log([], $lines, $addresses);
        });
    }

    /**
     * The email that somebody asked for with `--test-alert`, sent the way every alert is sent. It is
     * about no problem: nothing is remembered as told, and it is not one of the emails of the hour.
     */
    public function test(): void
    {
        $address = $this->mail->address();
        if ($address === null || ! $this->known->takeTest()) {
            return;
        }
        $this->attempt(function () use ($address): void {
            $this->mail->test($address);
            Log::info('ops:doctor handed its test email to the mail server', ['metric' => 'ops.test_alert_sent']);
            $this->known->testSent();
        }, static function (): void {});
    }

    /**
     * Is there something new to say about a problem that was told already? A newer single thing; or,
     * where things are only counted, at least twice as many and five more: one lost reply must not
     * hide a real fault for a day, and each further one is no news. Told with 0: nobody could count.
     */
    private static function isNews(int $now, int $told, bool $isCount): bool
    {
        return $isCount && $told > 0 ? $now >= max(2 * $told, $told + 5) : $now > $told;
    }

    /**
     * What was in no email of the last hour is always told at once. The rest waits when the hour is full.
     *
     * @param  array<string, string>  $lines
     * @param  Closure(array<string, string>, bool): void  $send  remembers only after it was sent:
     *                                                            what could not be sent is tried again in a minute
     */
    private function tell(array $lines, int $limit, Closure $send): void
    {
        $sent = $this->known->emails();
        if ($lines !== [] && $sent >= $limit) {
            $again = $this->known->toldLately(array_keys($lines));
            $this->known->hold($again);
            $lines = array_diff_key($lines, array_flip($again));
        }
        if ($lines !== []) {
            $names = array_keys($lines);
            $this->attempt(function () use ($lines, $names, $send, $sent, $limit): void {
                $send($lines, $sent + 1 >= $limit);
                $this->known->emailSent($names);
                $this->known->release($names);
            }, function () use ($names): void {
                $this->known->emailSent($names);
                $this->known->hold($names);
            });
        }
    }

    /**
     * The hour is over: one email with how things are NOW. The next hour starts full, so
     * something that never stops going on and off sends one email an hour.
     *
     * @param  list<string>  $held
     * @param  array<string, string>  $started
     * @param  array<string, string>  $solved
     * @param  array<string, string>  $problems
     * @param  array<string, string>  $fine
     * @param  array<string, int>  $marks
     */
    private function summary(string $address, array $held, array $started, array $solved, array $problems, array $fine, array $marks, int $limit): void
    {
        $again = array_flip($held);
        $broken = $started + array_intersect_key($problems, $again);
        $over = $solved + array_intersect_key($fine, $again);

        $names = [...array_keys($broken), ...array_keys($over)];

        $this->attempt(function () use ($address, $held, $names, $broken, $over, $marks, $limit): void {
            $addresses = $this->mail->summary($address, $broken, $over);
            $this->known->open(self::marksOf($broken, $marks));
            $this->known->close(array_keys($over));
            $this->known->emailSent($names);
            $this->known->startQuietHour($limit);
            $this->known->release($held);
            self::log($broken, $over, $addresses);
        }, function () use ($names, $limit): void {
            $this->known->emailSent($names);
            $this->known->startQuietHour($limit);
            $this->known->hold($names);
        });
    }

    /**
     * @param  array<string, string>  $lines
     * @param  array<string, int>  $marks
     * @return array<string, int>
     */
    private static function marksOf(array $lines, array $marks): array
    {
        return array_intersect_key($marks, $lines) + array_fill_keys(array_keys($lines), 0);
    }

    /**
     * So that the log can answer "was somebody told?". Never the address (C-13), only how many.
     *
     * @param  array<string, string>  $started
     * @param  array<string, string>  $solved
     */
    private static function log(array $started, array $solved, int $addresses): void
    {
        try {
            Log::info('ops:doctor handed an alert email to the mail server', [
                'metric' => 'ops.alert_sent', 'started' => array_keys($started), 'solved' => array_keys($solved), 'addresses' => $addresses,
            ]);
        } catch (Throwable) {
            // The email is sent. A log that is away must not make it look unsent, or stop the run.
        }
    }

    /**
     * @param  Closure(): void  $work
     * @param  Closure(): void  $unsure  the mail server had the whole email and gave no answer, so it has
     *                                   perhaps delivered it: it counts, and the summary tells it again
     */
    private function attempt(Closure $work, Closure $unsure): void
    {
        if ($this->mailFailed) {
            return;
        }
        try {
            $work();
        } catch (Throwable $e) {
            $this->mailFailed = true;
            if ($e instanceof TransportExceptionInterface && $e->getCode() < 400 && str_contains($e->getDebug(), '< 354')) {
                $unsure();
            }
            // Only the class: the message of a mail error can hold the address and the login (C-13).
            Log::error('ops:doctor could not send its email', ['error' => $e::class]);
        }
    }
}
