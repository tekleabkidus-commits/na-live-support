<?php

declare(strict_types=1);

use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventPublisher;
use App\Support\Events\OutboxRelay;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Symfony\Component\Process\Process;
use Tests\Support\Network\DeadLine;

/*
|--------------------------------------------------------------------------
| ADR 0037 — a row is marked relayed only after the queue took its consumers
|--------------------------------------------------------------------------
|
| Doc 01 T-03: "reads batches, pushes to the event queues, marks relayed" — and
| "none is lost after commit". The fault these tests were written against: the relay
| marked the row FIRST, then queued the consumers, and a queue that refused was only
| logged. The row stayed "relayed", nothing ever queued the consumer again, and no
| replay command existed. A customer message could so lose its ticket for ever.
|
| The queue here is the fake one with one addition: it can REFUSE (throw), which is
| what a queue cache that is away does. The relay itself is the real one, on the
| platform connection, against committed fixtures (the OutboxChaosTest pattern).
|
*/

/** A queue that records like Queue::fake() and throws for the jobs the closure names. */
function refusingQueue(Closure $refuses): QueueFake
{
    $fake = new class(app()) extends QueueFake
    {
        public ?Closure $refuses = null;

        public function push($job, $data = '', $queue = null)
        {
            if ($this->refuses !== null && ($this->refuses)($job)) {
                throw new RuntimeException('fixture: the queue cache is away');
            }

            return parent::push($job, $data, $queue);
        }
    };
    $fake->refuses = $refuses;
    Queue::swap($fake);

    return $fake;
}

/** A customer message and its `message.received` event, through the real outbox. */
function publishedCustomerMessage(string $tenantId, App\Models\Conversation $conversation): string
{
    $messageId = reopenCustomerMessage($tenantId, $conversation->identifier());

    return DB::transaction(fn (): string => app(EventPublisher::class)->publish('message.received', [
        'tenant_id' => $tenantId,
        'message_id' => $messageId,
        'conversation_id' => $conversation->identifier(),
        'customer_id' => $conversation->customer_id,
        'kind' => 'text',
    ]));
}

/** @return object{relayed_at: ?string, relay_attempts: int} */
function outboxRowOf(string $eventId): object
{
    /** @var object{relayed_at: ?string, relay_attempts: int} $row */
    $row = DB::connection('pgsql_platform')->table('outbox')->where('event_id', $eventId)->first();

    return $row;
}

/** @return list<string> event ids, in the order the queue took this consumer */
function queuedEventIds(QueueFake $queue, string $consumer): array
{
    return array_values($queue->pushed($consumer)->map(static fn (object $job): string => $job->eventId)->all());
}

