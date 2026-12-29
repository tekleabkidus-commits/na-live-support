<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Support\Operations\Check;
use App\Support\Operations\DatabaseChecks;
use App\Support\Operations\Finding;
use App\Support\Operations\Heartbeat;
use App\Support\Operations\ProcessChecks;
use App\Support\Operations\SafetyChecks;
use App\Support\Operations\ServiceChecks;
use App\Support\Operations\TelegramChecks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\Support\ManagedHost;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/*
| ADR 0026 — `ops:doctor`. The owner cannot read code or logs, so a check that says OK for a
| broken service is worse than no check. Each service is broken here on purpose.
*/

/** @return array{0: string, 1: string} status and sentence of one check */
function diagnose(string $group, string $name): array
{
    foreach (app($group)->all() as $check) {
        /** @var Check $check */
        if ($check->name !== $name) {
            continue;
        }
        try {
            return ['OK', ($check->probe)()];
        } catch (Finding $finding) {
            return [$finding->isProblem ? 'PROBLEM' : 'WARNING', $finding->getMessage()];
        } catch (Throwable) {
            return ['PROBLEM', $check->otherwise];
        }
    }

    throw new LogicException("no check named {$name}");
}

function scannerThatSays(ScanVerdict ...$verdicts): void
{
    app()->instance(MediaScanner::class, new class(array_values($verdicts)) implements MediaScanner
    {
        /** @param list<ScanVerdict> $verdicts */
        public function __construct(private array $verdicts) {}

        public function scan($stream): array
        {
            return ['verdict' => array_shift($this->verdicts) ?? ScanVerdict::Unavailable, 'signature' => null];
        }

        public function maxBytes(): ?int
        {
            return null;
        }
    });
}

