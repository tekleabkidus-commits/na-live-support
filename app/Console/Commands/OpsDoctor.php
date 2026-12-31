<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Operations\AlertMail;
use App\Support\Operations\AuditChecks;
use App\Support\Operations\Alerts;
use App\Support\Operations\Check;
use App\Support\Operations\DatabaseChecks;
use App\Support\Operations\Finding;
use App\Support\Operations\Limits;
use App\Support\Operations\MessageChecks;
use App\Support\Operations\OpenProblems;
use App\Support\Operations\ProcessChecks;
use App\Support\Operations\SafetyChecks;
use App\Support\Operations\ServiceChecks;
use App\Support\Operations\TelegramChecks;
use App\Support\Operations\Uptime;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Throwable;

/**
 * Tests every service the platform needs and says in plain words what is wrong (Doc 18,
 * ADR 0026). It repairs nothing, so it is safe to run at any time.
 *
 * The scheduler runs it every minute with `--scheduled` (Doc 18 NFR-03) and it then sends one
 * email when a problem starts and one when it ends (Alerts). A run by hand sends none.
 * No service can hold it for ever: Limits.
 *
 * Exit code 1 when there is a problem; the scheduled run has said it by email and ends with 0,
 * or the scheduler would report the same failure every minute. The MESSAGE of an unforeseen exception is never
 * printed — it can carry an address, a login or a bot token (Doc 05 T-07) — only its class.
 */
final class OpsDoctor extends Command
{
    protected $signature = 'ops:doctor {--mail-to= : also send one real test email to this address}
        {--scheduled : the run of every minute: send an email when a problem starts and when it ends}
        {--test-alert : only ask the next scheduled run for one test email, to see that alerts arrive}';

    protected $description = 'Test every service the platform needs and say in plain words what is wrong (ADR 0026)';

    private const SCANNER_ANSWER = 'platform:alerts:scanner';

    private const SCANNER_EVERY = 3600; // seconds

    /** The line about this command itself, when a scheduled run had no time for everything. */
    private const IN_TIME = 'time for all lines';

    private int $problems = 0;

    private int $warnings = 0;

    /** @var array<string, string> name of the check => what the email says */
    private array $broken = [];

    /** @var array<string, int> name of the check => Finding::$mark */
    private array $marks = [];

    /** @var list<string> the names whose mark is a number of things (Finding::$isCount) */
    private array $counts = [];

    /** @var array<string, string> */
    private array $fine = [];

    /** @var list<string> */
    private array $old = [];

    /** @var list<string> nothing is known about these: not clear, or not looked at */
    private array $notSeen = [];

    /** @var list<string> no time was left for these */
    private array $skipped = [];

    /** Monotonic seconds at which a scheduled run starts no new look; null for a run by hand. */
    private ?float $until = null;

