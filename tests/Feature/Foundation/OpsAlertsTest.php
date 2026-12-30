<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Support\Operations\AlertMail;
use App\Support\Operations\Limits;
use App\Support\Settings\SettingsRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/*
| Doc 18 NFR-03 — the scheduled `ops:doctor`: one email when a problem starts, one when it ends.
| The line used to break and repair is `visitor addresses`: a setting, so nothing else moves it.
*/

const ALERT_FIXTURE_ADDRESS = 'fixture-owner@example.et';

const SHORT_WAITS = ['operations.limits.connect' => 1, 'operations.limits.answer' => 1, 'operations.limits.slow' => 3, 'operations.limits.whole_run' => 8];

beforeEach(function (): void {
    QuietPlatform::start();
    Sleep::fake();
    // A development stack has problems of its own. Only the test about it looks at the emails of an hour.
    config(['operations.alert_email' => ALERT_FIXTURE_ADDRESS, 'mail.default' => 'array', 'operations.emails_per_hour' => 100]);
    app('mail.manager')->purge('array');
    $this->scanner = new class implements MediaScanner
    {
        public int $scans = 0;

        /** @var list<ScanVerdict> what it says, in turn: to the harmless file, to the test virus */
        public array $says = [ScanVerdict::Clean, ScanVerdict::Infected];

        public function scan($stream): array
        {
            return ['verdict' => $this->says[$this->scans++ % count($this->says)], 'signature' => null];
        }

        public function maxBytes(): ?int
        {
            return null;
        }
    };
    app()->instance(MediaScanner::class, $this->scanner);
});

function alertBreak(bool $broken = true): void
{
    config(['trustedproxy.proxies' => $broken ? '*' : []]);
}

function alertRun(): void
{
    expect(Artisan::call('ops:doctor', ['--scheduled' => true]))->toBe(0);
}

/** @return list<string> "started", "solved" or "summary" for each email that names the line, in order */
function alertMails(string $line = 'visitor addresses'): array
{
    $kinds = [];
    foreach (alertTexts() as $sent) {
        if (str_contains($sent['text'], "- {$line}: ")) {
            foreach (['started', 'solved', 'summary'] as $kind) {
                if (str_contains($sent['subject'], __("operations.alert.{$kind}_subject", ['app' => config('app.name')], 'en'))) {
                    $kinds[] = $kind;
                }
            }
        }
    }

    return $kinds;
}

/** @return list<array{subject: string, text: string}> every email, in order */
function alertTexts(): array
{
    $texts = [];
    foreach (app('mail.manager')->mailer('array')->getSymfonyTransport()->messages() as $sent) {
        $mail = $sent->getOriginalMessage();
        expect($mail->getTo()[0]->getAddress())->toBe(ALERT_FIXTURE_ADDRESS);
        $texts[] = ['subject' => (string) $mail->getSubject(), 'text' => (string) $mail->getTextBody()];
    }

    return $texts;
}

/** Break and repair the line so many times: two changes each. */
function alertFlap(int $times): void
{
    foreach (range(1, $times) as $time) {
        alertBreak();
        alertRun();
        alertBreak(false);
        alertRun();
    }
}

/** A Telegram that answers with these codes in turn, and then always with the last one. */
function alertTelegram(array $codes): TelegramApi
{
    config(['telegram.webhook_base' => 'https://support.fixture.example']);

    return app()->instance(TelegramApi::class, new class($codes) implements TelegramApi
    {
        public int $calls = 0;

        /** @param list<int> $codes */
        public function __construct(private readonly array $codes) {}

        public function call(string $botToken, string $method, array $params = []): array
        {
            $code = $this->codes[min($this->calls++, count($this->codes) - 1)];

            return $code === 200 ? ['url' => 'https://support.fixture.example/fixture', 'pending_update_count' => 0]
                : throw TelegramApiError::fromResponse($method, $code, ['ok' => false, 'error_code' => $code, 'description' => 'fixture']);
        }

        public function fileUrl(string $botToken, string $filePath): string
        {
            return '';
        }
    });
}

function alertBot(PlatformScene $scene): string
{
    return $scene->add('telegram_bots', ['telegram_bot_id' => random_int(1, 2_000_000_000), 'username' => 'fixture_alert_bot', 'display_name' => 'Fixture', 'bot_token' => encrypt('fixture-token', false)]);
}

/** The hour of the emails is over. */
function alertHourPasses(): void
{
    foreach (['durable', 'volatile'] as $store) {
        expect(Redis::connection($store)->command('ttl', ['platform:alerts:emails']))->toBeGreaterThan(3500)->toBeLessThanOrEqual(3600);
        Redis::connection($store)->command('del', ['platform:alerts:emails', 'platform:alerts:told:visitor addresses']);
    }
}

it('sends one email when a problem starts and one when it ends, not one each run', function (): void {
    alertRun();
    expect(alertMails())->toBe([]);

    alertBreak();
    foreach (range(1, 3) as $run) {
        alertRun();
    }
    expect(alertMails())->toBe(['started']);

    alertBreak(false);
    foreach (range(1, 3) as $run) {
        alertRun();
    }
    expect(alertMails())->toBe(['started', 'solved']);

    alertBreak();
    alertRun();
    expect(alertMails())->toBe(['started', 'solved', 'started']);
});

/** @return Closure(): list<array<string, mixed>> what was logged about sent alert emails since this call */
function alertLog(): Closure
{
    $logged = new ArrayObject;
    Log::listen(static function ($line) use ($logged): void {
        expect($line->message.json_encode($line->context))->not->toContain(ALERT_FIXTURE_ADDRESS);
        if (($line->context['metric'] ?? '') === 'ops.alert_sent') {
            $logged[] = [$line->level, ...array_diff_key($line->context, ['metric' => 1])];
        }
    });

    return static fn (): array => $logged->getArrayCopy();
}