describe('database', function (): void {
    it('really saves something to the database, takes it back, and makes the file grow', function (): void {
        // Space that a clean-up of Postgres has freed would be used again, and then nothing grows.
        DB::connection('pgsql_migrator')->statement('TRUNCATE cache');
        $size = static fn (): int => (int) DB::scalar("SELECT pg_total_relation_size('cache')");
        $before = $size();
        expect(diagnose(DatabaseChecks::class, 'saving to the database'))->toBe(['OK', 'works'])
            ->and($size() - $before)->toBeGreaterThan(80_000)
            ->and(DB::table('cache')->count())->toBe(0);
    });

    it('makes the file grow each time, also when it has free space inside', function (): void {
        $owner = DB::connection('pgsql_migrator');
        $owner->statement('TRUNCATE cache');
        foreach (range(1, 4) as $time) {
            diagnose(DatabaseChecks::class, 'saving to the database');
        }
        $owner->statement('VACUUM (TRUNCATE false) cache'); // the space of the four stays in the file
        $size = static fn (): int => (int) $owner->scalar("SELECT pg_total_relation_size('cache')");
        $before = $size();
        expect($before)->toBeGreaterThan(300_000)
            ->and(diagnose(DatabaseChecks::class, 'saving to the database'))->toBe(['OK', 'works'])
            ->and($size() - $before)->toBeGreaterThanOrEqual(80_000)
            ->and($owner->table('cache')->count())->toBe(0);
    });

    it('says it when the database can only be read', function (): void {
        DB::statement('SET TRANSACTION READ ONLY');
        [$status, $says] = diagnose(DatabaseChecks::class, 'saving to the database');
        expect($status)->toBe('PROBLEM')->and($says)->toContain('read-only');
        expect(diagnose(DatabaseChecks::class, 'database')[0])->toBe('OK'); // everything that only reads is content
    });

    it('says it when the disk of the database is full', function (): void {
        // The real thing needs a small disk of its own (tried by hand). Here a table of the same name stands in front, and Postgres raises the same error code.
        DB::connection('pgsql_migrator')->unprepared(<<<'SQL'
            DROP SCHEMA IF EXISTS fixture_full CASCADE;
            CREATE SCHEMA fixture_full;
            CREATE TABLE fixture_full.cache (LIKE public.cache);
            CREATE FUNCTION fixture_full.full() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'full' USING ERRCODE = '53100'; END $$;
            CREATE TRIGGER full_disk BEFORE INSERT ON fixture_full.cache FOR EACH ROW EXECUTE FUNCTION fixture_full.full();
            GRANT USAGE ON SCHEMA fixture_full TO app;
            GRANT INSERT ON fixture_full.cache TO app;
            SQL);
        try {
            DB::statement('SET LOCAL search_path = fixture_full, public');
            [$status, $says] = diagnose(DatabaseChecks::class, 'saving to the database');
        } finally {
            DB::rollBack();
            DB::connection('pgsql_migrator')->unprepared('DROP SCHEMA fixture_full CASCADE');
        }
        expect($status)->toBe('PROBLEM')->and($says)->toContain('disk of the database is full');
    });

    it('is happy with the real roles, tables and row security', function (): void {
        foreach (['database', 'database logins', 'company separation', 'database updates', 'stored secrets'] as $name) {
            expect(diagnose(DatabaseChecks::class, $name)[0])->toBe('OK', $name);
        }
    });

    it('names the setting for a pooler address, a combined address and a wrong login', function (): void {
        config(['database.connections.pgsql.host' => 'ep-x-pooler.eu-central-1.example']);
        expect(diagnose(DatabaseChecks::class, 'database'))->toMatchArray([0 => 'PROBLEM'])
            ->and(diagnose(DatabaseChecks::class, 'database')[1])->toContain('pooler');

        config(['database.connections.pgsql.url' => 'postgres://x']);
        expect(diagnose(DatabaseChecks::class, 'database')[1])->toContain('DB_URL');

        config(['database.connections.pgsql_migrator.username' => 'app', 'database.connections.pgsql_migrator.password' => config('database.connections.pgsql.password')]);
        DB::purge('pgsql_migrator');
        expect(diagnose(DatabaseChecks::class, 'database logins')[1])->toContain('DB_MIGRATOR_USERNAME');
        DB::purge('pgsql_migrator');
    });

    it('believes the client, not the server, about encryption', function (string $sslmode, bool $throughProvider, string $status, string $words): void {
        $test = test();
        $server = config('database.connections.pgsql');
        $proxy = $throughProvider ? new Process([PHP_BINARY, base_path('tests/Support/tls-ending-proxy.php'), $server['host'], (string) $server['port']]) : null;
        $proxy?->start();
        $port = '';
        $proxy?->waitUntil(static function (string $type, string $output) use (&$port): bool {
            $port .= $type === Process::OUT ? $output : '';

            return str_ends_with($port, "\n");
        });

        try {
            ManagedHost::boot(function () use ($test, $status, $words, $throughProvider): void {
                (fn () => $this->refreshApplication())->call($test->target ?? $test);
                [$actual, $message] = diagnose(DatabaseChecks::class, 'database');
                expect($actual)->toBe($status, $message)->and($message)->toContain($words);
                if ($throughProvider) {
                    // The false alarm: encrypted, and Postgres cannot know it.
                    expect(DB::connection()->scalar('SELECT ssl::text FROM pg_stat_ssl WHERE pid = pg_backend_pid()'))->toBe('false');
                }
                DB::disconnect();
            }, ['DB_SSLMODE' => $sslmode] + ($throughProvider ? ['DB_HOST' => '127.0.0.1', 'DB_PORT' => trim($port)] : []));
        } finally {
            $proxy?->stop(0);
            (fn () => $this->refreshApplication())->call($test->target ?? $test);
        }
    })->with([
        'required, and the provider ends TLS in front of Postgres' => ['require', true, 'OK', 'encrypted'],
        'not required, and really unencrypted' => ['prefer', false, 'PROBLEM', 'not encrypted'],
        'switched off' => ['disable', false, 'PROBLEM', 'not encrypted'],
        // "require" cannot be a lie: without TLS there is no connection at all.
        'required, but the server has no TLS' => ['require', false, 'PROBLEM', 'cannot be reached'],
    ]);

    it('says STOP when one table is not separated by company', function (): void {
        // Inside a transaction that is rolled back; seen through the same connection.
        config(['database.default' => 'pgsql_migrator']);
        DB::connection('pgsql_migrator')->beginTransaction();
        try {
            DB::connection('pgsql_migrator')->statement('CREATE TABLE doctor_fixture (id uuid, tenant_id uuid)');
            [$status, $message] = diagnose(DatabaseChecks::class, 'company separation');
            expect($status)->toBe('PROBLEM')->and($message)->toContain('STOP')->toContain('doctor_fixture');
        } finally {
            DB::connection('pgsql_migrator')->rollBack();
        }
    });

    it('notices an update that has not run', function (): void {
        DB::connection('pgsql_migrator')->beginTransaction();
        try {
            DB::connection('pgsql_migrator')->table('migrations')->where('id', DB::connection('pgsql_migrator')->table('migrations')->max('id'))->delete();
            expect(diagnose(DatabaseChecks::class, 'database updates')[1])->toStartWith('1 update(s) have not run');
        } finally {
            DB::connection('pgsql_migrator')->rollBack();
        }
    });
});

