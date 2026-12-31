<?php

declare(strict_types=1);

use App\Jobs\Middleware\BindTenantContextToJob;
use App\Jobs\Middleware\WaitsForDatabase;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Jobs\Sms\Consumers\SuppressionSetSms;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Support\Database\DatabaseAway;
use App\Support\Events\ConsumerRegistry;
use App\Support\Queue\DatabaseGate;
use App\Support\Queue\PatientRedisQueue;
use App\Support\Queue\ReturnableJob;
use App\Support\Queue\SafeToRunAgain;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Events\JobReleased;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;
use Tests\Support\Database\LosesTheDatabase;
use Tests\Support\Database\SaysItsName;
use Tests\Support\Database\TellsItsCompany;
use Tests\Support\Network\DeadLine;

/*
|--------------------------------------------------------------------------
| A database that is away costs no queue job a try, and no job its place (ADR 0054; Doc 04 FR-07, FS-05, SS-01, C-09)
|--------------------------------------------------------------------------
|
| The queue here is the real one (Redis), the workers are processes of their own, and the line to the database is
| docker/mocks/dead-line. The runs with the whole stack stand in docs/evidence/jobs-wait-for-database.
|
*/

beforeEach(function (): void {
    $this->queue = 'waits-'.bin2hex(random_bytes(4));
    // The same queue for a worker that waits one second only for a dead one.
    config(['queue.connections.short' => ['retry_after' => 1] + config('queue.connections.redis')]);
});

afterEach(function (): void {
    Redis::connection('durable')->del(...array_map(fn (string $part): string => 'queues:'.$this->queue.$part, ['', ':reserved', ':delayed', ':notify', ':line']));
});

/** @return list<string> the names of the jobs that wait, in their order */
function waiting(string $queue): array
{
    /** @var list<string> $raw */
    $raw = Redis::connection('durable')->lrange('queues:'.$queue, 0, -1);

    return array_map(static fn (string $text): string => (string) (json_decode($text, true)['data']['name'] ?? '?'), $raw);
}

/** @param list<string> $names */
function putInLine(string $queue, array $names): void
{
    foreach ($names as $name) {
        // As it stands in Redis; push() would wait for the end of the test's transaction (C-06).
        Queue::connection('redis')->pushRaw(json_encode(['uuid' => (string) Str::uuid7(), 'id' => Str::random(32), 'displayName' => 'fixture', 'job' => 'fixture', 'data' => ['name' => $name], 'attempts' => 0], JSON_THROW_ON_ERROR), $queue);
    }
}

function takeOne(string $queue, string $connection = 'redis'): ReturnableJob
{
    $job = Queue::connection($connection)->pop($queue);

    return $job instanceof ReturnableJob ? $job : throw new RuntimeException('no job came');
}

function databaseIsGone(string $says = 'Connection refused'): QueryException
{
    $driver = new PDOException('SQLSTATE[08006] [7] connection to server at "postgres" failed: '.$says, 7);
    $driver->errorInfo = ['08006', 7, $says];

    return new QueryException('pgsql', 'select 1', [], $driver);
}

// ── the place in the line ───────────────────────────────────────────────────

it('gives jobs back to their place and with their old number of tries, whoever comes first', function (array $order): void {
    putInLine($this->queue, ['a', 'b', 'c', 'd', 'e']);
    $held = [takeOne($this->queue), takeOne($this->queue), takeOne($this->queue)];
    expect(waiting($this->queue))->toBe(['d', 'e']);

    foreach ($order as $which) {
        expect($held[$which]->giveBack(cut: false))->toBeTrue()
            ->and($held[$which]->isReleased())->toBeTrue();
    }

    expect(waiting($this->queue))->toBe(['a', 'b', 'c', 'd', 'e'])
        ->and(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(0);
    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        $job = takeOne($this->queue);
        expect($job->payload()['data']['name'])->toBe($name)->and($job->attempts())->toBe(1);
        $job->delete();
    }
})->with([[[0, 1, 2]], [[2, 1, 0]], [[1, 2, 0]], [[1, 0, 2]], [[2, 0, 1]], [[0, 2, 1]]]);