it('writes one line into the log for each alert email: which checks, started or solved, to how many addresses', function (): void {
    alertRun(); // what is always wrong on a development stack
    $log = alertLog();
    alertFlap(1);
    alertRun();
    expect($log())->toBe([
        ['info', 'started' => ['visitor addresses'], 'solved' => [], 'addresses' => 1],
        ['info', 'started' => [], 'solved' => ['visitor addresses'], 'addresses' => 1],
    ]);

    // The hour is full: a held change writes nothing, the summary one line.
    config(['operations.emails_per_hour' => 0]);
    alertBreak();
    alertRun();
    expect($log())->toHaveCount(2);
    config(['operations.emails_per_hour' => 100]);
    alertRun();
    expect($log())->toHaveCount(3)->and($log()[2])->toBe(['info', 'started' => ['visitor addresses'], 'solved' => [], 'addresses' => 1]);
});

it('counts an email that was sent also when the log cannot be written', function (): void {
    alertRun();
    foreach (['durable', 'volatile'] as $store) {
        Redis::connection($store)->command('del', ['platform:alerts:emails']);
    }
    config(['operations.emails_per_hour' => 1]);
    Log::listen(static fn ($line) => ($line->context['metric'] ?? '') === 'ops.alert_sent' ? throw new RuntimeException('fixture: the log is away') : null);
    $errors = 0;
    Log::listen(static function ($line) use (&$errors): void {
        $errors += str_contains($line->message, 'could not send its email') ? 1 : 0;
    });

    alertFlap(1);
    expect(alertMails())->toBe(['started'], 'the hour is full after one email, so "solved" waits for the summary')
        ->and($errors)->toBe(0);
});

it('writes no such line when the email could not be sent', function (): void {
    alertRun();
    $log = alertLog();
    config(['mail.default' => 'log']);
    alertBreak();
    alertRun();
    expect($log())->toBe([]);
});

it('writes in English and Amharic, with the sentence of the check', function (): void {
    alertBreak();
    alertRun();

    $mail = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    foreach (['en', 'am'] as $locale) {
        expect($mail->getSubject())->toContain(__('operations.alert.started_subject', ['app' => config('app.name')], $locale))
            ->and($mail->getTextBody())->toContain(__('operations.alert.started_intro', [], $locale));
    }
    expect($mail->getTextBody())->toContain('- visitor addresses: Every sender is trusted.')->not->toContain('operations.alert');
});

it('after a cache restart never says "solved" wrongly, and never loses a problem that is still there', function (): void {
    $forget = static function (string ...$stores): void {
        foreach ($stores as $store) {
            Redis::connection($store)->command('del', ['platform:alerts:open']);
        }
    };
    alertBreak();
    alertRun();

    // The queue cache restarts empty while the problem is still there: the other one remembers.
    $forget('durable');
    alertRun();
    $forget('volatile');
    alertRun();
    expect(count(alertMails()))->toBeLessThanOrEqual(2)->and(alertMails())->not->toContain('solved');

    // Both restart: it is told again, so it is not lost.
    $forget('durable', 'volatile');
    $before = count(alertMails());
    alertRun();
    expect(alertMails())->toHaveCount($before + 1)->not->toContain('solved');

    // Both restart and the problem ended meanwhile: nothing is known, so nothing is claimed.
    $forget('durable', 'volatile');
    alertBreak(false);
    alertRun();
    expect(alertMails())->toHaveCount($before + 1)->not->toContain('solved');
});

it('still tells it once when the queue cache itself is away, and when it is back', function (): void {
    $address = config('database.redis.durable.host');
    config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1]);
    QuietPlatform::reconnect();
    alertRun();
    alertRun();
    expect(alertMails('queue cache'))->toBe(['started']);

    config(['database.redis.durable.host' => $address, 'database.redis.durable.port' => 6379]);
    QuietPlatform::reconnect();
    alertRun();
    alertRun();
    expect(alertMails('queue cache'))->toBe(['started', 'solved']);
});

it('tries again when an email could not be sent', function (): void {
    alertBreak();
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
    app('mail.manager')->purge('smtp');
    alertRun();

    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails())->toBe(['started']);

    alertBreak(false);
    config(['mail.default' => 'smtp']);
    alertRun();
    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails())->toBe(['started', 'solved']);
});

it('never calls a fault solved because it became old, and tells the next one', function (): void {
    config(['egress.mode' => 'app', 'egress.off' => ['ai', 'sms']]);
    PlatformScene::play(function (PlatformScene $scene): void {
        [$reply, $message] = [$scene->reply($scene->chat(), 6), $scene->customerWrites($chat = $scene->chat(), 6)];
        alertRun();
        PlatformScene::db()->table('messages')->whereIn('id', [$reply, $message])->update(['created_at' => PlatformScene::ago(1450), 'updated_at' => PlatformScene::ago(1450)]);
        PlatformScene::db()->table('conversations')->where('id', $chat)->update(['last_customer_message_at' => PlatformScene::ago(1450)]);
        alertRun();
        expect([alertMails('waiting replies'), alertMails('messages without a ticket')])->toBe([['started'], ['started']]);

        $scene->reply($scene->chat(), 6);
        $scene->customerWrites($scene->chat(), 6);
        alertRun();
        expect([alertMails('waiting replies'), alertMails('messages without a ticket')])->toBe([['started', 'started'], ['started', 'started']]);
    });
});

it('does not call a lost reply solved because an older one of the chat was tried again', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $chat = $scene->chat();
        $failed = $scene->reply($chat, 20, 'failed_final');
        $lost = $scene->reply($chat, 19);
        alertRun();
        PlatformScene::db()->table('messages')->where('id', $failed)->update(['delivery_state' => 'sent', 'updated_at' => PlatformScene::ago(1)]);
        alertRun();
        PlatformScene::db()->table('messages')->where('id', $failed)->update(['updated_at' => PlatformScene::ago(7)]);
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started']);

        PlatformScene::db()->table('messages')->where('id', $lost)->update(['delivery_state' => 'sent']);
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started', 'solved']);
    });
});

it('remembers nothing as told when the email only goes into the log', function (): void {
    alertBreak();
    config(['mail.default' => 'log']);
    alertRun();
    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails())->toBe(['started']);
});

it('tells about the scanner a minute later when the email could not be sent', function (): void {
    $this->scanner->says = [ScanVerdict::Unavailable, ScanVerdict::Unavailable];
    config(['mail.default' => 'log']);
    alertRun();
    $looked = $this->scanner->scans;
    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails('virus scanner'))->toBe(['started'])->and($this->scanner->scans)->toBe($looked);
});