describe('caches', function (): void {
    it('refuses one cache under two names', function (): void {
        expect(diagnose(ServiceChecks::class, 'two separate caches')[0])->toBe('OK');

        config(['database.redis.durable' => config('database.redis.volatile')]);
        Redis::clearResolvedInstance('redis');
        app()->forgetInstance('redis');
        expect(diagnose(ServiceChecks::class, 'two separate caches')[1])->toContain('same cache');
    });

    it('refuses a queue cache that may throw work away', function (): void {
        $before = Redis::connection('durable')->command('config', ['GET', 'maxmemory-policy'])['maxmemory-policy'];
        try {
            Redis::connection('durable')->command('config', ['SET', 'maxmemory-policy', 'allkeys-lru']);
            expect(diagnose(ServiceChecks::class, 'queue cache'))->toBe(['PROBLEM', 'When it is full it uses the rule "allkeys-lru". Change the rule to "noeviction". Otherwise work can be thrown away.']);
        } finally {
            Redis::connection('durable')->command('config', ['SET', 'maxmemory-policy', $before]);
        }
    });

    it('says which settings to check when a cache is away', function (): void {
        config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1]);
        Redis::clearResolvedInstance('redis');
        app()->forgetInstance('redis');
        expect(diagnose(ServiceChecks::class, 'queue cache'))->toBe(['PROBLEM', 'It cannot be reached, or it refused the password. Check the REDIS_DURABLE_ settings.']);
    });
});

describe('other services', function (): void {
    it('tells a wrong search key from a search service that is away', function (): void {
        expect(diagnose(ServiceChecks::class, 'search')[0])->toBe('OK');
        config(['services.meilisearch.key' => 'wrong']);
        expect(diagnose(ServiceChecks::class, 'search')[1])->toContain('refuses our key');
        config(['services.meilisearch.host' => 'http://127.0.0.1:1']);
        expect(diagnose(ServiceChecks::class, 'search'))->toBe(['PROBLEM', 'The search service cannot be reached. Check MEILISEARCH_HOST.']);
    });

    it('saves, reads and deletes a real file, and refuses the server\'s own disk', function (): void {
        // The stack's scheduler runs the same check every minute: look only at our own file.
        config(['filesystems.disks.media.root' => 'fixture-'.Str::random(12)]);
        Illuminate\Support\Facades\Storage::forgetDisk('media');
        expect(diagnose(ServiceChecks::class, 'file storage')[0])->toBe('OK')
            ->and(Illuminate\Support\Facades\Storage::disk('media')->allFiles('platform-doctor'))->toBe([]);
        config(['filesystems.disks.media.driver' => 'local']);
        expect(diagnose(ServiceChecks::class, 'file storage')[1])->toContain('lost at the next deploy');
    });

    it('trusts a scanner only when it passes a harmless file AND finds the test virus', function (): void {
        scannerThatSays(ScanVerdict::Clean, ScanVerdict::Infected);
        expect(diagnose(ServiceChecks::class, 'virus scanner')[0])->toBe('OK');
        scannerThatSays(ScanVerdict::Unavailable);
        expect(diagnose(ServiceChecks::class, 'virus scanner'))->toMatchArray([0 => 'PROBLEM'])
            ->and(diagnose(ServiceChecks::class, 'virus scanner')[1])->toContain('stay on hold');
        scannerThatSays(ScanVerdict::Clean, ScanVerdict::Clean);
        expect(diagnose(ServiceChecks::class, 'virus scanner')[1])->toContain('STOP');
    });

    it('finds the test virus with the real clamd', function (): void {
        expect(diagnose(ServiceChecks::class, 'virus scanner'))->toBe(['OK', 'passes a harmless file and finds the test virus']);
    })->group('clamav');

    it('names the missing scanner key', function (): void {
        config(['media.scanner' => 'hosted', 'media.hosted_scanner.key' => '']);
        expect(diagnose(ServiceChecks::class, 'virus scanner')[1])->toStartWith('MEDIA_SCANNER_KEY is empty');
    });

    it('logs in to the mail server without sending, and notices when mail goes nowhere', function (): void {
        config(['mail.default' => 'smtp']);
        expect(diagnose(ServiceChecks::class, 'email')[0])->toBe('OK');
        config(['mail.default' => 'log']);
        expect(diagnose(ServiceChecks::class, 'email')[1])->toContain('MAIL_MAILER is "log"');
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        app('mail.manager')->purge('smtp');
        expect(diagnose(ServiceChecks::class, 'email'))->toBe(['PROBLEM', 'The mail server refused the login or cannot be reached. Check the MAIL_ settings.']);
    });

    it('notices WebSockets that are away or not attached', function (): void {
        config(['broadcasting.default' => 'null']);
        expect(diagnose(ServiceChecks::class, 'live updates (WebSockets)')[1])->toContain('not switched on');
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.options.host' => '127.0.0.1', 'broadcasting.connections.reverb.options.port' => 1]);
        app(Illuminate\Broadcasting\BroadcastManager::class)->purge('reverb');
        expect(diagnose(ServiceChecks::class, 'live updates (WebSockets)')[1])->toContain('cannot be reached');
    });
});