it('keeps the place also when a job goes back a second time, and when others were taken meanwhile', function (): void {
    putInLine($this->queue, ['a', 'b', 'c']);
    [$a, $b, $c] = [takeOne($this->queue), takeOne($this->queue), takeOne($this->queue)];
    $b->giveBack(cut: false);
    $b = takeOne($this->queue); // b again, while a and c are still in other hands
    $c->giveBack(cut: false);
    $a->giveBack(cut: false);
    $b->giveBack(cut: false);

    expect(waiting($this->queue))->toBe(['a', 'b', 'c']);
});

it('leaves a job that was not given back reserved: it comes back as after every worker that dies', function (): void {
    putInLine($this->queue, ['a']);
    takeOne($this->queue, 'short'); // and the worker dies

    expect(waiting($this->queue))->toBe([])->and(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(1);
    sleep(2);
    $again = takeOne($this->queue, 'short');

    expect($again->payload()['data']['name'])->toBe('a')->and($again->attempts())->toBe(2);
});

it('gives nothing back that somebody else has already: never twice', function (): void {
    putInLine($this->queue, ['a']);
    $late = takeOne($this->queue, 'short');
    sleep(2);
    $other = takeOne($this->queue, 'short');

    expect($late->giveBack(cut: false))->toBeFalse()
        ->and($late->isReleased())->toBeTrue()
        ->and(waiting($this->queue))->toBe([]);
    $other->delete();
    expect(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(0);
});

it('is another entry each time it is taken: a worker that is late cannot end the work of the next one', function (): void {
    putInLine($this->queue, ['a']);
    $first = takeOne($this->queue);
    $first->giveBack(cut: false);
    $second = takeOne($this->queue);

    expect($second->attempts())->toBe($first->attempts())->and($second->getReservedJob())->not->toBe($first->getReservedJob());
    Queue::connection('redis')->deleteReserved($this->queue, $first);
    expect(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(1);
});

/** The queue, over a Redis whose first $silent answers are lost: it does what it is asked, and nobody hears of it. */
function queueWithLostAnswers(int $silent): PatientRedisQueue
{
    $line = new class(Redis::connection('durable'), $silent)
    {
        public function __construct(private readonly object $real, private int $silent) {}

        public function isCluster(): bool
        {
            return false;
        }

        /** @param array<int, mixed> $parameters */
        public function command(string $method, array $parameters): mixed
        {
            $answer = $this->real->command($method, $parameters);

            return $this->silent-- > 0 ? throw new RedisException('read error on connection') : $answer;
        }
    };
    $factory = new class($line) implements Factory
    {
        public function __construct(private readonly object $line) {}

        public function connection($name = null): object
        {
            return $this->line;
        }
    };
    $queue = new PatientRedisQueue($factory, 'default', 'durable', 90);
    $queue->setContainer(app());
    $queue->setConnectionName('redis');

    return $queue;
}

it('puts one job back, never two, also when Redis does not answer or the page of Horizon cannot be told', function (int $lost, bool $page): void {
    putInLine($this->queue, ['a', 'b']);
    $taken = takeOne($this->queue);
    $job = new ReturnableJob(app(), queueWithLostAnswers($lost), $taken->getRawBody(), $taken->getReservedJob(), 'redis', $this->queue);
    if ($page) {
        Event::listen(JobReleased::class, static fn (): never => throw new RedisException('horizon is away'));
    }

    try {
        $job->giveBack(cut: false);
    } catch (RedisException $e) {
        expect($lost)->toBe(2, $e->getMessage());
    }

    expect($job->isReleased())->toBeTrue() // so the worker does not put a second one beside it
        ->and(waiting($this->queue))->toBe(['a', 'b'])
        ->and(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(0);
})->with(['one answer is lost' => [1, false], 'two answers are lost' => [2, false], 'the page' => [0, true]]);

it('counts only the returns that cut the work of the job, and an ordinary try is counted as before', function (): void {
    putInLine($this->queue, ['a']);
    takeOne($this->queue)->giveBack(cut: false);
    takeOne($this->queue)->giveBack(cut: true);
    $job = takeOne($this->queue);
    expect($job->cuts())->toBe(1)->and($job->attempts())->toBe(1);

    $job->release();
    $job = takeOne($this->queue);
    expect($job->cuts())->toBe(1)->and($job->attempts())->toBe(2);
});

// ── the job in hand ─────────────────────────────────────────────────────────

/** Runs one job of this class whose own work, or the way to it, meets $error. */
function metBy(string $class, Throwable $error, string $queue, bool $begun): ReturnableJob
{
    $job = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $job->job = takeOne($queue);
    $waits = new WaitsForDatabase;
    $fails = static fn (): never => throw $error;
    $waits->handle($job, $begun ? static fn (object $j): mixed => $waits->begins()($j, $fails) : $fails);

    return $job->job;
}

it('gives a job back whose work had not begun, whatever its class and however often', function (): void {
    putInLine($this->queue, ['a', 'b']);
    $gate = app(DatabaseGate::class);
    for ($i = 0; $i < 12; $i++) {
        expect($gate->open())->toBeTrue();
        metBy(SlaLifecycleConsumer::class, databaseIsGone(), $this->queue, begun: false);
        expect(waiting($this->queue))->toBe(['a', 'b'])
            ->and((new ReflectionProperty($gate, 'goodAt'))->getValue($gate))->toBeNull(); // it asks before the next job
    }
    expect(takeOne($this->queue)->attempts())->toBe(1);
});

it('gives a job back whose work was cut, when a second run is safe; five times, then it uses its tries', function (): void {
    putInLine($this->queue, ['a', 'b']);
    for ($i = 0; $i < WaitsForDatabase::MOST_CUTS; $i++) {
        metBy(SuppressionSetSms::class, databaseIsGone(), $this->queue, begun: true);
        expect(waiting($this->queue))->toBe(['a', 'b']);
    }

    expect(fn () => metBy(SuppressionSetSms::class, databaseIsGone(), $this->queue, begun: true))->toThrow(QueryException::class)
        ->and(waiting($this->queue))->toBe(['b']);
});

it('does not run a job again whose work was finished when the database went, whatever its class', function (string $class): void {
    putInLine($this->queue, ['a']);
    $job = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $job->job = takeOne($this->queue);
    $waits = new WaitsForDatabase;
    expect(app(DatabaseGate::class)->open())->toBeTrue();

    $waits->handle($job, function (object $j) use ($waits): never {
        $waits->begins()($j, static fn (): string => 'done');
        throw databaseIsGone(); // the company of the session cannot be cleared
    });

    // Neither back nor failed: the worker takes it off the list as after every job that is done.
    expect($job->job->isReleased())->toBeFalse()->and($job->job->hasFailed())->toBeFalse()->and(waiting($this->queue))->toBe([])
        ->and((new ReflectionProperty(DatabaseGate::class, 'goodAt'))->getValue(app(DatabaseGate::class)))->toBeNull();
})->with([SlaLifecycleConsumer::class, SuppressionSetSms::class]);

it('starts the whole job again, never goes on inside it, when the session ends in the middle of a transaction', function (bool $atTheCommit): void {
    config(['database.connections.cut' => config('database.connections.pgsql')]);
    $line = DB::connection('cut');
    $key = $this->queue.'-cut';
    putInLine($this->queue, ['a']);
    $job = (new ReflectionClass(SuppressionSetSms::class))->newInstanceWithoutConstructor();
    $job->job = takeOne($this->queue);
    $waits = new WaitsForDatabase;
    $did = new ArrayObject;

    $waits->handle($job, fn (object $j) => $waits->begins()($j, function () use ($line, $key, $atTheCommit, $did): void {
        $line->transaction(function () use ($line, $key, $atTheCommit, $did): void {
            $line->table('cache')->insert(['key' => $key, 'value' => 'x', 'expiration' => 0]);
            $did[] = 'written';
            DB::connection('pgsql')->select('SELECT pg_terminate_backend(?, 5000)', [$line->scalar('SELECT pg_backend_pid()')]);
            if (! $atTheCommit) {
                $line->select('SELECT 1');
                $did[] = 'went on';
            }
        }, attempts: 3);
        $did[] = 'done';
    }));

    expect($did->getArrayCopy())->toBe(['written'])
        ->and($job->job->isReleased())->toBeTrue()
        ->and(waiting($this->queue))->toBe(['a'])
        ->and(DB::table('cache')->where('key', $key)->exists())->toBeFalse();
    DB::purge('cut');
})->with(['before the next question' => false, 'before the COMMIT' => true]);

it('does not take a transaction that an error has ended (25P02) for a database that is away', function (): void {
    putInLine($this->queue, ['a']);
    config(['database.connections.cut' => config('database.connections.pgsql')]);
    $line = DB::connection('cut');
    $aborted = null;
    $line->beginTransaction();
    try {
        $line->select('SELECT 1 / 0');
    } catch (QueryException) {
        try {
            $line->select('SELECT 1');
        } catch (QueryException $e) {
            $aborted = $e;
        }
    }
    DB::purge('cut');
    $gate = app(DatabaseGate::class);
    expect($aborted?->getCode())->toBe('25P02')->and($gate->open())->toBeTrue();

    expect(fn () => metBy(SuppressionSetSms::class, $aborted, $this->queue, true))->toThrow(QueryException::class);
    event(new JobAttempted('redis', takeOne(tap($this->queue, static fn (string $queue) => putInLine($queue, ['b']))), $aborted));

    expect(waiting($this->queue))->toBe([])
        ->and((new ReflectionProperty($gate, 'goodAt'))->getValue($gate))->not->toBeNull();
});

it('leaves a job to its ordinary tries when its cut work is not safe to run again, or the fault is its own', function (string $class, string $fault, bool $begun): void {
    putInLine($this->queue, ['a']);
    $missing = new PDOException('SQLSTATE[42P01]: Undefined table');
    $missing->errorInfo = ['42P01', 7, 'undefined table'];
    $error = match ($fault) {
        'away' => databaseIsGone(),
        'own' => new RuntimeException('broken'),
        'missing' => new QueryException('pgsql', 'select 1', [], $missing),
    };

    expect(fn () => metBy($class, $error, $this->queue, $begun))->toThrow($error::class)
        ->and(waiting($this->queue))->toBe([]);
})->with([
    'a class that is not on the list' => [SlaLifecycleConsumer::class, 'away', true],
    'an error of the job itself' => [SuppressionSetSms::class, 'own', true],
    'an error of the job itself, before its work' => [SuppressionSetSms::class, 'own', false],
    'a table that is not there' => [SuppressionSetSms::class, 'missing', true],
]);

it('knows a database that is not ready, whatever the reason, also behind another error', function (string $says): void {
    expect(DatabaseAway::isBehind(new RuntimeException('wrapped', 0, databaseIsGone($says))))->toBeTrue();
})->with(['Connection refused', 'timeout expired', 'FATAL:  the database system is starting up', 'FATAL:  the database system is shutting down', 'FATAL:  sorry, too many clients already', 'FATAL:  remaining connection slots are reserved for roles with the SUPERUSER attribute']);

// ── the question before a job is taken ──────────────────────────────────────

it('asks the database once in five seconds and opens no connection for it', function (): void {
    $gate = new DatabaseGate;
    $asked = 0;
    DB::listen(function ($query) use (&$asked): void {
        $asked += $query->sql === 'SELECT 1' ? 1 : 0;
    });
    $session = DB::scalar('SELECT pg_backend_pid()');

    for ($i = 0; $i < 200; $i++) {
        expect($gate->looping(new Looping('redis', 'x')))->toBeNull();
    }

    expect($asked)->toBe(1)->and(DB::scalar('SELECT pg_backend_pid()'))->toBe($session);
});

it('asks again when the last good answer is old, also in a process that has no session', function (): void {
    config(['database.connections.gate' => config('database.connections.pgsql'), 'database.default' => 'gate']);
    $gate = new DatabaseGate;
    expect($gate->open())->toBeTrue();
    config(['database.connections.gate.port' => 1]);
    DB::purge('gate');
    expect($gate->looping(new Looping('redis', 'x')))->toBeNull(); // younger than five seconds

    (new ReflectionProperty($gate, 'goodAt'))->setValue($gate, hrtime(true) / 1e9 - DatabaseGate::ASK_AGAIN_SECONDS);
    expect($gate->looping(new Looping('redis', 'x')))->toBeFalse();
});

it('asks again at once after a job that met a database that is away, and not after another error', function (): void {
    putInLine($this->queue, ['a']);
    $job = takeOne($this->queue);
    config(['database.connections.gate' => config('database.connections.pgsql'), 'database.default' => 'gate']);
    $gate = new DatabaseGate;
    expect($gate->open())->toBeTrue();
    DB::connection('gate')->select('SELECT 1'); // the process has a session now
    config(['database.connections.gate.port' => 1]);
    DB::connection('gate')->disconnect();
    DB::purge('gate');

    $gate->jobAttempted(new JobAttempted('redis', $job, new RuntimeException('its own')));
    expect($gate->looping(new Looping('redis', 'x')))->toBeNull();
    $gate->jobAttempted(new JobAttempted('redis', $job, databaseIsGone()));
    expect($gate->looping(new Looping('redis', 'x')))->toBeFalse();
});

// ── the real worker ─────────────────────────────────────────────────────────

it('hears of every job that met a database that is away, also when its failure cannot be written down', function (): void {
    putInLine($this->queue, ['a']);
    $gate = app(DatabaseGate::class);
    expect($gate->open())->toBeTrue();

    // The worker sends this one in every case; the event of an ordinary failure is left out when the record cannot be saved.
    event(new JobAttempted('redis', takeOne($this->queue), databaseIsGone()));

    expect((new ReflectionProperty($gate, 'goodAt'))->getValue($gate))->toBeNull();
});

it('a real worker takes nothing while the database is away, lives on, and then works in the order of the line', function (string $driver): void {
    $tenant = createTenant();
    $before = (string) $tenant->getAttribute('name');
    commitFixtures();
    $worker = null;

    try {
        foreach (['one', 'two', 'three'] as $name) {
            Queue::connection('redis')->pushOn($this->queue, new SaysItsName($name));
        }
        DeadLine::say('shut'); // no connection can be opened
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.$this->queue, '--max-jobs=3', '--sleep=0', '--tries=1'], base_path(), [
            // Not 'testing': the framework tells nobody there that a command starts.
            'APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'redis', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'APP_MAINTENANCE_DRIVER' => $driver, 'APP_MAINTENANCE_STORE' => 'database',
        ] + DeadLine::SHORT, timeout: 90);
        $worker->start();
        sleep(12);

        expect($worker->isRunning())->toBeTrue($worker->getOutput().$worker->getErrorOutput())
            ->and(Redis::connection('durable')->llen('queues:'.$this->queue))->toBe(3)
            ->and(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(0);

        DeadLine::say('clean');
        $worker->wait();

        expect(DB::connection('pgsql_platform')->table('tenants')->where('id', $tenant->identifier())->value('name'))
            ->toBe($before.' one:1 two:1 three:1', $worker->getOutput().$worker->getErrorOutput());
    } finally {
        DeadLine::say('clean');
        $worker?->stop(0);
        cleanupTenants([$tenant->identifier()]);
    }
})->with(['the maintenance mark in a file' => 'file', 'the maintenance mark in the database' => 'cache']);

it('a job that fails for good while the database goes away takes no other with it, and leaves no company behind', function (): void {
    $tenant = createTenant();
    commitFixtures();
    $worker = null;
    $told = $this->queue.'-told';

    try {
        Queue::connection('redis')->pushOn($this->queue, new LosesTheDatabase);
        Queue::connection('redis')->pushOn($this->queue, new TellsItsCompany($told)); // one try, and nothing gives it back
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'redis', '--queue='.$this->queue, '--max-jobs=2', '--sleep=0', '--tries=1'], base_path(), [
            'APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'redis', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
        ] + DeadLine::SHORT, timeout: 90);
        $worker->start();
        for ($until = hrtime(true) + 25e9; hrtime(true) < $until && Redis::connection('durable')->llen('queues:'.$this->queue) > 1; usleep(50_000));
        sleep(15); // the first job has failed long ago, and that could not be written down

        expect($worker->isRunning())->toBeTrue($worker->getOutput().$worker->getErrorOutput())
            ->and(Redis::connection('durable')->zcard('queues:'.$this->queue.':reserved'))->toBe(0)
            ->and(Redis::connection('durable')->llen('queues:'.$this->queue))->toBe(1);

        DeadLine::say('clean');
        $worker->wait();

        expect(json_decode((string) Redis::connection('durable')->get($told), true))->toBe(['bound' => null, 'session' => null], $worker->getOutput().$worker->getErrorOutput());
    } finally {
        DeadLine::say('clean');
        $worker?->stop(0);
        Redis::connection('durable')->del($told);
        cleanupTenants([$tenant->identifier()]);
    }
});

// ── the lists ───────────────────────────────────────────────────────────────

it('says for every consumer of the registry whether a second run is safe, and why', function (): void {
    $map = (new ReflectionClassConstant(ConsumerRegistry::class, 'MAP'))->getValue();
    $consumers = array_values(array_unique(array_merge(...array_values($map))));
    $named = [...array_keys(SafeToRunAgain::WHY), ...SafeToRunAgain::ORDINARY_TRIES];

    expect(array_diff($consumers, $named))->toBe([])
        ->and(array_intersect(array_keys(SafeToRunAgain::WHY), SafeToRunAgain::ORDINARY_TRIES))->toBe([])
        ->and(array_values(array_diff($named, $consumers)))->toBe([RouteTelegramUpdate::class, App\Jobs\Conversations\NormalizeInbound::class]);
    foreach (SafeToRunAgain::WHY as $class => $why) {
        expect(strlen($why))->toBeGreaterThan(40, $class);
    }
});

it('puts the waiting around every tenant job', function (): void {
    $without = [];
    $seen = 0;
    foreach (Finder::create()->files()->name('*.php')->in(app_path('Jobs')) as $file) {
        $class = 'App\\Jobs\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (! class_exists($class) || ! in_array(TenantAware::class, class_uses_recursive($class), true) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        $seen++;
        $kinds = array_map(static fn (object $m): string => $m::class, (new ReflectionClass($class))->newInstanceWithoutConstructor()->middleware());
        if (($kinds[0] ?? null) !== WaitsForDatabase::class || ($kinds[1] ?? null) !== BindTenantContextToJob::class || ($kinds[2] ?? null) !== Closure::class) {
            $without[] = $class;
        }
    }

    expect($seen)->toBeGreaterThan(50)->and($without)->toBe([App\Jobs\Foundation\ProvisionTenant::class]); // it makes the company, so it has none yet
});