it('runs as a real process, the way the scheduler starts it', function (): void {
    $run = new Process([PHP_BINARY, 'artisan', 'ops:doctor', '--scheduled'], base_path(), ['OPS_ALERT_EMAIL' => '']);
    $run->run();
    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
});

it('waits two minutes after a start', function (): void {
    alertBreak();
    QuietPlatform::runningFor(119.0);
    alertRun();
    expect(alertMails())->toBe([])->and($this->scanner->scans)->toBe(0);

    QuietPlatform::runningFor(121.0);
    alertRun();
    expect(alertMails())->toBe(['started']);
});

it('asks the paid scanner once an hour, and says nothing about it in between', function (): void {
    $this->scanner->says = [ScanVerdict::Unavailable, ScanVerdict::Unavailable];
    alertRun();
    $looked = $this->scanner->scans;
    alertRun();
    expect($looked)->toBeGreaterThan(0)->and($this->scanner->scans)->toBe($looked)
        ->and(alertMails('virus scanner'))->toBe(['started']);

    // An hour later it works again. The hour is the lifetime of the answer in the cache.
    expect(cache()->getStore()->connection()->command('ttl', [cache()->getStore()->getPrefix().'platform:alerts:scanner']))->toBeGreaterThan(3500)->toBeLessThanOrEqual(3600);
    $this->scanner->says = [ScanVerdict::Clean, ScanVerdict::Infected];
    $this->scanner->scans = 0;
    cache()->forget('platform:alerts:scanner');
    alertRun();
    expect($this->scanner->scans)->toBe(2)->and(alertMails('virus scanner'))->toBe(['started', 'solved']);

    // By hand it is always tested, and nobody gets an email.
    $mails = count(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages());
    alertBreak();
    Artisan::call('ops:doctor');
    expect($this->scanner->scans)->toBe(4)
        ->and(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->toHaveCount($mails);
});

it('closes the line of something that is gone, but not when it could not look', function (): void {
    Redis::connection('durable')->command('hset', ['platform:alerts:open', 'Telegram bot @fixture_gone_bot', '1']);
    config(['telegram.webhook_base' => 'https://support.fixture.example']);
    config(['database.connections.pgsql_platform.port' => 1]);
    DB::purge('pgsql_platform');
    alertRun();
    expect(alertMails('Telegram bot @fixture_gone_bot'))->toBe([]);

    config(['database.connections.pgsql_platform.port' => config('database.connections.pgsql.port')]);
    DB::purge('pgsql_platform');
    alertRun();
    expect(alertMails('Telegram bot @fixture_gone_bot'))->toBe(['solved'])->and(alertMails('Telegram bots'))->toBe(['started', 'solved'])
        ->and(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody())->toContain('- Telegram bots: can be read again');
});

/** Runs the scheduled command in its own process (tests/Support/doctor-in-trouble.php). */
function alertProcess(array $config, string $trouble = '', int $patience = 45, array $environment = [], array $platform = []): Process
{
    $run = new Process([PHP_BINARY, 'tests/Support/doctor-in-trouble.php', json_encode($config + ['operations.alert_email' => ALERT_FIXTURE_ADDRESS, 'mail.default' => 'array', 'trustedproxy.proxies' => '*'], JSON_THROW_ON_ERROR), $trouble, json_encode($platform, JSON_THROW_ON_ERROR)], base_path(), $environment, timeout: $patience);
    try {
        $run->run();
    } catch (ProcessSignaledException) {
        // The caller asks for it.
    }

    return $run;
}

it('still tells everything when a service takes the call and never answers: ', function (string $line, Closure $settings): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0'); // the kernel takes the call, nobody ever answers
    $run = alertProcess($settings((int) substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1)));

    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
    $mails = json_decode($run->getOutput(), true);
    // What was wrong on our side did not wait for that service.
    expect($mails[0])->toContain('- visitor addresses: ')
        ->and(implode("\n", $mails))->toContain("- {$line}: ");
    fclose($silent);
})->with([
    // With the real numbers of config/operations.php; the others with short ones, to save time.
    'file storage' => ['file storage', fn (int $port): array => ['filesystems.disks.media.endpoint' => "http://127.0.0.1:{$port}"]],
    'search' => ['search', fn (int $port): array => SHORT_WAITS + ['services.meilisearch.host' => "http://127.0.0.1:{$port}"]],
    'WebSockets' => ['live updates (WebSockets)', fn (int $port): array => SHORT_WAITS + ['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => $port, 'scheme' => 'http', 'useTLS' => false]]],
    'mail server' => ['email', fn (int $port): array => SHORT_WAITS + ['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array'], 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => $port]],
    'fast cache' => ['fast cache', fn (int $port): array => SHORT_WAITS + ['database.redis.volatile.host' => '127.0.0.1', 'database.redis.volatile.port' => $port]],
    'queue cache' => ['queue cache', fn (int $port): array => SHORT_WAITS + ['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => $port]],
    'virus scanner' => ['virus scanner', fn (int $port): array => SHORT_WAITS + ['operations.limits.scanner' => 1, 'media.scanner' => 'clamd', 'media.clamd.host' => '127.0.0.1', 'media.clamd.port' => $port]],
    'database' => ['company separation', fn (int $port): array => SHORT_WAITS + ['database.connections.pgsql.host' => '127.0.0.1', 'database.connections.pgsql.port' => $port, 'database.connections.pgsql_platform.host' => '127.0.0.1', 'database.connections.pgsql_platform.port' => $port, 'database.connections.pgsql_migrator.host' => '127.0.0.1', 'database.connections.pgsql_migrator.port' => $port]],
]);

it('does not wait for a query that is locked out', function (): void {
    $lock = DB::connection('pgsql_migrator');
    $lock->beginTransaction();
    try {
        $lock->statement('LOCK TABLE message_dead_letters IN ACCESS EXCLUSIVE MODE');
        $run = alertProcess(SHORT_WAITS + ['operations.limits.database' => 1], patience: 30);
    } finally {
        $lock->rollBack();
    }
    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput())
        ->and(json_decode($run->getOutput(), true)[0])->toContain('- visitor addresses: ')->toContain('- parked messages: ');
});

it('does not wait long for Telegram', function (): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    app(TelegramApi::class); // the platform has made its own already, with its own longer waits
    config(['operations.limits.connect' => 1, 'operations.limits.answer' => 1, 'telegram.api_base' => 'http://telegram.fixture.example', 'telegram.egress_proxy' => 'http://'.stream_socket_get_name($silent, false)]);
    app(Limits::class)->apply();

    $from = hrtime(true);
    expect(fn () => app(TelegramApi::class)->call('fixture-token', 'getWebhookInfo'))->toThrow(TelegramTransportError::class)
        ->and((hrtime(true) - $from) / 1e9)->toBeGreaterThan(0.9)->toBeLessThan(4.0);
    fclose($silent);
});

it('is stopped by the operating system when nothing else helps, and the next run tells where', function (): void {
    alertBreak();
    $run = alertProcess(['operations.limits.kill' => 5, 'operations.ask_again_after' => 0], 'hang', patience: 20);
    expect($run->hasBeenSignaled())->toBeTrue()->and($run->getTermSignal())->toBe(SIGALRM)
        ->and(Redis::connection('durable')->command('hkeys', ['platform:alerts:open']))->toContain('visitor addresses'); // told before it hung

    alertRun();
    expect(alertMails('virus scanner'))->toBe(['started'])->and($this->scanner->scans)->toBe(0)
        ->and(collect(alertTexts())->pluck('text')->implode("\n"))->toContain('- virus scanner: It did not answer, and the look at it had to be stopped');

    // An hour later it is asked again.
    cache()->forget('platform:alerts:scanner');
    alertRun();
    expect($this->scanner->scans)->toBe(2)->and(alertMails('virus scanner'))->toBe(['started', 'solved']);
});

it('does not blame a service when a deploy stopped the run', function (): void {
    alertProcess(['operations.limits.kill' => 5, 'operations.ask_again_after' => 0], 'hang', patience: 20);
    expect(Redis::connection('durable')->command('get', ['platform:alerts:looking']))->toBe('virus scanner')
        ->and(Redis::connection('durable')->command('ttl', ['platform:alerts:looking']))->toBeGreaterThan(150)->toBeLessThan(5 * 60 - 30);
    QuietPlatform::runningFor(30.0);
    alertRun();
    QuietPlatform::runningFor(130.0);
    alertRun();
    expect(alertMails('virus scanner'))->toBe([])->and($this->scanner->scans)->toBe(2);
});

it('sends an email when the database can only be read, and leaves no row in it when it can be written', function (): void {
    $run = alertProcess([]);
    expect($run->getOutput())->not->toContain('saving to the database')
        ->and(DB::connection('pgsql_platform')->table('cache')->count())->toBe(0);

    $run = alertProcess([], environment: ['PGOPTIONS' => '-c default_transaction_read_only=on']);
    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput())
        ->and(implode("\n", json_decode($run->getOutput(), true)))->toContain('- saving to the database: ');
});