describe('processes', function (): void {
    beforeEach(function (): void {
        Heartbeat::reset();
        Redis::connection('durable')->command('del', ['platform:heartbeat:message-lanes']);
    });

    it('tells a process that runs from one that stopped and one that never started', function (): void {
        expect(diagnose(ProcessChecks::class, 'message lanes')[1])->toContain('It is not running')->toContain('php artisan lanes:supervise');

        Heartbeat::beat(Heartbeat::LANES);
        expect(diagnose(ProcessChecks::class, 'message lanes')[0])->toBe('OK');

        Redis::connection('durable')->command('expire', ['platform:heartbeat:message-lanes', 3600 - 300]);
        expect(diagnose(ProcessChecks::class, 'message lanes')[1])->toStartWith('It stopped about 300 seconds ago');
    });

    it('never lets a sign of life stop the process that gives it', function (): void {
        config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1]);
        Redis::clearResolvedInstance('redis');
        app()->forgetInstance('redis');
        Heartbeat::beat(Heartbeat::LANES);
        expect(true)->toBeTrue();
    });

    it('is given by the scheduler every minute', function (): void {
        $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($event): bool => $event->description === 'platform:heartbeat');
        expect($event?->expression)->toBe('* * * * *');
    });

    it('notices events that are stuck', function (): void {
        $tenantId = (string) Str::uuid7();
        $tenant = ['id' => $tenantId, 'name' => 'Fixture', 'slug' => 'fixture-doctor-'.Str::lower(Str::random(6)), 'state' => 'provisioning', 'region' => 'fixture', 'default_language_code' => 'en', 'timezone_name' => 'UTC', 'currency_code' => 'ETB'];
        $row = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'event_id' => (string) Str::uuid7(), 'name' => 'fixture.doctor', 'schema_version' => 1, 'payload' => '{}', 'correlation_id' => (string) Str::uuid7(), 'occurred_at' => DB::raw("clock_timestamp() - interval '5 minutes'")];
        App\Support\Tenancy\PlatformConnection::run(App\Support\Tenancy\PlatformActor::PlatformConsole, 'fixture', function () use ($tenant, $row): void {
            DB::connection('pgsql_platform')->beginTransaction();
            try {
                DB::connection('pgsql_platform')->table('tenants')->insert($tenant);
                DB::connection('pgsql_platform')->table('outbox')->insert($row);
                [$status, $message] = diagnose(ProcessChecks::class, 'waiting events');
                expect($status)->toBe('PROBLEM')->and($message)->toContain('stuck');
            } finally {
                DB::connection('pgsql_platform')->rollBack();
            }
        });
    });
});

