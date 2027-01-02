<?php

declare(strict_types=1);

use App\Support\Database\DatabaseAway;
use App\Support\Operations\Limits;
use App\Support\Rbac\CatalogBootCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\Database\WritesWhileTheLineDies;
use Tests\Support\Network\DeadLine;

/*
|--------------------------------------------------------------------------
| A time limit for the line to the database (ADR 0052, Doc 01 T-01, NFR-01)
|--------------------------------------------------------------------------
|
| The line here dies as a real one: every packet of the client is thrown away, so nothing is confirmed
| (docker/mocks/dead-line). The programs are processes of their own, with the application's own connection.
| Where the length of the wait is not the question, the limits are short (DeadLine::SHORT).
|
*/

beforeEach(fn () => DeadLine::say('clean'));
afterEach(fn () => DeadLine::say('clean'));

/** @param array<string, string> $env */
function lineScene(string $scene, string $given = '', array $env = DeadLine::SHORT, ?InputStream $input = null): Process
{
    $process = new Process([PHP_BINARY, 'tests/Support/Database/dead-line-scene.php', $scene, $given], base_path(), $env + [
        'APP_ENV' => 'testing', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'), 'LOG_CHANNEL' => 'null',
    ], $input, timeout: 90);
    $process->start();

    return $process;
}

/** Wait for a word of the program; the test ends red when it does not come. */
function saysWithin(Process $process, string $word, int $seconds = 20): void
{
    for ($until = hrtime(true) + $seconds * 1e9; ! str_contains($process->getOutput(), $word); usleep(20_000)) {
        if (hrtime(true) > $until || ! $process->isRunning()) {
            throw new RuntimeException("'{$word}' was not said in {$seconds} seconds: ".$process->getOutput().$process->getErrorOutput());
        }
    }
}

/** @return array<string, array{seconds: float, answer?: mixed, error?: string}> what each step gave */
function stepsOf(Process $process, int $within = 40): array
{
    for ($until = hrtime(true) + $within * 1e9; $process->isRunning() && hrtime(true) < $until; usleep(20_000));
    $ended = ! $process->isRunning();
    $process->stop(0);
    $steps = [];
    foreach (explode("\n", trim($process->getOutput())) as $line) {
        $step = json_decode($line, true);
        if (is_array($step)) {
            $steps[$step['step']] = $step;
        }
    }

    return $ended ? $steps : throw new RuntimeException("it still waits after {$within} seconds: ".$process->getOutput().$process->getErrorOutput());
}

it('notices a dead line after about 20 seconds, while it sends and while it waits; a slow answer of a minute on a living line is not cut', function (): void {
    DB::connection('pgsql')->rollBack(0); // the test's own transaction must not stay open for a minute
    $real = ['DB_HOST' => DeadLine::HOST]; // the application's own numbers
    $slow = lineScene('slow', '60', []);
    $waits = lineScene('slow', '300', $real);
    $sends = lineScene('send', '', $real, $told = new InputStream);
    saysWithin($slow, 'ready');
    saysWithin($waits, 'ready');
    saysWithin($sends, 'ready');
    sleep(2); // the question of `waits` is with the server

    DeadLine::say('die');
    $told->write("now\n");
    $told->close();

    [$send, $wait] = [stepsOf($sends)['send'], stepsOf($waits)['slow']];
    expect($send['error'] ?? null)->toContain('Connection timed out')
        ->and($send['seconds'])->toBeGreaterThan(19.0)->toBeLessThan(28.0)
        ->and($wait['error'] ?? null)->toContain('Connection timed out')
        ->and($wait['seconds'])->toBeGreaterThan(18.0)->toBeLessThan(28.0);

    $slow = stepsOf($slow, 75)['slow'];
    expect($slow['answer'] ?? $slow['error'])->toBe(1)->and($slow['seconds'])->toBeGreaterThan(59.0);
});

it('a line that is broken for some seconds does not cut a healthy query that waits longer than the limit', function (int $seconds): void {
    $slow = lineScene('slow', '27', ['DB_HOST' => DeadLine::HOST]); // the application's own numbers
    saysWithin($slow, 'ready');
    sleep(1);

    $lost = DeadLine::say('break:'.$seconds);
    $slow = stepsOf($slow)['slow'];

    expect($slow['answer'] ?? $slow['error'])->toBe(1, "the packets that were thrown away: {$lost}")
        ->and((int) substr($lost, 5))->toBeGreaterThanOrEqual(1);
    if ($seconds === 0) {
        expect($lost)->toBe('lost 1');
    }
})->with(['exactly one packet is lost' => 0, '2 seconds' => 2, '8 seconds' => 8]);