it('sends one email about a database that hangs for a moment, and one when it is over', function (): void {
    alertRun(); // what is always wrong on a development stack is told
    $known = count(alertTexts());
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1);
    $away = [];
    foreach (['pgsql', 'pgsql_platform', 'pgsql_migrator'] as $login) {
        $away += ["database.connections.{$login}.host" => '127.0.0.1', "database.connections.{$login}.port" => $port];
    }
    $mails = json_decode(alertProcess(SHORT_WAITS + $away + ['trustedproxy.proxies' => []])->getOutput(), true);
    fclose($silent);
    expect($mails)->toHaveCount(1)
        ->and($mails[0])->toContain('- database: ')->toContain('- time for all lines: ');

    alertRun();
    expect(array_slice(alertTexts(), $known))->toHaveCount(1)
        ->and(alertMails('database'))->toBe(['solved'])->and(alertMails('time for all lines'))->toBe(['solved']);
});

it('waits with its email until the end when our own side was slow, and sends it at once when it was not', function (): void {
    alertRun();
    $known = count(alertTexts());
    $this->scanner->says = [ScanVerdict::Unavailable];
    $breakTwo = static function (): void {
        cache()->forget('platform:alerts:scanner');
        alertRun();
    };
    alertBreak();
    config(['operations.limits.slow' => 0]);
    $breakTwo();
    expect(array_slice(alertTexts(), $known))->toHaveCount(1)
        ->and(alertMails())->toBe(['started'])->and(alertMails('virus scanner'))->toBe(['started']);

    // What is over is always told together, at the end: it is no alarm.
    config(['operations.limits.slow' => 10]);
    $this->scanner->says = [ScanVerdict::Clean, ScanVerdict::Infected];
    $this->scanner->scans = 0;
    alertBreak(false);
    $breakTwo();
    expect(array_slice(alertTexts(), $known))->toHaveCount(2)
        ->and(alertMails())->toBe(['started', 'solved'])->and(alertMails('virus scanner'))->toBe(['started', 'solved']);
});

it('tells it again when the same fault has become much bigger: ', function (string $line, Closure $one): void {
    PlatformScene::play(function (PlatformScene $scene) use ($line, $one): void {
        $more = static function (int $times) use ($scene, $one): void {
            foreach (range(1, $times) as $time) {
                $one($scene);
            }
            alertRun();
        };
        $more(1);
        expect(alertMails($line))->toBe(['started']);
        $more(4); // 5: five times as many, but only four more
        expect(alertMails($line))->toBe(['started']);
        $more(1); // 6
        expect(alertMails($line))->toBe(['started', 'started']);
        $more(5); // 11: five more, but not twice as many
        expect(alertMails($line))->toBe(['started', 'started']);
        $more(1); // 12
        expect(alertMails($line))->toBe(['started', 'started', 'started']);
    });
})->with([
    ['waiting replies', fn (PlatformScene $scene) => $scene->reply($scene->chat(), 6)],
    ['messages without a ticket', fn (PlatformScene $scene) => $scene->customerWrites($scene->chat(), 10)],
]);

it('tells the next fault after most of the last one went away by itself', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $lost = array_map(static fn (): string => $scene->reply($scene->chat(), 6), range(1, 12));
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started']);

        // Eleven go out after all. One is lost, so the line stays open for a day.
        PlatformScene::db()->table('messages')->whereIn('id', array_slice($lost, 1))->update(['delivery_state' => 'sent', 'updated_at' => PlatformScene::ago(6)]);
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started']);

        array_map(static fn (): string => $scene->reply($scene->chat(), 6), range(1, 6)); // 7 now: fewer than 12, but a new fault
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started', 'started']);
    });
});

