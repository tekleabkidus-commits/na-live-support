<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Support\Operations\AlertMail;
use App\Support\Settings\SettingsRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/*
| Doc 18 NFR-03 — the scheduled `ops:doctor`: one email when a problem starts, one when it ends.
| The line used to break and repair is `visitor addresses`: a setting, so nothing else moves it.
*/

const ALERT_FIXTURE_ADDRESS = 'fixture-owner@example.et';

beforeEach(function (): void {
    QuietPlatform::start();
    config(['operations.alert_email' => ALERT_FIXTURE_ADDRESS, 'mail.default' => 'array']);
    app('mail.manager')->purge('array');
    $this->scanner = new class implements MediaScanner
    {
        public int $scans = 0;

        /** @var list<ScanVerdict> what it says to the harmless file and to the test virus */
        public array $says = [ScanVerdict::Clean, ScanVerdict::Infected];

        public function scan($stream): array
        {
            return ['verdict' => $this->says[$this->scans++ % 2], 'signature' => null];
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

/** @return list<string> "started" or "solved" for each email that names the line, in order */
function alertMails(string $line = 'visitor addresses'): array
{
    $kinds = [];
    foreach (app('mail.manager')->mailer('array')->getSymfonyTransport()->messages() as $sent) {
        $mail = $sent->getOriginalMessage();
        expect($mail->getTo()[0]->getAddress())->toBe(ALERT_FIXTURE_ADDRESS);
        if (str_contains((string) $mail->getTextBody(), "- {$line}: ")) {
            $kinds[] = str_contains((string) $mail->getSubject(), __('operations.alert.started_subject', ['app' => config('app.name')], 'en')) ? 'started' : 'solved';
        }
    }

    return $kinds;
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

it('writes in English and Amharic, with the sentence of the check', function (): void {
    alertBreak();
    alertRun();

    $mail = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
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

    // An hour later it works again.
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

it('sends nothing without an address, and tells it when there is one', function (): void {
    alertBreak();
    config(['operations.alert_email' => '']);
    alertRun();
    expect(alertMails())->toBe([])->and(Artisan::output())->toContain('WARNING  problem emails: OPS_ALERT_EMAIL is empty, so nobody is told when something stops.');

    config(['operations.alert_email' => 'not an address']);
    alertRun();
    expect(alertMails())->toBe([])->and(Artisan::output())->toContain('PROBLEM  problem emails: ');

    config(['operations.alert_email' => ALERT_FIXTURE_ADDRESS]);
    alertRun();
    expect(alertMails())->toBe(['started'])->and(Artisan::output())->toContain('OK       problem emails: ');
});

it('is a registered setting of the platform, and no company can read the address', function (): void {
    $setting = app(SettingsRegistry::class)->definition(AlertMail::SETTING);
    expect($setting['tenant_editable'])->toBeFalse()->and($setting['default'])->toBe('');

    asTenant(createTenant(), function (): void {
        expect(app(App\Support\Settings\SettingsRepository::class)->get(AlertMail::SETTING))->toBe('');
    });
});

it('runs every minute, after everything else, with a lock that ends by itself', function (): void {
    $events = app(Schedule::class)->events();
    $last = end($events);
    expect($last->command)->toContain('ops:doctor --scheduled')
        ->and($last->expression)->toBe('* * * * *')
        ->and($last->withoutOverlapping)->toBeTrue()
        ->and($last->expiresAt)->toBe(5)
        ->and($last->runInBackground)->toBeFalse();
});
