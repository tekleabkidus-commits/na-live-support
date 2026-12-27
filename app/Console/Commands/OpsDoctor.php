<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Operations\Check;
use App\Support\Operations\DatabaseChecks;
use App\Support\Operations\Finding;
use App\Support\Operations\ProcessChecks;
use App\Support\Operations\SafetyChecks;
use App\Support\Operations\ServiceChecks;
use App\Support\Operations\TelegramChecks;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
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
 * Exit code 1 when there is a problem. The MESSAGE of an unforeseen exception is never
 * printed — it can carry an address, a login or a bot token (Doc 05 T-07) — only its class.
 */
final class OpsDoctor extends Command
{
    protected $signature = 'ops:doctor {--mail-to= : also send one real test email to this address}';

    protected $description = 'Test every service the platform needs and say in plain words what is wrong (ADR 0026)';

    private int $problems = 0;

    private int $warnings = 0;

    public function handle(DatabaseChecks $database, ServiceChecks $services, ProcessChecks $processes, SafetyChecks $safety, TelegramChecks $telegram): int
    {
        $this->keepLogLinesOffTheScreen();

        foreach ([$safety->all(), $database->all(), $services->all(), $processes->all()] as $group) {
            foreach ($group as $check) {
                $this->examine($check);
            }
        }

        try {
            foreach ($telegram->all() as $check) {
                $this->examine($check);
            }
        } catch (Throwable $e) {
            $this->say('PROBLEM', 'Telegram bots', 'Could not read the bots. Check the database lines above. ['.class_basename($e).']');
            $this->problems++;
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

        return $this->problems === 0 ? self::SUCCESS : self::FAILURE;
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
            $this->say('OK', $check->name, ($check->probe)());
        } catch (Finding $finding) {
            $finding->isProblem ? $this->problems++ : $this->warnings++;
            $this->say($finding->isProblem ? 'PROBLEM' : 'WARNING', $check->name, $finding->getMessage());
        } catch (Throwable $e) {
            $this->problems++;
            $this->say('PROBLEM', $check->name, $check->otherwise.' ['.class_basename($e).']');
        }
    }

    private function say(string $status, string $name, string $detail): void
    {
        $this->line(sprintf('%-8s %s: %s', $status, $name, $detail));
    }
}