it('tells the first number after a time when nobody could count', function (): void {
    $port = config('database.connections.pgsql_platform.port');
    config(['database.connections.pgsql_platform.port' => 1]);
    DB::purge('pgsql_platform');
    alertRun();
    config(['database.connections.pgsql_platform.port' => $port]);
    DB::purge('pgsql_platform');
    expect(alertMails('waiting replies'))->toBe(['started']);

    PlatformScene::play(function (PlatformScene $scene): void {
        $scene->reply($scene->chat(), 6);
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started', 'started'])
            ->and(collect(alertTexts())->last(fn (array $mail): bool => str_contains($mail['text'], 'waiting replies'))['text'])->toContain('1 reply(s) to customers');
        alertRun();
        expect(alertMails('waiting replies'))->toBe(['started', 'started']);
    });
});

it('says what it had no time for, and calls none of it solved', function (): void {
    alertBreak();
    alertRun();
    alertBreak(false);
    config(['operations.limits.whole_run' => 0]);
    alertRun();
    expect(alertMails())->toBe(['started'])->and(alertMails('time for all lines'))->toBe(['started'])
        ->and(collect(alertTexts())->last()['text'])->toContain('visitor addresses');

    config(['operations.limits.whole_run' => 30]);
    alertRun();
    expect(alertMails())->toBe(['started', 'solved'])->and(alertMails('time for all lines'))->toBe(['started', 'solved']);
});

it('asks a service that failed once more in the same run', function (): void {
    $this->scanner->says = [ScanVerdict::Unavailable, ScanVerdict::Clean, ScanVerdict::Infected];
    alertRun();
    expect(alertMails('virus scanner'))->toBe([])->and($this->scanner->scans)->toBe(3);
    // The other two are always wrong on a development stack: the email and the live updates.
    Sleep::assertSlept(static fn (Carbon\CarbonInterval $pause): bool => (int) $pause->totalSeconds === 2, times: 3);

    // Not in a run by hand: that one shows what it sees.
    $this->scanner->scans = 0;
    Artisan::call('ops:doctor');
    expect(Artisan::output())->toContain('PROBLEM  virus scanner: ')->and($this->scanner->scans)->toBe(1);
});

it('asks Telegram once more too, and tells it when both answers were bad', function (array $codes, array $mails): void {
    $telegram = alertTelegram($codes);
    PlatformScene::play(function (PlatformScene $scene): void {
        alertBot($scene);
        alertRun();
    });
    expect(alertMails('Telegram bot @fixture_alert_bot'))->toBe($mails)->and($telegram->calls)->toBe(2);
})->with([
    'one bad answer' => [[502, 200], []],
    'two bad answers' => [[502], ['started']],
]);

it('calls a phone solved only when somebody has confirmed it again, and says when that is forgotten', function (): void {
    alertTelegram([200]);
    PlatformScene::play(function (PlatformScene $scene): void {
        $phone = ['bot_id' => alertBot($scene), 'account_user_id' => 900001234, 'account_name' => 'Fixture Phone', 'user_chat_id' => 900001234];
        $scene->add('telegram_business_connections', $phone + ['connection_id' => 'fixture-1', 'state' => 'revoked', 'confirmed_at' => PlatformScene::ago(3000), 'last_state_changed_at' => PlatformScene::ago(20)]);
        $now = static function (string $id, array $values): array {
            PlatformScene::db()->table('telegram_business_connections')->where('id', $id)->update($values);
            alertRun();

            return alertMails('Telegram account ...1234 of @fixture_alert_bot');
        };
        alertRun();
        $again = $scene->add('telegram_business_connections', $phone + ['connection_id' => 'fixture-2', 'state' => 'pending', 'last_state_changed_at' => PlatformScene::ago(1)]);

        expect($now($again, ['state' => 'pending']))->toBe(['started'])
            ->and($now($again, ['last_state_changed_at' => PlatformScene::ago(11)]))->toBe(['started', 'started'])
            ->and(collect(alertTexts())->last()['text'])->toContain('until somebody confirms it')
            ->and($now($again, ['state' => 'active', 'confirmed_at' => PlatformScene::ago(0)]))->toBe(['started', 'started', 'solved']);
    });
});

/** A mail server that has the whole email and then says this; null: nothing at all. */
function alertServer(?int $code): object
{
    $server = new class($code) extends AbstractTransport
    {
        public int $taken = 0;

        public function __construct(private readonly ?int $code)
        {
            parent::__construct();
        }

        public function __toString(): string
        {
            return 'fixture';
        }

        protected function doSend(SentMessage $message): void
        {
            $this->taken++;
            $e = $this->code === null ? new TransportException('Connection timed out.') : new UnexpectedResponseException('fixture', $this->code);
            $e->appendDebug("> DATA\r\n< 354 go ahead\r\n");
            throw $e;
        }
    };
    Mail::extend('fixture-server', static fn (): AbstractTransport => $server);
    config(['mail.default' => 'fixture', 'mail.mailers.fixture' => ['transport' => 'fixture-server']]);

    return $server;
}

it('does not send an email every minute when the mail server takes it and gives no answer', function (): void {
    config(['operations.emails_per_hour' => 4]);
    $server = alertServer(null);
    alertBreak();
    foreach (range(1, 5) as $run) {
        alertRun();
    }
    expect($server->taken)->toBe(2); // and then nothing before the hour is over

    // It was perhaps not delivered, and the problem has ended: the next email says how it is.
    config(['mail.default' => 'array']);
    alertBreak(false);
    alertRun();
    expect(alertMails())->toBe([]);
    alertHourPasses();
    alertRun();
    alertRun();
    expect(alertMails())->toBe(['summary'])->and(collect(alertTexts())->last()['text'])->toContain(__('operations.alert.summary_over', [], 'en'));
});