it('says nothing while a number moves around its limit', function (string $check, Closure $wait): void {
    QuietPlatform::start();
    PlatformScene::play(function (PlatformScene $scene) use ($check, $wait): void {
        foreach (['PROBLEM', 'UNCLEAR', 'fine'] as $place => $expected) {
            $wait($scene, $place);
            try {
                $probe = collect(app(ProcessChecks::class)->all())->first(static fn ($line): bool => $line->name === $check)->probe;
                $probe();
                $says = 'fine';
            } catch (Finding $finding) {
                $says = $finding->isProblem ? 'PROBLEM' : ($finding->isUnclear ? 'UNCLEAR' : 'fine');
            }
            expect($says)->toBe($expected);
        }
    });
})->with([
    'work in one line' => ['waiting jobs', function (PlatformScene $scene, int $place): void {
        Redis::connection('durable')->command('del', ['queues:default']);
        Redis::connection('durable')->command('rpush', ['queues:default', ...array_fill(0, [1000, 600, 400][$place], 'x')]);
    }],
    'events' => ['waiting events', function (PlatformScene $scene, int $place): void {
        PlatformScene::db()->table('outbox')->where('tenant_id', $scene->tenantId)->delete();
        PlatformScene::db()->table('outbox')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenantId, 'event_id' => (string) Str::uuid7(), 'name' => 'fixture.doctor', 'schema_version' => 1, 'payload' => '{}', 'correlation_id' => (string) Str::uuid7(), 'occurred_at' => DB::raw('clock_timestamp() - interval \''.[70, 45, 20][$place].' seconds\'')]);
    }],
]);

describe('safety', function (): void {
    it('lists every wrong main setting by name', function (): void {
        config(['app.env' => 'local', 'app.debug' => true, 'app.url' => 'http://x.example', 'queue.default' => 'cloud']);
        expect(diagnose(SafetyChecks::class, 'main settings')[1])->toContain('APP_ENV')->toContain('APP_DEBUG')->toContain('APP_URL')->toContain('QUEUE_CONNECTION must be "redis"');
    });

    it('notices a log without the cleaner', function (): void {
        config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['bare'], 'logging.channels.bare' => ['driver' => 'errorlog']]);
        expect(diagnose(SafetyChecks::class, 'log cleaner')[1])->toContain('"bare"');
    });

    it('warns when AI, SMS or website chat is not off', function (): void {
        config(['egress.mode' => 'app', 'egress.off' => ['ai', 'sms']]);
        expect(diagnose(SafetyChecks::class, 'pilot limits')[0])->toBeIn(['OK', 'WARNING']);
        config(['egress.off' => ['sms']]);
        expect(diagnose(SafetyChecks::class, 'pilot limits')[1])->toContain('AI may send data out');
    });

    it('is content on Laravel Cloud with the settings the guide gives', function (): void {
        $test = test();
        $settings = [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://support.fixture.example', 'SESSION_SECURE_COOKIE' => 'true',
            'CACHE_STORE' => 'redis', 'QUEUE_CONNECTION' => 'redis', 'SESSION_DRIVER' => 'tenant-redis', 'LOG_CHANNEL' => 'stack', 'LOG_STACK' => 'laravel-cloud-socket',
        ];
        ManagedHost::boot(function () use ($test): void {
            (fn () => $this->refreshApplication())->call($test->target ?? $test);
            foreach (['main settings', 'log cleaner', 'allowed addresses', 'visitor addresses'] as $name) {
                expect(diagnose(SafetyChecks::class, $name)[0])->toBe('OK', $name);
            }
            config(['logging.channels.stack.channels' => ['stderr']]);
            [$status, $message] = diagnose(SafetyChecks::class, 'log cleaner');
            expect($status)->toBe('WARNING')->and($message)->toContain('do not reach the Laravel Cloud log page');
            config(['egress.mode' => 'proxy']);
            expect(diagnose(SafetyChecks::class, 'allowed addresses')[1])->toContain('no proxy on Laravel Cloud');
        }, $settings);
    });
});