it('takes each number from the settings', function (array $numbers, float $from, float $to): void {
    $waits = lineScene('slow', '60', $numbers + ['DB_HOST' => DeadLine::HOST]);
    saysWithin($waits, 'ready');
    sleep(1);
    DeadLine::say('die');

    expect(stepsOf($waits)['slow']['seconds'])->toBeGreaterThan($from)->toBeLessThan($to);
})->with([
    'the silence before the first question, and the time between two' => [['DB_KEEPALIVES_IDLE' => '2', 'DB_KEEPALIVES_INTERVAL' => '1', 'DB_TCP_USER_TIMEOUT' => '2'], 2.0, 6.0],
    'what is not confirmed' => [['DB_KEEPALIVES_IDLE' => '2', 'DB_KEEPALIVES_INTERVAL' => '1', 'DB_TCP_USER_TIMEOUT' => '8'], 7.5, 12.0],
]);

it('takes no word, zero or empty value for "no limit"', function (string $written): void {
    $names = ['DB_CONNECT_TIMEOUT', 'DB_TCP_USER_TIMEOUT', 'DB_KEEPALIVES_IDLE', 'DB_KEEPALIVES_INTERVAL', 'DB_KEEPALIVES_COUNT'];
    $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute=echo json_encode(array_values(config("database.postgres_line")));'], base_path(), array_fill_keys($names, $written));

    expect($process->mustRun()->getOutput())->toContain('[5,20,5,5,3]');
})->with(['zero' => '0', 'empty' => '', 'a word' => 'never', 'below zero' => '-1', 'twenty digits' => '99999999999999999999', 'a switch' => 'true', 'a fraction' => '0.5']);

it('a number that the client library or Linux does not take is the default, and the log names the setting', function (string $setting, int $highest): void {
    $opens = static fn (int $number): Process => lineScene('connect', '', [$setting => (string) $number, 'LOG_CHANNEL' => 'stderr']);

    $ok = $opens($highest);
    $tooHigh = $opens($highest + 1);

    foreach ([$ok, $tooHigh] as $process) {
        $connect = stepsOf($process)['connect'];
        expect($connect['answer'] ?? $connect['error'])->toBeInt();
    }
    expect($tooHigh->getErrorOutput())->toContain($setting)
        ->and($ok->getErrorOutput())->not->toContain('DB_');
})->with([
    ['DB_CONNECT_TIMEOUT', 2147483], ['DB_TCP_USER_TIMEOUT', 2147483], ['DB_KEEPALIVES_IDLE', 32767], ['DB_KEEPALIVES_INTERVAL', 32767], ['DB_KEEPALIVES_COUNT', 127],
]);

it('opens a connection within 5 seconds or gives up; who set a limit of its own keeps it', function (): void {
    DeadLine::say('shut');
    $opens = lineScene('connect', '', ['DB_HOST' => DeadLine::HOST]);
    $connect = stepsOf($opens)['connect'];

    expect($connect['error'] ?? null)->toContain('timeout expired')
        ->and($connect['seconds'])->toBeGreaterThan(4.0)->toBeLessThan(8.0);

    // ops:doctor and the check at the start of every program say it themselves, and are shorter.
    config(['database.connections.pgsql_platform.host' => DeadLine::HOST, 'database.postgres_line.connect' => 9]);
    $began = hrtime(true);
    app(CatalogBootCheck::class)->run();
    expect((hrtime(true) - $began) / 1e9)->toBeLessThan(7.0);

    config(['database.postgres_line.connect' => 9]);
    app(Limits::class)->apply();
    $began = hrtime(true);
    expect(static fn () => DB::connection('pgsql_platform')->select('SELECT 1'))->toThrow(PDOException::class)
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(7.0);
});

it('gets a new connection by itself when the line died in a quiet time', function (): void {
    $steps = stepsOf(lineScene('quiet'));

    expect($steps['after']['answer'] ?? $steps['after']['error'])->toBeInt()->not->toBe($steps['ready']['answer'])
        ->and($steps['after']['seconds'])->toBeLessThan(1.0);
});