it('tells it when a part stops again after a "solved" that nobody confirmed', function (): void {
    alertBreak();
    alertRun();
    alertServer(null);
    alertBreak(false);
    alertRun();

    config(['mail.default' => 'array']);
    alertBreak();
    alertRun();
    expect(alertMails())->toBe(['started', 'summary'])->and(collect(alertTexts())->last()['text'])->toContain(__('operations.alert.summary_broken', [], 'en'));
});

it('tries again in a minute when the mail server refused the email', function (): void {
    config(['operations.emails_per_hour' => 4]);
    $server = alertServer(451);
    alertBreak();
    foreach (range(1, 6) as $run) {
        alertRun();
    }
    expect($server->taken)->toBe(6);
    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails())->toBe(['started']);
});

it('tells a new fault of the same phone', function (string $first, string $then, array $words): void {
    alertTelegram([200]);
    PlatformScene::play(function (PlatformScene $scene) use ($first, $then, $words): void {
        $phone = $scene->add('telegram_business_connections', ['bot_id' => alertBot($scene), 'connection_id' => 'fixture-1', 'account_user_id' => 900001234, 'account_name' => 'Fixture Phone', 'user_chat_id' => 900001234, 'state' => $first, 'confirmed_at' => PlatformScene::ago(3000), 'last_state_changed_at' => PlatformScene::ago(20)]);
        alertRun();
        PlatformScene::db()->table('telegram_business_connections')->where('id', $phone)->update(['state' => $then, 'last_state_changed_at' => PlatformScene::ago(2)]);
        alertRun();
        alertRun();
        expect(alertMails('Telegram account ...1234 of @fixture_alert_bot'))->toBe(['started', 'started'])
            ->and(collect(alertTexts())->last()['text'])->toContain(...$words);
    });
})->with([
    'disconnected, then paused' => ['revoked', 'paused', ['It is paused']],
    'paused, then disconnected' => ['paused', 'revoked', ['It was disconnected']],
]);

it('does not blame a service because of a cache that could not forget', function (): void {
    foreach (['looking' => 'search', 'stale:volatile' => '1'] as $key => $value) {
        Redis::connection($key === 'looking' ? 'volatile' : 'durable')->command('setex', ["platform:alerts:{$key}", 200, $value]);
    }
    alertRun();
    expect(collect(alertTexts())->pluck('text')->implode("\n"))->not->toContain('had to be stopped');
});

it('gives a cache back what it lost, so that the other one may fail next', function (): void {
    alertBreak();
    alertRun();
    Redis::connection('volatile')->command('del', ['platform:alerts:open']);
    alertRun();
    expect(Redis::connection('volatile')->command('hkeys', ['platform:alerts:open']))->toContain('visitor addresses');
    Redis::connection('durable')->command('del', ['platform:alerts:open']);
    alertRun();
    expect(alertMails())->toBe(['started']);
});

it('does not believe a cache that kept old news', function (): void {
    alertBreak();
    alertRun();

    // One cache is away while the problem ends.
    $address = config('database.redis.durable.host');
    config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1]);
    QuietPlatform::reconnect();
    alertBreak(false);
    alertRun();
    expect(alertMails())->toBe(['started', 'solved']);

    // It comes back and still knows the problem as open. The same problem starts again.
    config(['database.redis.durable.host' => $address, 'database.redis.durable.port' => 6379]);
    QuietPlatform::reconnect();
    alertBreak();
    alertRun();
    expect(alertMails())->toBe(['started', 'solved', 'started']);
});

it('forgets what it held back about a part that is gone', function (): void {
    alertRun();
    foreach (['durable', 'volatile'] as $store) {
        Redis::connection($store)->command('hset', ['platform:alerts:held', 'Telegram bot @fixture_gone', '1']);
        Redis::connection($store)->command('del', ['platform:alerts:emails']);
    }
    // First seen at the end of a run, like everything that is outside.
    $this->scanner->says = [ScanVerdict::Unavailable];
    cache()->forget('platform:alerts:scanner');
    alertRun();
    expect(alertMails('virus scanner'))->toBe(['started'])
        ->and(Redis::connection('durable')->command('hgetall', ['platform:alerts:held']))->toBe([]);
});

it('sends four emails in an hour about something that goes on and off, and then one about all of it', function (): void {
    alertRun(); // what is always wrong on a development stack
    $before = count(alertTexts());
    foreach (['durable', 'volatile'] as $store) {
        Redis::connection($store)->command('del', ['platform:alerts:emails']);
    }
    config(['operations.emails_per_hour' => (require config_path('operations.php'))['emails_per_hour']]);
    $mails = static fn (): array => array_slice(alertTexts(), $before);

    alertFlap(5);
    expect($mails())->toHaveCount(4)->and(alertMails())->toBe(['started', 'solved', 'started', 'solved']);
    foreach (['en', 'am'] as $locale) {
        $last = __('operations.alert.last_of_hour', [], $locale);
        expect($mails()[3]['text'])->toContain($last)->and($mails()[2]['text'])->not->toContain($last);
    }

    // Something else breaks in that hour: it is told at once.
    config(['session.secure' => null, 'logging.channels.stack.channels' => ['bare'], 'logging.channels.bare' => ['driver' => 'errorlog'], 'logging.default' => 'stack']);
    alertRun();
    expect(alertMails('log cleaner'))->toBe(['started'])->and($mails())->toHaveCount(5);

    alertHourPasses();
    alertRun();
    expect($mails())->toHaveCount(6)->and(alertMails())->toBe(['started', 'solved', 'started', 'solved', 'summary'])
        ->and($mails()[5]['text'])->toContain(__('operations.alert.summary_over', [], 'en'))->toContain(__('operations.alert.summary_next', [], 'en'))->toContain(__('operations.alert.summary_next', [], 'am'))->not->toContain(__('operations.alert.summary_broken', [], 'en'));

    // It never stops: one email an hour from now on, with how it is at that moment.
    alertFlap(3);
    expect($mails())->toHaveCount(6);
    alertBreak();
    alertRun();
    alertHourPasses();
    alertRun();
    expect($mails())->toHaveCount(7)->and($mails()[6]['text'])->toContain(__('operations.alert.summary_broken', [], 'am'));

    // Then it is quiet for an hour, and the next change is told at once again.
    alertHourPasses();
    alertBreak(false);
    alertRun();
    expect($mails())->toHaveCount(8)->and(alertMails())->toBe(['started', 'solved', 'started', 'solved', 'summary', 'summary', 'solved']);
});

