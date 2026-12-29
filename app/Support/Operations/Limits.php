<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Domain\Telegram\Api\TelegramBotApi;
use Closure;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use PDO;

/**
 * The numbers of config/operations.php, and short waits for `ops:doctor`. The scheduler starts
 * it as a process of its own, so nothing here changes how the platform itself waits for a
 * service. The file storage, the search and the login at the mail server are limited where they
 * are asked (ServiceChecks). The start of every artisan process reads the database before any
 * command runs; that check has a short limit of its own (CatalogBootCheck).
 */
final class Limits
{
    public static function seconds(string $what): int
    {
        return config()->integer("operations.limits.{$what}");
    }

    /** @return array{0: int, 1: int} a problem starts at the first number, and is over below the second */
    public static function startedOver(string $what): array
    {
        return [config()->integer("operations.started_over.{$what}.0"), config()->integer("operations.started_over.{$what}.1")];
    }

    public function apply(): void
    {
        [$connect, $answer] = [self::seconds('connect'), self::seconds('answer')];

        foreach (config()->array('database.redis') as $name => $connection) {
            if (is_array($connection) && array_key_exists('host', $connection)) {
                config(["database.redis.{$name}" => ['timeout' => $connect, 'read_timeout' => $answer, 'max_retries' => 0] + $connection]);
            }
        }
        // The connections that are open already were made with the old settings.
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver();

        foreach (['pgsql', 'pgsql_migrator', 'pgsql_platform'] as $name) {
            $options = config("database.connections.{$name}.options");
            config([
                "database.connections.{$name}.options" => [PDO::ATTR_TIMEOUT => $connect] + (is_array($options) ? $options : []),
                "database.connections.{$name}.statement_timeout" => self::seconds('database'),
            ]);
        }
        foreach (DB::getConnections() as $name => $connection) {
            if ($connection->transactionLevel() === 0) {
                DB::purge($name);
            }
        }

        config([
            'broadcasting.connections.reverb.client_options' => ['connect_timeout' => $connect],
            'broadcasting.connections.reverb.options.timeout' => $answer, // Pusher gives its own with each question
            'mail.mailers.smtp.timeout' => self::seconds('mail'),
            'telegram.connect_timeout_seconds' => $connect,
            'telegram.timeout_seconds' => $answer,
            'media.clamd.timeout_seconds' => self::seconds('scanner'),
            'media.hosted_scanner.timeout_seconds' => self::seconds('scanner'),
        ]);
        Broadcast::purge('reverb');
        Mail::purge('smtp');
        app()->forgetInstance(TelegramBotApi::class);
    }

    /**
     * The last resort, for a wait that nobody foresaw. The operating system ends the process:
     * PHP itself cannot stop a call that does not come back.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function orKill(Closure $work): mixed
    {
        if (! function_exists('pcntl_alarm')) {
            return $work();
        }
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_alarm(self::seconds('kill'));
        try {
            return $work();
        } finally {
            pcntl_alarm(0);
        }
    }
}