    public function handle(Limits $limits, Uptime $uptime, OpenProblems $memory): int
    {
        [$this->problems, $this->warnings, $this->broken, $this->marks, $this->counts, $this->fine, $this->old, $this->notSeen, $this->skipped, $this->until] = [0, 0, [], [], [], [], [], [], [], null];
        $scheduled = $this->option('scheduled') === true;
        $limits->apply();
        if ($this->option('test-alert') === true) {
            return $this->askForTestAlert($memory);
        }
        if ($scheduled && $uptime->justStarted()) {
            $limits->orKill(fn (): ?string => $this->stoppedAt($memory)); // by the deploy, not by a service that hangs

            return self::SUCCESS;
        }
        $this->keepLogLinesOffTheScreen();

        if ($scheduled) {
            $from = self::now();
            $this->until = $from + Limits::seconds('whole_run');
            $limits->orKill(fn () => $this->scheduledRun($memory, $from + Limits::seconds('slow')));

            return self::SUCCESS;
        }

        $this->look($this->laravel->make(ServiceChecks::class)->all());
        $this->bots(fn (TelegramChecks $telegram): iterable => $telegram->all());
        $this->testEmail();
        $this->result();

        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What is on our side first, and told before anything on the internet is asked: a service
     * that does not answer must not hold back an alarm about something else. But when our own side
     * was slow already, the reason is there, and the rest belongs to it: one email about all of it.
     */
    private function scheduledRun(OpenProblems $memory, float $slowFrom): void
    {
        $alerts = $this->laravel->make(Alerts::class);
        $stoppedAt = $this->stoppedAt($memory);

        $this->look($this->laravel->make(ServiceChecks::class)->caches());
        $sawAll = $this->bots(fn (TelegramChecks $telegram): iterable => $telegram->inside());
        if (self::now() < $slowFrom) {
            $this->tell($alerts, null, halfWay: true);
        }

        $scanner = $this->scannerThisHour();
        foreach ($this->laravel->make(ServiceChecks::class)->outside() as $check) {
            if ($check->name !== ServiceChecks::SCANNER || $scanner === []) {
                $this->examineTwice($check, $memory, $stoppedAt);
            }
        }
        if ($scanner === []) {
            $this->rememberScanner();
        } elseif ($scanner === null) {
            $this->notSeen[] = ServiceChecks::SCANNER;
        }
        // Between two looks the last answer counts, so an email that could not be sent is tried again.
        $this->broken += $scanner['broken'] ?? [];
        $this->fine += $scanner['fine'] ?? [];

        $sawAll = $sawAll && $this->bots(fn (TelegramChecks $telegram): iterable => $telegram->outside(), fn (Check $check) => $this->examineTwice($check, $memory, $stoppedAt));
        if ($sawAll) {
            $this->fine['Telegram bots'] = 'can be read again'; // told only after the problem in bots()
        }
        $this->stoppedAt($memory); // this run was not stopped

        if ($this->skipped === []) {
            $this->fine[self::IN_TIME] = 'enough again';
        } else {
            $this->wrong(self::IN_TIME, 'It took more than '.Limits::seconds('whole_run').' seconds, so these were not looked at: '.implode(', ', $this->skipped).'. Usual cause: a service that does not answer. Look at the other lines.');
        }
        $this->result();
        $this->tell($alerts, $sawAll ? [...$this->notSeen, ...$this->skipped] : null);
        $this->safely($alerts->test(...)); // last: what is wrong now is told first
    }

    /** Sends nothing itself: only a run of the scheduler proves that the alerts of the scheduler arrive. */
    private function askForTestAlert(OpenProblems $memory): int
    {
        try {
            $mail = $this->laravel->make(AlertMail::class);
            $address = $mail->address();
        } catch (ValidationException) {
            $this->line('OPS_ALERT_EMAIL is not an email address, so nobody is told when something stops. Correct it and deploy again.');

            return self::FAILURE;
        }
        if ($address === null) {
            $this->line('No address is set (OPS_ALERT_EMAIL), so nobody is told when something stops. Set it and deploy again.');

            return self::FAILURE;
        }
        if (! $mail->canLeave()) {
            $this->line('MAIL_MAILER is "log", so no email leaves this platform. Correct it and deploy again.');

            return self::FAILURE;
        }
        try {
            $last = $memory->askForTest();
        } catch (Throwable) {
            $this->line('Both caches do not answer, so nothing was asked for. Run ops:doctor.');

            return self::FAILURE;
        }
        if ($last === 'waiting') {
            $this->line('One is already waiting: the next scheduled run sends it. Nothing new was asked for.');

            return self::SUCCESS;
        }
        $about = match ($last) {
            'asked' => 'The last test alert is gone: no scheduled run took it within '.intdiv(OpenProblems::TEST_SECONDS, 60).' minutes. Usual cause: the scheduler does not run.',
            'taken' => 'The last test alert was taken by a scheduled run, but the mail server has not confirmed it. If you asked just now, wait a minute. If not, run ops:doctor and read the line "email".',
            'sent' => 'The last test alert was handed to the mail server. If it did not arrive, look in spam.',
            default => null,
        };
        if ($about !== null) {
            $this->line($about);
        }
        $this->line('Asked for one test email. The next scheduled run sends it, usually within 2 minutes; right after a deployment it can take 6. Look in the mailbox of OPS_ALERT_EMAIL, also in spam.');

        return self::SUCCESS;
    }

    /** @param list<Check> $services */
    private function look(array $services): void
    {
        $groups = [
            $this->laravel->make(SafetyChecks::class)->all(), $this->laravel->make(DatabaseChecks::class)->all(), $services,
            $this->laravel->make(ProcessChecks::class)->all(), $this->laravel->make(MessageChecks::class)->all(),
            $this->laravel->make(AuditChecks::class)->all(),
        ];
        foreach (array_merge(...$groups) as $check) {
            $this->examine($check);
        }
    }

    /**
     * @param  Closure(TelegramChecks): iterable<Check>  $which
     * @param  Closure(Check): void|null  $examine
     * @return bool false when the bots could not be read, so nobody knows which lines are missing
     */
    private function bots(Closure $which, ?Closure $examine = null): bool
    {
        try {
            foreach ($which($this->laravel->make(TelegramChecks::class)) as $check) {
                $examine === null ? $this->examine($check) : $examine($check);
            }
        } catch (Throwable $e) {
            $this->wrong('Telegram bots', 'Could not read the bots. Check the database lines above. ['.class_basename($e).']');

            return false;
        }

        return true;
    }

    private function testEmail(): void
    {
        $address = $this->option('mail-to');
        if (is_string($address) && $address !== '') {
            $this->examine(new Check('test email', static function () use ($address): string {
                Mail::raw('Na Live Support: this test email arrived, so sending email works.', static fn (Message $mail) => $mail->to($address)->subject('Na Live Support test'));

                return 'sent. Look in that mailbox, also in spam';
            }, 'The mail server did not take the message. Usual cause: the domain in MAIL_FROM_ADDRESS is not verified at the mail provider.'));
        }
    }

    private function result(): void
    {
        $this->newLine();
        $this->line($this->problems === 0 ? "Result: no problems, {$this->warnings} warning(s)." : "Result: {$this->problems} problem(s), {$this->warnings} warning(s). Start with the first PROBLEM.");
    }

    /** @param list<string>|null $notSeen */
    private function tell(Alerts $alerts, ?array $notSeen, bool $halfWay = false): void
    {
        $this->safely(fn () => $alerts->report($this->broken, $this->fine, $this->old, $notSeen, $this->marks, $halfWay, $this->counts));
    }

    /** @param Closure(): void $work */
    private function safely(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // A wrong address, or both caches away: the outside checker sees the second one.
            Log::error('ops:doctor could not tell anybody', ['error' => $e::class]);
        }
    }