it('tells about a newer parked message although an older one is still there, and never calls the old one solved', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        $park = fn (int $minutesAgo): string => $scene->add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'bot-1', 'payload' => '{}', 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 3, 'status' => 'parked', 'created_at' => PlatformScene::ago($minutesAgo)]);
        $old = $park(60);
        alertRun();
        alertRun();
        expect(alertMails('parked messages'))->toBe(['started']);
        $new = $park(5);
        alertRun();
        alertRun();
        expect(alertMails('parked messages'))->toBe(['started', 'started']);

        PlatformScene::db()->table('message_dead_letters')->whereIn('id', [$old, $new])->update(['created_at' => PlatformScene::ago(1500)]);
        alertRun();
        expect(alertMails('parked messages'))->toBe(['started', 'started']);
    });
});

it('writes what Telegram said in Amharic too, and promises no email that will not come', function (): void {
    config(['telegram.webhook_base' => 'https://support.fixture.example']);
    alertTelegram([429]);
    PlatformScene::play(function (PlatformScene $scene): void {
        alertBot($scene);
        alertRun();
    });
    $text = collect(alertTexts())->pluck('text')->first(static fn (string $text): bool => str_contains($text, '- Telegram bot @fixture_alert_bot: '));
    expect($text)->toContain('did not answer correctly')->toContain('ቴሌግራም በትክክል አልመለሰም')->not->toContain('BotFather')
        ->toContain('nobody repairs within 24 hours')->toContain('በ24 ሰዓት ውስጥ ላልተስተካከለ')->toContain('ዝርዝር በእንግሊዝኛ ነው');
});

it('sends nothing without an address, and tells it when there is one', function (): void {
    alertBreak();
    config(['operations.alert_email' => '']);
    alertRun();
    expect(alertMails())->toBe([])->and(Artisan::output())->toContain('WARNING  problem emails: OPS_ALERT_EMAIL is empty, so nobody is told when something stops. Set it before a deployment, or deploy again after it.');

    config(['operations.alert_email' => 'not an address']);
    alertRun();
    expect(alertMails())->toBe([])->and(Artisan::output())->toContain('PROBLEM  problem emails: ');

    config(['operations.alert_email' => ALERT_FIXTURE_ADDRESS]);
    alertRun();
    expect(alertMails())->toBe(['started'])->and(Artisan::output())->toContain('OK       problem emails: ');
});

/** What `ops:doctor --test-alert` says. */
function alertAskForTest(int $exit = 0): string
{
    expect(Artisan::call('ops:doctor', ['--test-alert' => true]))->toBe($exit);

    return Artisan::output();
}

/** @return list<array{subject: string, text: string}> the test emails */
function alertTestMails(): array
{
    return array_values(array_filter(alertTexts(), static fn (array $sent): bool => str_contains($sent['subject'], __('operations.alert.test_subject', ['app' => config('app.name')], 'en'))));
}

/** What is remembered about problems and about the emails of the hour, in both caches. */
function alertMemory(): array
{
    $memory = [];
    foreach (['durable', 'volatile'] as $store) {
        foreach (['open', 'held'] as $key) {
            $memory[$store][$key] = Redis::connection($store)->command('hgetall', ["platform:alerts:{$key}"]);
        }
        $memory[$store]['emails'] = Redis::connection($store)->command('get', ['platform:alerts:emails']);
    }

    return $memory;
}

it('sends one test email from the next scheduled run, in both languages, and remembers nothing about it', function (): void {
    alertRun();
    $before = alertMemory();
    $others = count(alertTexts());
    $logged = [];
    Log::listen(static function ($line) use (&$logged): void {
        $logged[] = [$line->message, $line->context];
    });

    $said = alertAskForTest();
    expect($said)->toContain('Asked for one test email.')->not->toContain(ALERT_FIXTURE_ADDRESS)->not->toContain('Result:')
        ->and(alertTestMails())->toBe([]);
    Artisan::call('ops:doctor'); // a run by hand proves nothing about the scheduler, so it leaves the note
    expect(alertTestMails())->toBe([]);

    alertRun();
    alertRun();
    $mail = alertTestMails();
    expect($mail)->toHaveCount(1)
        ->and($mail[0]['subject'])->toContain('ይህ ሙከራ ብቻ ነው')
        ->and($mail[0]['text'])->toContain('It says nothing about how the system is now.')->toContain('ሥርዓቱ አሁን ስላለበት ሁኔታ ምንም አይናገርም')
        ->and(alertTexts())->toHaveCount($others + 1)
        ->and(alertMemory())->toEqual($before)
        ->and(array_values(array_filter($logged, static fn (array $line): bool => ($line[1]['metric'] ?? '') === 'ops.test_alert_sent')))->toHaveCount(1)
        ->and(alertAskForTest())->toContain('The last test alert was handed to the mail server.');
});

it('sends the real alert first and unchanged when a test alert waits', function (): void {
    config(['operations.emails_per_hour' => 1]);
    alertAskForTest();
    alertBreak();
    alertRun();

    $subjects = array_column(alertTexts(), 'subject');
    expect(alertMails())->toBe(['started'])
        ->and(alertTestMails())->toHaveCount(1)
        ->and(end($subjects))->toContain('this is only a test');

    // The hour is full: what goes on and off waits, a test does not, and it takes nobody's place.
    alertBreak(false);
    alertAskForTest();
    alertRun();
    expect(alertTestMails())->toHaveCount(2)->and(alertMails())->toBe(['started']);
    alertHourPasses();
    alertRun();
    expect(alertMails())->toBe(['started', 'summary']);
});

it('keeps only one test alert waiting, for ten minutes, and says when no run took it', function (): void {
    alertAskForTest();
    Redis::connection('durable')->command('expire', ['platform:alerts:test', 560]);
    expect(alertAskForTest())->toContain('One is already waiting')->not->toContain('Asked for one');
    expect(Redis::connection('durable')->command('ttl', ['platform:alerts:test']))->toBeLessThanOrEqual(560); // not longer than it was
    foreach (['durable', 'volatile'] as $store) {
        expect(Redis::connection($store)->command('ttl', ['platform:alerts:test']))->toBeGreaterThan(550)->toBeLessThanOrEqual(600)
            ->and(Redis::connection($store)->command('get', ['platform:alerts:test']))->toBe('1');
        Redis::connection($store)->command('del', ['platform:alerts:test']); // ten minutes later
    }
    expect(alertAskForTest())->toContain('no scheduled run took it within 10 minutes')->toContain('Asked for one test email.');
});

