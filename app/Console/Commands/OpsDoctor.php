<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Telegram\Api\TelegramApi;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use RuntimeException;
use Throwable;

/**
 * The inside half of `na doctor` (Doc 18 ADR 0024): what only the application can see.
 *
 * The host script checks containers, certificate, disk and backups. This checks whether
 * the parts can actually USE each other, plus queue backlog and Telegram's own view of
 * the webhook. It reads; it repairs nothing.
 *
 * One line per check: "OK|WARN|FAIL <tab> name <tab> plain-English detail". Exception
 * MESSAGES are never printed — they can carry hosts, credentials or a bot token (Doc 05
 * T-07) — only the exception class.
 */
final class OpsDoctor extends Command
{
    private const BACKLOG_WARN = 100;

    private const BACKLOG_FAIL = 1000;

    protected $signature = 'ops:doctor';

    protected $description = 'Check that every part of the platform can reach and use the others (Doc 18, ADR 0024)';

    private bool $failed = false;

    public function handle(TelegramApi $telegram, Encrypter $encrypter): int
    {
        $this->check('production mode', fn (): string => $this->productionMode());
        $this->check('database', fn (): string => $this->database());
        $this->check('redis (cache)', fn (): string => $this->redis('volatile'));
        $this->check('redis (queues)', fn (): string => $this->redis('durable'));
        $this->check('queue workers', fn (): string => $this->horizon());
        $this->check('live updates', static fn (): string => array_key_exists('broadcasts', config()->array('horizon.defaults'))
            ? 'have their own worker group'
            : throw new RuntimeException('LAUNCH BLOCKED: no process sends live updates to the screens in this version'));
        $this->queues();
        $this->check('failed jobs', fn (): string => $this->failedJobs());
        $this->check('event relay', fn (): string => $this->outbox());
        $this->check('search', fn (): string => $this->http(config()->string('services.meilisearch.host').'/health'));
        $this->check('file storage', fn (): string => $this->storage());
        $this->check('virus scanner', fn (): string => $this->clamd());
        $this->check('embeddings', fn (): string => $this->http(
            preg_replace('#/v1/?$#', '', config()->string('ai.providers.local-embeddings.base_url')).'/healthz',
        ));
        $this->check('AI key', static fn (): string => config('ai.providers.addis.key')
            ? 'set (not tested: a test would cost money)'
            : throw new DoctorWarning('not set — the AI assistant will hand every chat to staff'));
        $this->telegram($telegram, $encrypter);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function productionMode(): string
    {
        // FixturesOnlyEgress lets real customer text reach the AI only in `production`.
        if (config('app.env') !== 'production') {
            throw new RuntimeException('APP_ENV is not "production"');
        }
        if (config('app.debug') !== false) {
            throw new RuntimeException('APP_DEBUG is on');
        }

        return 'APP_ENV=production, debug off';
    }

    private function database(): string
    {
        $files = array_map(static fn (string $f): string => basename($f, '.php'), glob(database_path('migrations/*.php')) ?: []);
        $ran = DB::table('migrations')->pluck('migration')->all();
        $pending = count(array_diff($files, array_filter($ran, is_string(...))));

        if ($pending > 0) {
            throw new RuntimeException($pending.' migration(s) have not run');
        }

        return 'reachable, '.count($ran).' migrations applied, none waiting';
    }

    private function redis(string $connection): string
    {
        Redis::connection($connection)->command('ping');

        return 'answers';
    }

    private function horizon(): string
    {
        if (app(MasterSupervisorRepository::class)->all() === []) {
            throw new RuntimeException('Horizon is not running — nothing is being processed');
        }

        $running = [];
        foreach (app(SupervisorRepository::class)->all() as $supervisor) {
            if (is_object($supervisor) && isset($supervisor->name) && is_string($supervisor->name)) {
                $running[] = substr((string) strrchr($supervisor->name, ':'), 1);
            }
        }

        $missing = array_diff(array_keys(config()->array('horizon.defaults')), $running);
        if ($missing !== []) {
            throw new RuntimeException('not running: '.implode(', ', $missing));
        }

        return count($running).' worker groups running';
    }

    private function queues(): void
    {
        // No worker group reads `default`; whatever lands there waits for ever, so look.
        $names = ['default'];
        foreach (config()->array('horizon.defaults') as $supervisor) {
            $queues = is_array($supervisor) ? ($supervisor['queue'] ?? []) : [];
            $names = [...$names, ...array_filter(is_array($queues) ? $queues : [], is_string(...))];
        }

        $this->check('queue backlog', static function () use ($names): string {
            $long = [];
            $total = 0;
            $worst = 0;
            foreach (array_unique($names) as $name) {
                $size = Queue::connection('redis')->size($name);
                $total += $size;
                $worst = max($worst, $size);
                if ($size >= self::BACKLOG_WARN) {
                    $long[] = "{$name}={$size}";
                }
            }

            if ($worst >= self::BACKLOG_FAIL) {
                throw new RuntimeException('very long: '.implode(', ', $long));
            }
            if ($long !== []) {
                throw new DoctorWarning('long: '.implode(', ', $long));
            }

            return "{$total} job(s) waiting in all queues";
        });
    }

    private function failedJobs(): string
    {
        $count = DB::table('failed_jobs')->where('failed_at', '>', DB::raw("now() - interval '24 hours'"))->count();

        return $count === 0
            ? 'none in the last 24 hours'
            : throw new DoctorWarning("{$count} in the last 24 hours");
    }

    private function outbox(): string
    {
        $row = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'Doc 18: outbox lag for ops:doctor',
            static fn (): array => (array) DB::connection(PlatformConnection::NAME)->selectOne(
                'SELECT count(*) AS waiting, coalesce(extract(epoch FROM now() - min(occurred_at)), 0)::int AS oldest FROM outbox WHERE relayed_at IS NULL',
            ),
        );
        $waiting = is_numeric($row['waiting'] ?? null) ? (int) $row['waiting'] : 0;
        $oldest = is_numeric($row['oldest'] ?? null) ? (int) $row['oldest'] : 0;

        if ($waiting > 0 && $oldest > 60) {
            throw new RuntimeException("{$waiting} event(s) waiting, the oldest for {$oldest} seconds");
        }

        return "{$waiting} event(s) waiting";
    }