it('does not mark a row relayed when the queue refused its consumer, and queues it on the next pass (ADR 0037, T-03)', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $eventId = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        $logs = &capturedLogsRef();
        $queue = refusingQueue(static fn (object $job): bool => true);

        $first = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        expect($first)->toBe(0, 'a row whose consumers were refused was counted as relayed');
        expect(outboxRowOf($eventId)->relayed_at)->toBeNull('the queue refused the consumer and the row was marked relayed all the same: the event is lost for its consumers')
            ->and(outboxRowOf($eventId)->relay_attempts)->toBe(1);

        // Visible each time, with the attempt number.
        $refusals = array_values(array_filter($logs, static fn (array $record): bool => ($record['context']['event_id'] ?? null) === $eventId));
        expect($refusals)->toHaveCount(1)
            ->and($refusals[0]['context']['attempt'] ?? null)->toBe(1);

        // The queue cache is back.
        $queue->refuses = null;
        $second = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        expect($second)->toBe(1)
            ->and(outboxRowOf($eventId)->relayed_at)->not->toBeNull()
            ->and(outboxRowOf($eventId)->relay_attempts)->toBe(2);

        foreach (ConsumerRegistry::consumersFor('message.received') as $consumer) {
            expect(queuedEventIds($queue, $consumer))->toBe([$eventId], $consumer.' was not queued exactly once after the queue came back');
        }

        // The event row was written on the first pass and not a second time.
        expect(DB::connection('pgsql_platform')->table('events')->where('id', $eventId)->count())->toBe(1);

        // And a relayed row is left alone.
        expect(asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(0);
        expect(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$eventId]);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('queues ALL consumers again when only a later one was refused — a repeat, accepted under C-09 (ADR 0037)', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $eventId = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        // TicketReopenConsumer is first in the map and is accepted; the projector is refused.
        $queue = refusingQueue(static fn (object $job): bool => $job instanceof ListProjectorConsumer);

        asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        expect(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$eventId])
            ->and(queuedEventIds($queue, ListProjectorConsumer::class))->toBe([])
            ->and(outboxRowOf($eventId)->relayed_at)->toBeNull('one consumer was never queued and the row was marked relayed');

        $queue->refuses = null;
        asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        // The one that was accepted before is queued a second time: C-09's case, by design.
        expect(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$eventId, $eventId])
            ->and(queuedEventIds($queue, ListProjectorConsumer::class))->toBe([$eventId])
            ->and(outboxRowOf($eventId)->relayed_at)->not->toBeNull();
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('holds the later events of the SAME company behind a refused row, and lets other companies pass (ADR 0037 order)', function (): void {
    [$stuck, $stuckConversation] = ticketFixture('open');
    $stuckId = $stuck->identifier();
    $first = publishedCustomerMessage($stuckId, $stuckConversation);
    $later = publishedCustomerMessage($stuckId, $stuckConversation);

    [$other, $otherConversation] = ticketFixture('open');
    $otherId = $other->identifier();
    $free = publishedCustomerMessage($otherId, $otherConversation);
    commitFixtures();

    try {
        $queue = refusingQueue(static fn (object $job): bool => $job->eventId === $first);

        // A batch of TWO: the stuck company's two rows are the oldest. They must not use
        // the batch up — the other company's row is read in their place.
        asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch(2));

        expect(outboxRowOf($first)->relayed_at)->toBeNull()
            ->and(outboxRowOf($later)->relayed_at)->toBeNull('a later event of the same company went past the one the queue refused')
            ->and(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$free], 'only the other company\'s event may be queued in this pass')
            ->and(outboxRowOf($free)->relayed_at)->not->toBeNull('one company\'s stuck row stopped another company\'s events');

        $queue->refuses = null;
        asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        // In order, when the queue is back.
        expect(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$free, $first, $later]);
    } finally {
        cleanupTenants([$stuckId, $otherId]);
    }
});

it('finishes the row it is on when told to stop, and leaves the rest untouched (ADR 0037, stop)', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $one = publishedCustomerMessage($tenantId, $conversation);
    $two = publishedCustomerMessage($tenantId, $conversation);
    $three = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        $queue = refusingQueue(static fn (object $job): bool => false);

        // The stop arrives while the first row is being relayed: asked between rows,
        // the answer is "yes" from the second question on.
        $asked = 0;
        $relayed = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch(100, function () use (&$asked): bool {
            return ++$asked > 1;
        }));

        expect($relayed)->toBe(1)
            // The row it was on is whole: event written, every consumer queued, marked.
            ->and(outboxRowOf($one)->relayed_at)->not->toBeNull()
            ->and(DB::connection('pgsql_platform')->table('events')->where('id', $one)->count())->toBe(1);
        foreach (ConsumerRegistry::consumersFor('message.received') as $consumer) {
            expect(queuedEventIds($queue, $consumer))->toBe([$one]);
        }

        // The others were not started: no event row, nothing queued, not marked.
        expect(outboxRowOf($two)->relayed_at)->toBeNull()
            ->and(outboxRowOf($three)->relayed_at)->toBeNull()
            ->and(outboxRowOf($two)->relay_attempts)->toBe(0)
            ->and(DB::connection('pgsql_platform')->table('events')->whereIn('id', [$two, $three])->count())->toBe(0);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('outbox:relay stops clean on SIGTERM instead of being killed in the middle of its work', function (): void {
    // The process as compose starts it. APP_ENV is not inherited: Laravel ignores signal
    // handlers under `testing`. A database that is not there keeps it in its waiting loop,
    // far from every real row.
    $relay = new Process(['php', 'artisan', 'outbox:relay', '--sleep=1'], base_path(), ['APP_ENV' => 'local', 'DB_DATABASE' => 'na_no_such_database_test'], timeout: 60);
    $relay->start();

    try {
        $deadline = hrtime(true) + 20e9;
        while (! str_contains($relay->getOutput().$relay->getErrorOutput(), 'not ready yet') && hrtime(true) < $deadline) {
            usleep(100_000);
        }
        expect($relay->isRunning())->toBeTrue($relay->getOutput().$relay->getErrorOutput());

        $relay->signal(SIGTERM);

        // 0 = it ended by itself, after its pass. A process the signal killed reports 143.
        expect($relay->wait())->toBe(0)
            ->and($relay->getOutput())->toContain('outbox:relay: stopped.');
    } finally {
        $relay->stop(5);
    }
});