    /** What the last run was looking at when it was stopped (Limits::orKill). */
    private function stoppedAt(OpenProblems $memory): ?string
    {
        try {
            return $memory->stoppedAt();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * One lost answer on the internet is no fault: a service that fails is asked a second time.
     * One that the last run was stopped at is told instead of asked, or no run would come further.
     */
    private function examineTwice(Check $check, OpenProblems $memory, ?string $stoppedAt): void
    {
        if ($check->name === $stoppedAt) {
            $this->wrong($check->name, 'It did not answer, and the look at it had to be stopped after '.Limits::seconds('kill').' seconds.');

            return;
        }
        if (! $this->outOfTime()) {
            try {
                $memory->lookingAt($check->name);
            } catch (Throwable) {
                // Both caches are away: then there is nobody to tell either.
            }
        }

        $this->examine(new Check($check->name, function () use ($check): string {
            try {
                return ($check->probe)();
            } catch (Throwable $e) {
                if (($e instanceof Finding && ! $e->isProblem) || $this->outOfTime()) {
                    throw $e;
                }
            }
            Sleep::for(config()->integer('operations.ask_again_after'))->seconds();

            return ($check->probe)();
        }, $check->otherwise));
    }

    private function outOfTime(): bool
    {
        return $this->until !== null && self::now() >= $this->until;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * Each look at the hosted scanner costs two paid scans (ADR 0031), so the scheduled run looks
     * once an hour (owner ruling). When the cache forgets, it only looks once more.
     *
     * @return array{broken?: array<string, string>, fine?: array<string, string>}|null what the
     *                                                                                  last look said; [] when it is time to look; null when that cannot be known
     */
    private function scannerThisHour(): ?array
    {
        try {
            $last = Cache::get(self::SCANNER_ANSWER);
        } catch (Throwable) {
            return null;
        }
        $says = is_array($last) && is_string($last['says'] ?? null) ? [ServiceChecks::SCANNER => $last['says']] : null;

        return $says === null ? [] : [($last['broken'] ?? false) === true ? 'broken' : 'fine' => $says];
    }

    private function rememberScanner(): void
    {
        $broken = $this->broken[ServiceChecks::SCANNER] ?? null;
        if ($broken === null && ! isset($this->fine[ServiceChecks::SCANNER])) {
            return; // no time was left to look
        }
        try {
            Cache::put(self::SCANNER_ANSWER, ['broken' => $broken !== null, 'says' => $broken ?? $this->fine[ServiceChecks::SCANNER]], self::SCANNER_EVERY);
        } catch (Throwable) {
            // Then the next run looks again, or cannot read the cache either.
        }
    }

    /**
     * The owner reads this screen. A log channel that writes to it (stderr) is replaced for this
     * run; the lines are moved, not dropped, because each use of the platform_admin login must
     * leave one (Doc 01 SEC-02). The scrubber belongs to the logger, so it stays.
     */
    private function keepLogLinesOffTheScreen(): void
    {
        $logger = $this->monolog(null);
        $quiet = array_values(array_filter($logger?->getHandlers() ?? [], static fn (HandlerInterface $handler): bool => ! $handler instanceof ErrorLogHandler
            && ! ($handler instanceof StreamHandler && in_array($handler->getUrl(), ['php://stderr', 'php://stdout', 'php://output'], true))));

        if ($logger !== null && count($quiet) !== count($logger->getHandlers())) {
            $logger->setHandlers($quiet !== [] ? $quiet : ($this->monolog(laravel_cloud() ? 'laravel-cloud-socket' : 'single')?->getHandlers() ?? []));
        }
    }

    private function monolog(?string $channel): ?Logger
    {
        $logger = Log::channel($channel);
        $monolog = $logger instanceof \Illuminate\Log\Logger ? $logger->getLogger() : null;

        return $monolog instanceof Logger ? $monolog : null;
    }

    private function examine(Check $check): void
    {
        if ($this->outOfTime()) {
            $this->skipped[] = $check->name;

            return;
        }
        try {
            $this->fine[$check->name] = ($check->probe)();
            $this->say('OK', $check->name, $this->fine[$check->name]);
        } catch (Finding $finding) {
            if ($finding->isProblem) {
                $this->wrong($check->name, $finding->getMessage(), $finding->amharic);
                $this->marks[$check->name] = $finding->mark;
                if ($finding->isCount) {
                    $this->counts[] = $check->name;
                }

                return;
            }
            $this->warnings++;
            if ($finding->isOld) {
                $this->old[] = $check->name;
            } elseif ($finding->isUnclear) {
                $this->notSeen[] = $check->name;
            } else {
                $this->fine[$check->name] = $finding->getMessage();
            }
            $this->say('WARNING', $check->name, $finding->getMessage());
        } catch (Throwable $e) {
            $this->wrong($check->name, $check->otherwise.' ['.class_basename($e).']');
        }
    }

    private function wrong(string $name, string $detail, ?string $amharic = null): void
    {
        $this->problems++;
        $this->broken[$name] = $detail.($amharic === null ? '' : "\n  {$amharic}");
        $this->say('PROBLEM', $name, $detail);
    }

    private function say(string $status, string $name, string $detail): void
    {
        $this->line(sprintf('%-8s %s: %s', $status, $name, $detail));
    }
}