    private function storage(): string
    {
        $disk = Storage::disk(config()->string('media.disk'));
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('the media disk is not the object store');
        }
        $disk->getClient()->headBucket(['Bucket' => config()->string('filesystems.disks.media.bucket')]);

        return 'bucket reachable';
    }

    private function clamd(): string
    {
        $socket = @fsockopen(config()->string('media.clamd.host'), config()->integer('media.clamd.port'), $code, $message, 5);
        if ($socket === false) {
            throw new RuntimeException('not reachable — photos and files stay blocked');
        }
        stream_set_timeout($socket, 5);
        fwrite($socket, "zPING\0");
        $answer = trim((string) fgets($socket, 16), "\0\n");
        fclose($socket);

        return $answer === 'PONG' ? 'answers' : throw new RuntimeException('did not answer PING');
    }

    private function http(string $url): string
    {
        return Http::timeout(5)->get($url)->successful()
            ? 'answers'
            : throw new RuntimeException('answered with an error');
    }

    private function telegram(TelegramApi $api, Encrypter $encrypter): void
    {
        /** @var array<string, string> $bots username => encrypted token */
        $bots = [];
        $this->check('telegram bots', function () use (&$bots): string {
            $bots = PlatformConnection::run(
                PlatformActor::PlatformConsole,
                'Doc 18: webhook check for ops:doctor',
                static function (): array {
                    $tokens = [];
                    foreach (DB::connection(PlatformConnection::NAME)->table('telegram_bots')
                        ->where('status', 'active')->orderBy('username')->pluck('bot_token', 'username') as $username => $token) {
                        $tokens[(string) $username] = is_string($token) ? $token : '';
                    }

                    return $tokens;
                },
            );

            return $bots === []
                ? throw new DoctorWarning('no bot connected yet')
                : count($bots).' active';
        });

        foreach ($bots as $username => $ciphertext) {
            $this->check('telegram @'.$username, static function () use ($api, $encrypter, $ciphertext): string {
                $token = $encrypter->decrypt($ciphertext, false);
                $info = $api->call(is_string($token) ? $token : '', 'getWebhookInfo');

                $url = is_string($info['url'] ?? null) ? $info['url'] : '';
                $base = rtrim(config()->string('telegram.webhook_base'), '/').'/';
                // The URL carries the route key: say whether it is ours, never print it.
                if (! str_starts_with($url, $base)) {
                    throw new RuntimeException($url === '' ? 'Telegram has no webhook for this bot' : 'the webhook points to a different address');
                }

                $pending = is_numeric($info['pending_update_count'] ?? null) ? (int) $info['pending_update_count'] : 0;
                $errorAt = is_numeric($info['last_error_date'] ?? null) ? (int) $info['last_error_date'] : 0;
                if ($pending >= self::BACKLOG_WARN) {
                    throw new RuntimeException("Telegram cannot deliver: {$pending} updates are waiting");
                }
                if ($errorAt > now()->subHour()->getTimestamp()) {
                    throw new DoctorWarning("Telegram reported a delivery error in the last hour ({$pending} waiting)");
                }

                return "webhook correct, {$pending} waiting";
            });
        }
    }

    /** @param  callable(): string  $probe */
    private function check(string $name, callable $probe): void
    {
        try {
            $this->line("OK\t{$name}\t".$probe());
        } catch (DoctorWarning $e) {
            $this->line("WARN\t{$name}\t".$e->getMessage());
        } catch (Throwable $e) {
            $this->failed = true;
            // Only this class throws a bare RuntimeException with a message written for people.
            $this->line("FAIL\t{$name}\t".($e::class === RuntimeException::class && $e->getFile() === __FILE__ ? $e->getMessage() : class_basename($e)));
        }
    }
}