it('goes on with the next transaction, also a program that asks nothing outside one', function (): void {
    $steps = stepsOf(lineScene('transactions'));

    expect($steps['dies'])->toHaveKey('error')
        ->and($steps['next']['answer'] ?? $steps['next']['error'])->toBeInt()->not->toBe($steps['ready']['answer'])
        ->and($steps['and next']['answer'] ?? $steps['and next']['error'])->toBe($steps['next']['answer']);
});

it('goes on, with its company, when the ROLLBACK is the first to meet the dead line', function (): void {
    $a = createTenant()->identifier();
    commitFixtures();

    try {
        $steps = stepsOf(lineScene('rollback', $a));

        expect($steps['dies']['error'] ?? null)->toContain('Connection timed out')
            ->and($steps['level']['answer'])->toBe(0)
            ->and($steps['after']['answer'] ?? $steps['after']['error'])->toBe([$a])
            ->and($steps['in a transaction']['answer'] ?? $steps['in a transaction']['error'])->toBe([$a])
            ->and($steps['late']['answer'])->toBe(0);
    } finally {
        cleanupTenants([$a]);
    }
});

it('never tells an outer transaction as done when the line died in the one inside it', function (string $how): void {
    $steps = stepsOf(lineScene('savepoint', $how));

    expect($steps['outer'])->toHaveKey('error')
        ->and($steps['level']['answer'])->toBe(0)
        ->and($steps['after']['answer'] ?? $steps['after']['error'])->toBeInt()->not->toBe($steps['ready']['answer']);
})->with(['its ROLLBACK meets it', 'its own question meets it']);

it('never asks a second time what the server may have carried out', function (): void {
    $owner = DB::connection('pgsql_migrator');
    $owner->statement('CREATE SEQUENCE fixture_line_counts');
    $owner->statement('GRANT USAGE, SELECT ON SEQUENCE fixture_line_counts TO app');

    try {
        $counts = lineScene('counts', 'fixture_line_counts');
        saysWithin($counts, 'ready');
        usleep(700_000); // the question is with the server, which waits 2 seconds before it counts
        DeadLine::say('die');
        $steps = stepsOf($counts);
        sleep(3); // a second one would have counted by now

        expect($steps['counts']['error'] ?? null)->toContain('Connection timed out')
            ->and($steps['after']['answer'] ?? $steps['after']['error'])->toBeInt()->not->toBe($steps['ready']['answer'])
            ->and((array) $owner->selectOne('SELECT last_value, is_called FROM fixture_line_counts'))->toBe(['last_value' => 1, 'is_called' => true]);
    } finally {
        $owner->statement('DROP SEQUENCE fixture_line_counts');
    }
});

it('N-01: puts the company back on the new connection, and leaves none behind', function (): void {
    [$a, $b] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();

    try {
        $steps = stepsOf(lineScene('company', $a));

        expect($steps['ready']['answer'])->toBe([$a])
            ->and($steps['dies'])->toHaveKey('error')
            ->and($steps['after']['answer'] ?? $steps['after']['error'])->toBe([$a])
            ->and($steps['in a transaction']['answer'] ?? $steps['in a transaction']['error'])->toBe([$a])
            ->and($steps['nobody bound'])->toHaveKey('error');
    } finally {
        cleanupTenants([$a, $b]);
    }
});