it('outbox:relay stays alive when the database ends its connection (57P01: a managed database restarts or resizes)', function (): void {
    // The real process, on the test database, with nothing to relay: it sits in its loop.
    $relay = new Process(['php', 'artisan', 'outbox:relay', '--sleep=1'], base_path(), ['APP_ENV' => 'local', 'DB_DATABASE' => (string) config('database.connections.pgsql.database')], timeout: 60);
    $relay->start();
    $platform = DB::connection('pgsql_platform');
    // Its last statement in a pass is the release of the relay's lock.
    $backends = static fn (): array => $platform->select(
        "SELECT pid FROM pg_stat_activity
          WHERE datname = current_database() AND pid <> pg_backend_pid() AND query LIKE '%pg_advisory_unlock($1)%'",
    );
    $waitFor = static function (Closure $condition) use ($relay): bool {
        $deadline = hrtime(true) + 20e9;
        while (hrtime(true) < $deadline && $relay->isRunning()) {
            if ($condition()) {
                return true;
            }
            usleep(100_000);
        }

        return false;
    };

    try {
        expect($waitFor(static fn (): bool => $backends() !== []))->toBeTrue('the relay never asked the database: '.$relay->getOutput().$relay->getErrorOutput());

        // What a restart of a managed database does to every open connection.
        foreach ($backends() as $backend) {
            $platform->select('SELECT pg_terminate_backend(?)', [$backend->pid]);
        }

        // It must come back with a NEW connection and go on, not end.
        expect($waitFor(static fn (): bool => $backends() !== []))->toBeTrue('the relay ended instead of waiting for the database: '.$relay->getOutput().$relay->getErrorOutput());
        sleep(2);
        expect($relay->isRunning())->toBeTrue($relay->getOutput().$relay->getErrorOutput());

        $relay->signal(SIGTERM);
        expect($relay->wait())->toBe(0);
    } finally {
        $relay->stop(5);
    }
});

