<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Operations\Alerts;
use App\Support\Operations\Check;
use App\Support\Operations\DatabaseChecks;
use App\Support\Operations\Finding;
use App\Support\Operations\MessageChecks;
use App\Support\Operations\ProcessChecks;
use App\Support\Operations\SafetyChecks;
use App\Support\Operations\ServiceChecks;
use App\Support\Operations\TelegramChecks;
use App\Support\Operations\Uptime;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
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
 *
 * Exit code 1 when there is a problem; the scheduled run has said it by email and ends with 0,
 * or the scheduler would report the same failure every minute. The MESSAGE of an unforeseen exception is never
 * printed — it can carry an address, a login or a bot token (Doc 05 T-07) — only its class.
 */
final class OpsDoctor extends Command
{
    protected $signature = 'ops:doctor {--mail-to= : also send one real test email to this address}
        {--scheduled : the run of every minute: send an email when a problem starts and when it ends}';

    protected $description = 'Test every service the platform needs and say in plain words what is wrong (ADR 0026)';

    private const SCANNER_ANSWER = 'platform:alerts:scanner';

    private int $problems = 0;

    private int $warnings = 0;

    /** @var array<string, string> name of the check => what it says */
    private array $broken = [];

    /** @var array<string, string> */
    private array $fine = [];

    /** @var list<string> */
    private array $old = [];

    /** @var list<string> */
    private array $unclear = [];

    public function handle(DatabaseChecks $database, ServiceChecks $services, ProcessChecks $processes, MessageChecks $messages, SafetyChecks $safety, TelegramChecks $telegram, Uptime $uptime, Alerts $alerts): int
    {
        [$this->problems, $this->warnings, $this->broken, $this->fine, $this->old, $this->unclear] = [0, 0, [], [], [], []];
        $scheduled = $this->option('scheduled') === true;
        if ($scheduled && $uptime->justStarted()) {
            return self::SUCCESS;
        }
        $this->keepLogLinesOffTheScreen();
        $scanner = $scheduled ? $this->scannerThisHour() : [];

        foreach ([$safety->all(), $database->all(), $services->all(), $processes->all(), $messages->all()] as $group) {
            foreach ($group as $check) {
                if ($check->name !== ServiceChecks::SCANNER || $scanner === []) {
                    $this->examine($check);
                }
            }
        }
        if ($scheduled && $scanner === []) {
            $this->rememberScanner();
        }
        // Between two looks the last answer counts, so an email that could not be sent is tried again.
        $this->broken += $scanner['broken'] ?? [];
        $this->fine += $scanner['fine'] ?? [];
        $notSeen = [...$this->unclear, ...($scanner === null ? [ServiceChecks::SCANNER] : [])];

        $sawAll = true;
        try {
            foreach ($telegram->all() as $check) {
                $this->examine($check);
            }
            $this->fine['Telegram bots'] = 'can be read again'; // told only after the problem below
        } catch (Throwable $e) {
            $this->wrong('Telegram bots', 'Could not read the bots. Check the database lines above. ['.class_basename($e).']');
            $sawAll = false;
        }

        $address = $this->option('mail-to');
        if (is_string($address) && $address !== '') {
            $this->examine(new Check('test email', static function () use ($address): string {
                Mail::raw('Na Live Support: this test email arrived, so sending email works.', static fn (Message $mail) => $mail->to($address)->subject('Na Live Support test'));

                return 'sent. Look in that mailbox, also in spam';
            }, 'The mail server did not take the message. Usual cause: the domain in MAIL_FROM_ADDRESS is not verified at the mail provider.'));
        }

        $this->newLine();
        $this->line($this->problems === 0 ? "Result: no problems, {$this->warnings} warning(s)." : "Result: {$this->problems} problem(s), {$this->warnings} warning(s). Start with the first PROBLEM.");

        if ($scheduled) {
            $this->tell($alerts, $sawAll ? $notSeen : null);

            return self::SUCCESS;
        }

        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param list<string>|null $notSeen */
    private function tell(Alerts $alerts, ?array $notSeen): void
    {
        try {
            $alerts->report($this->broken, $this->fine, $this->old, $notSeen);
        } catch (Throwable $e) {
            // A wrong address, or both caches away: the outside checker sees the second one.
            Log::error('ops:doctor could not tell anybody', ['error' => $e::class]);
        }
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
        try {
            Cache::put(self::SCANNER_ANSWER, ['broken' => $broken !== null, 'says' => $broken ?? $this->fine[ServiceChecks::SCANNER] ?? ''], 3600);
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
        try {
            $this->fine[$check->name] = ($check->probe)();
            $this->say('OK', $check->name, $this->fine[$check->name]);
        } catch (Finding $finding) {
            if ($finding->isProblem) {
                $this->wrong($check->name, $finding->getMessage());

                return;
            }
            $this->warnings++;
            if ($finding->isOld) {
                $this->old[] = $check->name;
            } elseif ($finding->isUnclear) {
                $this->unclear[] = $check->name;
            } else {
                $this->fine[$check->name] = $finding->getMessage();
            }
            $this->say('WARNING', $check->name, $finding->getMessage());
        } catch (Throwable $e) {
            $this->wrong($check->name, $check->otherwise.' ['.class_basename($e).']');
        }
    }

    private function wrong(string $name, string $detail): void
    {
        $this->problems++;
        $this->broken[$name] = $detail;
        $this->say('PROBLEM', $name, $detail);
    }

    private function say(string $status, string $name, string $detail): void
    {
        $this->line(sprintf('%-8s %s: %s', $status, $name, $detail));
    }
}