it('leaves no note when nobody would get the test email', function (string $address, string $says): void {
    config(['operations.alert_email' => $address]);
    expect(alertAskForTest(1))->toContain($says)->not->toContain('Asked for');
    config(['operations.alert_email' => ALERT_FIXTURE_ADDRESS]);
    alertRun();
    expect(alertTestMails())->toBe([]);
})->with([
    'no address' => ['', 'No address is set (OPS_ALERT_EMAIL)'],
    'a wrong address' => ['not an address', 'OPS_ALERT_EMAIL is not an email address'],
]);

it('says it when a test email could not be sent, and never says that it was', function (?int $code): void {
    alertRun(); // what is always wrong on a development stack is told
    $server = alertServer($code);
    $logged = [];
    Log::listen(static function ($line) use (&$logged): void {
        $logged[] = json_encode([$line->message, $line->context]);
    });
    alertAskForTest();
    alertRun();
    expect($server->taken)->toBe(1)
        ->and(implode("\n", $logged))->toContain('could not send its email')->not->toContain('ops.test_alert_sent')->not->toContain(ALERT_FIXTURE_ADDRESS)
        ->and(alertAskForTest())->toContain('the mail server has not confirmed it');
})->with(['refused' => 451, 'no answer' => null]);

it('tries a real alert again although a test alert was asked for', function (): void {
    $server = alertServer(451);
    alertAskForTest();
    alertBreak();
    alertRun();
    expect($server->taken)->toBe(1); // the real one; the test does not wait for the same mail server again

    config(['mail.default' => 'array']);
    alertRun();
    expect(alertMails())->toBe(['started'])->and(alertTestMails())->toBe([]);
});

it('says it when no email can leave this platform, and leaves no note', function (): void {
    config(['mail.default' => 'log']);
    expect(alertAskForTest(1))->toContain('MAIL_MAILER is "log"')->not->toContain('Asked for');
    config(['mail.default' => 'array']);
    alertRun();
    expect(alertTestMails())->toBe([]);
});

it('says it when no note can be left', function (): void {
    config(['database.redis.durable.port' => 1, 'database.redis.volatile.port' => 1]);
    QuietPlatform::reconnect();
    expect(alertAskForTest(1))->toContain('Both caches do not answer');
});

it('keeps a test alert that was asked for right after a start', function (): void {
    QuietPlatform::runningFor(60.0);
    alertAskForTest();
    alertRun();
    expect(alertTestMails())->toBe([]);
    QuietPlatform::runningFor(121.0);
    alertRun();
    expect(alertTestMails())->toHaveCount(1);
});

it('does not believe the old note of a cache that was away', function (string $gone): void {
    $port = config("database.redis.{$gone}.port");
    $away = static function (bool $away) use ($gone, $port): void {
        config(["database.redis.{$gone}.port" => $away ? 1 : $port]);
        QuietPlatform::reconnect();
    };
    alertRun();
    alertAskForTest();
    $away(true);
    alertRun();
    expect(alertTestMails())->toHaveCount(1);

    $away(false); // it still has the note, and "asked"
    expect(alertAskForTest())->toContain('was handed to the mail server')->toContain('Asked for one');
    alertRun();
    alertRun();
    expect(alertTestMails())->toHaveCount(2);

    alertAskForTest();
    $away(true);
    alertRun();
    $away(false); // and now a run comes first
    alertRun();
    alertRun();
    expect(alertTestMails())->toHaveCount(3)->and(alertAskForTest())->toContain('was handed to the mail server');
})->with(['durable', 'volatile']);

it('is a registered setting of the platform, and no company can read the address', function (): void {
    $setting = app(SettingsRegistry::class)->definition(AlertMail::SETTING);
    expect($setting['tenant_editable'])->toBeFalse()->and($setting['default'])->toBe('');

    asTenant(createTenant(), function (): void {
        expect(app(App\Support\Settings\SettingsRepository::class)->get(AlertMail::SETTING))->toBe('');
    });
});

it('runs every minute, before everything else and beside it, with a lock that ends by itself', function (): void {
    $first = app(Schedule::class)->events()[0];
    expect($first->command)->toContain('ops:doctor --scheduled')
        ->and($first->expression)->toBe('* * * * *')
        ->and($first->withoutOverlapping)->toBeTrue()
        ->and($first->expiresAt)->toBe(5)
        ->and($first->runInBackground)->toBeTrue();
});

it('tells about a silent database soon, although each program asks it something at its start', function (): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $from = hrtime(true);
    // Not as "testing": then the platform leaves out what it does at every other start.
    $run = alertProcess(SHORT_WAITS, patience: 80, platform: ['APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1)]);
    $seconds = (hrtime(true) - $from) / 1e9;
    fclose($silent);

    expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput())
        ->and(implode("\n", json_decode($run->getOutput(), true)))->toContain('- database: ')
        ->and($seconds)->toBeLessThan(25.0);
});

it('is started by the scheduler before a silent database holds the other commands', function (): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $run = new Process([PHP_BINARY, 'artisan', 'schedule:run'], base_path(), [
        'APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1),
        'OPS_ALERT_EMAIL' => '',
        'REDIS_PREFIX' => 'na-test-schedule-'.Str::random(8).'-', // the locks of the real scheduler are not touched
    ], timeout: 60);
    $run->start();
    $from = hrtime(true);
    while (! str_contains($run->getOutput(), 'ops:doctor') && $run->isRunning() && (hrtime(true) - $from) / 1e9 < 20) {
        usleep(100_000);
    }
    $said = $run->getOutput();
    $run->stop(0);
    fclose($silent); // what was started already ends now

    expect(preg_match_all('/Running \\[(.*?)\\]/', $said, $started))->toBeGreaterThan(0, $said.$run->getErrorOutput())
        ->and($started[1][0])->toContain('ops:doctor --scheduled');
});