it('keeps working when a row was refused more often than its counter can hold (relay_attempts is a smallint)', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $eventId = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        DB::connection('pgsql_platform')->table('outbox')->where('event_id', $eventId)->update(['relay_attempts' => OutboxRelay::MAX_COUNTED_ATTEMPTS]);
        $queue = refusingQueue(static fn (object $job): bool => true);

        // Refused once more: the counter is full and stays full; the relay does not break.
        expect(asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(0)
            ->and(outboxRowOf($eventId)->relay_attempts)->toBe(32767);

        // The queue is back: the row goes through like any other.
        $queue->refuses = null;
        expect(asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(1)
            ->and(outboxRowOf($eventId)->relayed_at)->not->toBeNull()
            ->and(outboxRowOf($eventId)->relay_attempts)->toBe(32767);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('lets a refused company rest longer each time, and queues ALL consumers again at each try — it keeps no memory of what the queue took', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $eventId = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        $consumers = ConsumerRegistry::consumersFor('message.received');
        $last = $consumers[count($consumers) - 1];
        $queue = refusingQueue(static fn (object $job): bool => $job instanceof $last);

        // One relay process, ten passes, one second apart (its own clock, given here).
        $second = 0.0;
        $relay = new OutboxRelay(function () use (&$second): float {
            return $second;
        });

        for ($pass = 0; $pass < 10; $pass++) {
            $second = (float) $pass;
            asPlatformWorker(fn (): int => $relay->relayBatch());
        }

        // Tried at second 0, 1, 3 and 8: the rest after a refusal is 1, 2, 5, then 15 seconds.
        expect(outboxRowOf($eventId)->relay_attempts)->toBe(4, 'a refused row was tried at every pass')
            ->and(outboxRowOf($eventId)->relayed_at)->toBeNull();

        // The queue cache falls over and comes back EMPTY: what it "took" before is gone.
        $queue->refuses = null;
        (fn () => $this->jobs = [])->call($queue);
        $second = 100.0;
        expect(asPlatformWorker(fn (): int => $relay->relayBatch()))->toBe(1);

        // Every consumer is in the queue — also the ones it had taken before the fall.
        foreach ($consumers as $consumer) {
            expect(queuedEventIds($queue, $consumer))->toBe([$eventId], $consumer.' was not queued again: the relay trusted its memory of a queue that came back empty');
        }
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('does nothing while another relay is at work — two relays never queue the same event twice', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $eventId = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    try {
        $queue = refusingQueue(static fn (object $job): bool => false);

        // "Another relay": a second database session that holds the relay's lock.
        DB::selectOne('SELECT pg_advisory_lock(?)', [OutboxRelay::LOCK_KEY]);

        try {
            expect(asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(0, 'a second relay worked the backlog while the first held it')
                ->and(outboxRowOf($eventId)->relayed_at)->toBeNull()
                ->and(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([]);
        } finally {
            DB::selectOne('SELECT pg_advisory_unlock(?)', [OutboxRelay::LOCK_KEY]);
        }

        expect(asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(1)
            ->and(queuedEventIds($queue, TicketReopenConsumer::class))->toBe([$eventId]);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('says for how long another session has held the relay lock, so a relay that does nothing does not look alive', function (): void {
    $second = 0.0;
    $relay = new OutboxRelay(function () use (&$second): float {
        return $second;
    });

    expect($relay->lockedOutSeconds())->toBe(0.0);

    DB::selectOne('SELECT pg_advisory_lock(?)', [OutboxRelay::LOCK_KEY]);

    try {
        asPlatformWorker(fn (): int => $relay->relayBatch());
        $second = 45.0;
        asPlatformWorker(fn (): int => $relay->relayBatch());

        expect($relay->lockedOutSeconds())->toBe(45.0);
    } finally {
        DB::selectOne('SELECT pg_advisory_unlock(?)', [OutboxRelay::LOCK_KEY]);
    }

    // The lock is free again: the relay works, and the count is back at 0.
    $second = 46.0;
    asPlatformWorker(fn (): int => $relay->relayBatch());

    expect($relay->lockedOutSeconds())->toBe(0.0);

    // The relay's database session notices a dead network within about half a minute.
    $idle = asPlatformWorker(fn (): string => (string) DB::connection('pgsql_platform')->selectOne("SELECT current_setting('tcp_keepalives_idle') AS v")->v);
    expect($idle)->toBe('10');
    // Also when an answer is on its way to it (what it does: DatabaseLineDiesTest, "lets go of a lock").
    expect(DB::connection('pgsql_platform')->scalar("SELECT current_setting('tcp_user_timeout')"))->toBe('25000');
});

it('outbox:relay gives no sign of life and warns while another session holds its lock for more than 30 seconds', function (): void {
    $source = (string) file_get_contents(app_path('Console/Commands/RelayOutbox.php'));

    // The order in the loop: the lock question comes first, the heartbeat only in its "else".
    expect($source)->toMatch('/lockedOutSeconds\(\).*LOCKED_OUT_WARN_SECONDS.*\$this->warn\(.*\} else \{.*Heartbeat::beat\(Heartbeat::RELAY\)/s')
        ->and(substr_count($source, 'Heartbeat::beat('))->toBe(1);
});

it('outbox:relay recovers BY ITSELF after the queue cache was away: the real process, a real Redis, stopped and started', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();
    $before = publishedCustomerMessage($tenantId, $conversation);
    commitFixtures();

    // The real Redis stays up; the relay reaches it through a forwarder that this test
    // stops and starts. For the relay that is exactly "the queue cache is away / is back".
    // A port that is free now: the system is asked for one.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    expect($probe)->not->toBeFalse('the system gave no free port');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $forwarder = static function () use ($port): Process {
        $process = new Process(['php', base_path('tests/Support/Network/tcp-relay.php'), (string) $port, (string) config('database.redis.durable.host'), (string) config('database.redis.durable.port')]);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));

        return $process;
    };
    $waitFor = static function (Closure $condition, int $seconds): bool {
        $deadline = hrtime(true) + $seconds * 1e9;
        while (hrtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(200_000);
        }

        return false;
    };

    $redis = $forwarder();
    $relay = new Process(['php', 'artisan', 'outbox:relay', '--sleep=1'], base_path(), [
        'APP_ENV' => 'local', 'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
        'QUEUE_CONNECTION' => 'redis', 'REDIS_DURABLE_URL' => '', 'REDIS_DURABLE_HOST' => '127.0.0.1', 'REDIS_DURABLE_PORT' => (string) $port,
        'REDIS_PREFIX' => 'na-test-relay-',
    ], timeout: 120);
    $relay->start();

    try {
        // 1. The cache is there: the event goes through, into the real queue.
        expect($waitFor(static fn (): bool => outboxRowOf($before)->relayed_at !== null, 30))->toBeTrue('the relay did not relay with the queue cache up: '.$relay->getOutput().$relay->getErrorOutput());

        // 2. The cache is away: a new event is refused and stays in the backlog.
        $redis->stop(0);
        bindTenant($tenant);
        $during = publishedCustomerMessage($tenantId, $conversation);
        expect($waitFor(static fn (): bool => outboxRowOf($during)->relay_attempts >= 1, 30))->toBeTrue('the relay did not try the event while the cache was away')
            ->and(outboxRowOf($during)->relayed_at)->toBeNull();

        // 3. The cache is back. Nobody restarts the relay.
        $redis = $forwarder();

        expect($waitFor(static fn (): bool => outboxRowOf($during)->relayed_at !== null, 40))->toBeTrue('the queue cache is back and the relay still cannot queue: it must be restarted by hand. '.$relay->getErrorOutput())
            ->and($relay->isRunning())->toBeTrue();
    } finally {
        $relay->stop(5);
        $redis->stop(0);
        cleanupTenants([$tenantId]);
    }
});

it('ADR 0037: the relay ends its pass when the session that held its lock is gone', function (Closure $lose): void {
    [$tenant, $conversation] = ticketFixture('open');
    $events = [];
    foreach (range(1, 3) as $ignored) {
        $events[] = publishedCustomerMessage($tenant->identifier(), $conversation);
    }
    commitFixtures();
    config(['database.connections.pgsql_second' => config('database.connections.pgsql_platform')]); // straight to the database
    config(['database.connections.pgsql_platform.host' => DeadLine::HOST, 'database.postgres_line' => ['connect' => 2, 'unconfirmed' => 2, 'keepalive_idle' => 2, 'keepalive_interval' => 1, 'keepalive_count' => 3]]);
    DB::purge('pgsql_platform');
    $platform = DB::connection('pgsql_platform');
    $fake = Queue::fake();

    try {
        $second = false;
        $platform->beforeExecuting(function (string $query, array $bindings) use ($lose, $platform, $events, &$second): void {
            if (! $second && str_starts_with($query, 'insert into "events"') && in_array($events[1], $bindings, true)) {
                $second = true;
                $lose($platform);
            }
        });
        rescue(static fn () => asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch()), report: false);

        expect($second)->toBeTrue();
        $relayed = DB::connection('pgsql_second')->table('outbox')->whereIn('event_id', $events)->orderBy('id')->get(['relayed_at', 'relay_attempts']);
        expect($relayed->map(static fn (object $row): array => [$row->relayed_at !== null, $row->relay_attempts])->all())->toBe([[true, 1], [false, 0], [false, 0]])
            ->and($fake->pushed(TicketReopenConsumer::class))->toHaveCount(1);

        // The server lets go of the dead session's lock; the next pass takes it and does the rest.
        DeadLine::say('clean');
        for ($i = 0; $i < 100 && DB::connection('pgsql_second')->selectOne("SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND ((classid::bigint << 32) | objid::bigint) = ?", [OutboxRelay::LOCK_KEY]) !== null; $i++) {
            usleep(50_000);
        }
        expect(asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch()))->toBe(2)
            ->and($fake->pushed(TicketReopenConsumer::class))->toHaveCount(3);
    } finally {
        DB::purge('pgsql_platform');
        DB::purge('pgsql_second');
        config(['database.connections.pgsql_platform' => config('database.connections.pgsql_second')]);
        DeadLine::say('clean');
        cleanupTenants([$tenant->identifier()]);
    }
})->with([
    'the line died' => [static fn () => DeadLine::say('die')],
    'the server ended it, and the framework took a new one' => [static function (Connection $platform): void {
        $process = $platform->getRawPdo()->query('SELECT pg_backend_pid()')->fetchColumn();
        DB::connection('pgsql_second')->select('SELECT pg_terminate_backend(?, 5000)', [$process]);
    }],
]);