it('the programs that run on and on wait for the database and go on', function (string $command, string $table): void {
    $tenant = activateTenant(createTenant())->identifier();
    commitFixtures();
    $program = new Process([PHP_BINARY, 'artisan', ...explode(' ', $command)], base_path(), ['APP_ENV' => 'local', 'DB_DATABASE' => (string) config('database.connections.pgsql.database')] + DeadLine::SHORT, timeout: 90);
    $owner = DB::connection('pgsql_migrator');
    $waiting = static fn (): bool => DB::connection('pgsql_platform')->selectOne(
        'SELECT 1 FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid JOIN pg_stat_activity me ON me.pid = pg_backend_pid()
         WHERE NOT l.granted AND l.relation = to_regclass(?) AND a.client_addr <> me.client_addr AND a.datname = current_database()', [$table]) !== null;

    try {
        $owner->beginTransaction();
        $owner->statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        $program->start();
        for ($until = hrtime(true) + 30e9; ! $waiting() && hrtime(true) < $until; usleep(50_000));
        expect($waiting())->toBeTrue('it never asked: '.$program->getOutput().$program->getErrorOutput());

        DeadLine::say('die'); // it waits for the table, and will never hear the answer
        saysWithin($program, ' yet', 15);
        $owner->rollBack();
        DeadLine::say('clean'); // the server lets go of the dead session

        // The same process does its work again.
        if ($table === 'tenants') {
            saysWithin($program, 'worker started for tenant '.$tenant, 15);
        } else {
            $row = (string) Str::uuid7();
            $platform = DB::connection('pgsql_platform');
            $platform->table('outbox')->insert(['id' => $row, 'tenant_id' => $tenant, 'event_id' => $row, 'name' => 'fixture.line', 'schema_version' => 1, 'payload' => '{}']);
            for ($i = 0; $i < 150 && $platform->table('outbox')->where('id', $row)->value('relayed_at') === null; $i++) {
                usleep(100_000);
            }
            expect($platform->table('outbox')->where('id', $row)->value('relayed_at'))->not->toBeNull('it relays nothing: '.$program->getOutput().$program->getErrorOutput());
        }
        expect($program->isRunning())->toBeTrue('it ended: '.$program->getOutput().$program->getErrorOutput());
    } finally {
        $owner->rollBack(0);
        $program->stop(5);
        DeadLine::say('clean');
        cleanupTenants([$tenant]);
    }
})->with([
    'the lanes' => ['lanes:supervise --interval=1', 'tenants'],
    'the relay' => ['outbox:relay', 'outbox'],
]);

it('the server lets go of a lock with short keep-alives after about 25 seconds, also when its answer is on the way', function (string $answersAfter): void {
    $db = DB::connection('pgsql_platform');
    $held = static fn (): bool => $db->selectOne("SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND classid = ? AND granted", [0x6C696E65]) !== null;
    $holds = lineScene('lock', $answersAfter);
    try {
        saysWithin($holds, 'ready');
        expect($held())->toBeTrue();
        sleep(1);
        DeadLine::say('die');
        $began = hrtime(true);
        while ($held() && hrtime(true) - $began < 45e9) {
            usleep(200_000);
        }

        expect((hrtime(true) - $began) / 1e9)->toBeGreaterThan(15.0)->toBeLessThan(40.0);
    } finally {
        $holds->stop(0);
    }
})->with(['nothing on the way' => '0', 'an answer on the way' => '3']);

it('a queue worker fails the job whose line died, once, and does the next one', function (): void {
    $tenant = createTenant();
    $before = (string) $tenant->getAttribute('name');
    commitFixtures();
    $queue = 'line-dies-'.bin2hex(random_bytes(4));

    try {
        foreach (['first' => true, 'second' => false] as $name => $dies) {
            Queue::connection('redis')->pushOn($queue, new WritesWhileTheLineDies($name, $dies));
        }
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.$queue, '--max-jobs=2', '--stop-when-empty', '--sleep=0', '--tries=1'], base_path(), [
            'APP_ENV' => 'testing', 'QUEUE_CONNECTION' => 'redis', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
        ] + DeadLine::SHORT, timeout: 60);
        for ($i = 0; $i < 2; $i++) { // a worker that lost its connection may end; its supervisor starts the next one
            $worker->run();
            DeadLine::say('clean'); // the server takes back what was open
        }

        expect(DB::connection('pgsql_platform')->table('tenants')->where('id', $tenant->identifier())->value('name'))->toBe($before.' second', $worker->getOutput().$worker->getErrorOutput());
    } finally {
        DeadLine::say('clean'); // before the clean-up: an open transaction would hold the company's row
        Redis::connection('durable')->del('queues:'.$queue, 'queues:'.$queue.':reserved', 'queues:'.$queue.':delayed', 'queues:'.$queue.':notify');
        cleanupTenants([$tenant->identifier()]);
    }
});

it('knows the sentences of a dead line as "the database is away"', function (string $says): void {
    $error = new PDOException('SQLSTATE[HY000]: General error: 7 '.$says);
    $error->errorInfo = ['HY000', 7, $says];

    expect(DatabaseAway::isCauseOf($error))->toBeTrue();
})->with([
    'while it waits' => 'could not receive data from server: Connection timed out',
    'the same with TLS' => "could not receive data from server: Connection timed out\nSSL SYSCALL error: Connection timed out",
    'no way there' => 'could not receive data from server: No route to host',
    'while it sends' => 'could not send data to server: Connection timed out',
]);