describe('Telegram', function (): void {
    it('needs the public address first', function (): void {
        config(['telegram.webhook_base' => null]);
        expect(diagnose(TelegramChecks::class, 'Telegram')[1])->toContain('TELEGRAM_WEBHOOK_BASE');
    });

    it('explains what Telegram says about a bot, and never prints its secret address', function (array|Throwable $answer, string $status, string $words): void {
        config(['telegram.webhook_base' => 'https://support.fixture.example']);
        $api = new class($answer) implements TelegramApi
        {
            /** @param array<string, mixed>|Throwable $answer */
            public function __construct(private readonly array|Throwable $answer) {}

            public function call(string $botToken, string $method, array $params = []): array
            {
                return $this->answer instanceof Throwable ? throw $this->answer : $this->answer;
            }

            public function fileUrl(string $botToken, string $filePath): string
            {
                return '';
            }
        };
        $probe = new ReflectionMethod(TelegramChecks::class, 'webhook');

        try {
            $result = ['OK', $probe->invoke(new TelegramChecks($api, app('encrypter')), encrypt('fixture-token', false))];
        } catch (Finding $finding) {
            $result = [$finding->isProblem ? 'PROBLEM' : ($finding->isUnclear ? 'UNCLEAR' : 'WARNING'), $finding->getMessage()];
        }

        expect($result[0])->toBe($status)->and($result[1])->toContain($words)->not->toContain('route-key')->not->toContain('fixture-token');
    })->with([
        'good' => [['url' => 'https://support.fixture.example/hooks/route-key', 'pending_update_count' => 0], 'OK', 'receives messages'],
        'no address' => [['url' => ''], 'PROBLEM', 'Connect the bot again'],
        'another platform' => [['url' => 'https://support.fixture.example.evil.example/route-key'], 'PROBLEM', 'different address'],
        'many messages, and it may be over soon' => [['url' => 'https://support.fixture.example/hooks/route-key', 'pending_update_count' => 60], 'UNCLEAR', '60 are waiting'],
        'cannot deliver' => [['url' => 'https://support.fixture.example/hooks/route-key', 'pending_update_count' => 500], 'PROBLEM', '500 messages'],
        'token refused' => [fn () => TelegramApiError::fromResponse('getWebhookInfo', 401, ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized']), 'PROBLEM', 'refuses the bot token'],
        'a token that Telegram never gave' => [fn () => TelegramApiError::fromResponse('getWebhookInfo', 404, ['ok' => false, 'error_code' => 404, 'description' => 'Not Found']), 'PROBLEM', 'refuses the bot token'],
        'too many questions' => [fn () => TelegramApiError::fromResponse('getWebhookInfo', 429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 5', 'parameters' => ['retry_after' => 5]]), 'PROBLEM', 'did not answer correctly'],
        'trouble at Telegram' => [fn () => TelegramApiError::fromResponse('getWebhookInfo', 502, ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']), 'PROBLEM', 'did not answer correctly'],
    ]);
});

it('prints one sentence per service, counts the problems, and never the message of an unforeseen error', function (): void {
    config(['database.redis.durable.host' => '127.0.0.1', 'database.redis.durable.port' => 1, 'database.redis.durable.password' => 'fixture-secret-password']);
    Redis::clearResolvedInstance('redis');
    app()->forgetInstance('redis');
    scannerThatSays(ScanVerdict::Clean, ScanVerdict::Infected);
    Http::preventStrayRequests();

    $exit = Artisan::call('ops:doctor');
    $output = Artisan::output();

    expect($exit)->toBe(1)
        ->and($output)->toContain('PROBLEM  queue cache: It cannot be reached')
        ->toContain('OK       fast cache:')
        ->toMatch('/Result: \d+ problem\(s\)/')
        ->not->toContain('127.0.0.1')
        ->not->toContain('fixture-secret-password');
    foreach (['database', 'search', 'file storage', 'virus scanner', 'email', 'workers (Horizon)', 'event relay', 'message lanes', 'scheduler', 'Telegram'] as $name) {
        expect($output)->toMatch('/^(OK|WARNING|PROBLEM) +'.preg_quote($name, '/').': /m');
    }
});

it('shows the owner only its own sentences, never a log line', function (): void {
    $doctor = new Process([PHP_BINARY, 'artisan', 'ops:doctor'], base_path(), [
        'LOG_CHANNEL' => 'stack', 'LOG_STACK' => 'stderr', 'LOG_LEVEL' => 'debug', 'LOG_STDERR_FORMATTER' => Monolog\Formatter\JsonFormatter::class,
        'MEDIA_SCANNER' => 'clamd', 'CLAMD_HOST' => '127.0.0.1', 'CLAMD_PORT' => '1', // away: the scanner client logs a warning
    ]);
    $log = storage_path('logs/laravel.log');
    $before = is_file($log) ? (int) filesize($log) : 0;
    $doctor->run();
    $screen = $doctor->getOutput().$doctor->getErrorOutput();

    expect($screen)->toMatch('/^PROBLEM +virus scanner: /m')->toContain('Result: ');
    foreach (array_filter(explode("\n", $screen)) as $line) {
        expect($line)->toMatch('/^(OK|WARNING|PROBLEM|Result:) /');
    }
    // Moved, not lost: each use of the platform_admin login still leaves its line (Doc 01 SEC-02).
    expect((string) file_get_contents($log, offset: $before))->toContain('platform_admin connection opened')->toContain('clamd unreachable');
});
