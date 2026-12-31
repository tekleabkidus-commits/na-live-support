<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\Database\DatabaseAway;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;
use Throwable;
use WeakReference;

/**
 * Moves committed outbox rows onto the event queues (Doc 01 T-03, FS-02, AC-04, NFR-04).
 *
 * ────────────────────────────────────────────────────────────────────────────────
 * WHAT "EXACTLY-ONCE-IN-EFFECT" ACTUALLY MEANS HERE (AC-04).
 *
 * AC-04: "crash relay between DB commit and queue push → event still delivered
 * exactly-once-in-effect."
 *
 * There is no exactly-once delivery. Two systems — Postgres and Redis — cannot be updated
 * atomically without a distributed transaction, so any relay must choose which way to fail:
 *
 *   push, then mark relayed  → a crash between them re-pushes on restart. DUPLICATE.
 *   mark relayed, then push  → a crash between them loses the event. LOSS.
 *
 * This relay chooses DUPLICATE, deliberately and permanently. A duplicate is recoverable by
 * a consumer that is idempotent on `event_id` (C-09), which is a convention CI can enforce.
 * A lost event is not recoverable by anything: nothing anywhere records that it should have
 * existed, and Doc 01 §21's warning applies — "the difference between reporting is
 * eventually right and reporting is quietly wrong".
 *
 * So "exactly-once-in-effect" is a property of the PAIR: at-least-once transport plus
 * idempotent consumers. Anyone tempted to reorder these two statements to avoid duplicates
 * is trading a handled case for an undetectable one.
 * ────────────────────────────────────────────────────────────────────────────────
 *
 * FS-02: "relay resumes from last relayed id — no loss, no duplication (consumer
 * idempotency)." Resumption is not stored state: the query itself is `relayed_at IS NULL`,
 * so the backlog IS the cursor. A relay that crashes and restarts, or two relays running
 * during a deploy, both converge without coordination — there is no watermark to corrupt.
 *
 * QUEUED BEFORE MARKED (ADR 0037, amending ADR 0011): a row is marked relayed only after
 * every one of its consumers was accepted by the queue. A queue that refuses leaves the row
 * in the backlog, so the next pass tries it again — the DUPLICATE side, as chosen above.
 *
 * Runs as a PLATFORM operation, because the backlog spans every tenant and a single-tenant
 * relay would need one worker per tenant. Each event is then re-published INTO its own
 * tenant's context, so a consumer sees exactly the isolation a request would.
 *
 * The row shape below is declared once rather than cast nine times: the query builder hands
 * back stdClass with `mixed` properties, so without it every column read is an
 * undefined-property error at PHPStan max — and it documents the contract this relay depends
 * on.
 *
 * @phpstan-type OutboxRow object{
 *     id: string,
 *     tenant_id: string,
 *     event_id: string,
 *     name: string,
 *     schema_version: int,
 *     payload: string,
 *     correlation_id: string|null,
 *     causation_id: string|null,
 *     metadata: string|null,
 *     occurred_at: string,
 *     relayed_at: string|null,
 *     relay_attempts: int
 * }
 */
final class OutboxRelay
{
    /**
     * Rows per pass. Bounded so one pass cannot hold a transaction open across a huge
     * backlog after an outage, which would block the very writes that are recovering.
     */
    public const BATCH_SIZE = 100;

    /**
     * How long a company's rows rest after the queue refused one of them: 1 s after the
     * first refusal, then longer, at most one minute. Without it a refused row would be
     * tried at every pass (every second). The wait is this process's memory only — a
     * restarted relay starts at the first step again.
     */
    public const REFUSAL_WAIT_SECONDS = [1, 2, 5, 15, 30, 60];

    /** `relay_attempts` is a smallint: the count stops here instead of breaking the relay. */
    public const MAX_COUNTED_ATTEMPTS = 32767;

    /** Advisory-lock key: "outboxrl". One relay at a time works the backlog. */
    public const LOCK_KEY = 0x6F7574626F78726C;

    /** @var array<string, array{refusals: int, until: float}> company → its rest after a refusal */
    private array $resting = [];

    /** Since when another session holds the relay's lock (this relay's clock); null = not locked out. */
    private ?float $lockedOutSince = null;

    /** @var WeakReference<PDO>|null the database session that took the lock of this pass */
    private ?WeakReference $session = null;

    /** @var Closure(): float seconds on a clock that only goes forward */
    private readonly Closure $clock;

    /** @param  (Closure(): float)|null  $clock  given by tests (§8: no clock in a test) */
    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Relay one batch. Returns the number of rows relayed.
     *
     * ORDER (ADR 0037). Rows go in UUIDv7 order. When the queue refuses a row, the LATER
     * rows of that company wait behind it in this pass and in every next one, so no
     * consumer is queued for a later event before an earlier one of the same company.
     * Other companies go on: the batch is filled up with their rows, so one company's
     * stuck row cannot fill every batch and stop the rest.
     *
     * A company whose row was refused RESTS (REFUSAL_WAIT_SECONDS): its rows are not read
     * at all until the rest is over, so a queue that is away for hours is not asked every
     * second. Each try queues ALL consumers of the row again — the relay keeps no memory of
     * "the queue took this one already", because a queue cache that fell over can come
     * back empty, and then that memory would be wrong. The rest is what limits the repeats.
     *
     * ONE RELAY AT A TIME. The pass runs under a database lock; a second relay that
     * starts while one is at work does nothing in that pass (returns 0). Two relays on
     * the same rows would each queue every consumer.
     *
     * A row whose event row cannot be WRITTEN (a poisoned row) holds nobody, as before:
     * "a single poisoned row must not stop the backlog".
     *
     * @param  (callable(): bool)|null  $shouldStop  asked BETWEEN rows; true = finish here
     *                                               (a row that was started is always finished)
     */
    public function relayBatch(int $limit = self::BATCH_SIZE, ?callable $shouldStop = null): int
    {
        return PlatformConnection::run(
            PlatformActor::RetentionJob,
            'outbox relay',
            function () use ($limit, $shouldStop): int {
                $connection = DB::connection(PlatformConnection::NAME);
                // Short keepalives on this session: when the network to this relay breaks
                // without the database hearing of it, the database ends the session after
                // about half a minute and the lock is free — not after hours. The fourth limit is
                // for an answer that is on its way: then no keep-alive question is sent.
                /** @var object{locked: bool} $lock */
                $lock = $connection->selectOne(
                    "SELECT set_config('tcp_keepalives_idle', '10', false), set_config('tcp_keepalives_interval', '5', false),
                            set_config('tcp_keepalives_count', '3', false), set_config('tcp_user_timeout', '25000', false),
                            pg_try_advisory_lock(?) AS locked",
                    [self::LOCK_KEY],
                );

                if (! $lock->locked) {
                    $this->lockedOutSince ??= ($this->clock)();

                    return 0;
                }

                $this->lockedOutSince = null;
                $session = $connection->getRawPdo();
                $this->session = $session instanceof PDO ? WeakReference::create($session) : null;

                try {
                    return $this->relayLocked($limit, $shouldStop);
                } finally {
                    /** @var object{unlocked: bool|null}|null $unlock */
                    $unlock = $connection->selectOne('SELECT pg_advisory_unlock(?) AS unlocked', [self::LOCK_KEY]);

                    if ($unlock === null || $unlock->unlocked !== true) {
                        Log::warning('outbox relay: the lock was not held any more when the pass ended (the database session was replaced during the pass)');
                    }
                }
            },
        );
    }

    /**
     * For how many seconds every pass of this relay has found the lock taken. 0 = it works.
     * A relay that is locked out does nothing, and must not look alive (RelayOutbox).
     */
    public function lockedOutSeconds(): float
    {
        return $this->lockedOutSince === null ? 0.0 : ($this->clock)() - $this->lockedOutSince;
    }

    /** @param  (callable(): bool)|null  $shouldStop */
    private function relayLocked(int $limit, ?callable $shouldStop): int
    {
        $now = ($this->clock)();
        $relayed = 0;
        $visited = 0;
        $afterId = null;
        /** @var array<string, true> $held companies with a row the queue refused, now or a moment ago */
        $held = [];

        foreach ($this->resting as $tenantId => $rest) {
            if ($rest['until'] > $now) {
                $held[(string) $tenantId] = true;
            }
        }

        while ($visited < $limit) {
            /** @var \Illuminate\Support\Collection<int, OutboxRow> $rows */
            $rows = DB::connection(PlatformConnection::NAME)
                ->table('outbox')
                ->whereNull('relayed_at')
                ->when($afterId !== null, static fn ($query) => $query->where('id', '>', $afterId))
                ->when($held !== [], static fn ($query) => $query->whereNotIn('tenant_id', array_keys($held)))
                // UUIDv7 ordering is real ordering (C-01/C-11), so this is causal
                // order without a wall clock (EC-08).
                ->orderBy('id')
                ->limit($limit - $visited)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            $skipped = 0;

            foreach ($rows as $row) {
                if ($shouldStop !== null && $shouldStop()) {
                    return $relayed;
                }

                $afterId = $row->id;

                if (isset($held[$row->tenant_id])) {
                    $skipped++;

                    continue;
                }

                $visited++;
                $outcome = $this->relayOne($row);

                if ($outcome === self::RELAYED) {
                    $relayed++;
                    unset($this->resting[$row->tenant_id]);
                } elseif ($outcome === self::LOCK_LOST) {
                    return $relayed;
                } elseif ($outcome === self::QUEUE_REFUSED) {
                    $held[$row->tenant_id] = true;
                    $refusals = ($this->resting[$row->tenant_id]['refusals'] ?? 0) + 1;
                    $wait = self::REFUSAL_WAIT_SECONDS[min($refusals, count(self::REFUSAL_WAIT_SECONDS)) - 1];
                    $this->resting[$row->tenant_id] = ['refusals' => $refusals, 'until' => $now + $wait];
                }
            }

            // Nothing was held back in this read, so nothing is left to read in
            // the place of a held row.
            if ($skipped === 0) {
                break;
            }
        }

        return $relayed;
    }

    /** The column is a smallint; a row refused for hours must not break the relay by counting. */
    private const COUNT_ONE_MORE = 'LEAST(relay_attempts::int + 1, '.self::MAX_COUNTED_ATTEMPTS.')';

    private const RELAYED = 'relayed';

    private const POISONED = 'poisoned';

    private const QUEUE_REFUSED = 'queue_refused';

    private const LOCK_LOST = 'lock_lost';

    /**
     * The lock ends with the session that took it (ADR 0052). When the framework has replaced that session, another
     * relay can be at work, so this pass ends; the next one asks for the lock again. Nothing is sent to the database.
     */
    private function hasItsSession(): bool
    {
        $session = DB::connection(PlatformConnection::NAME)->getRawPdo();

        return $session instanceof PDO && $this->session?->get() === $session;
    }

    /**
     * Relay a single row, in three steps that each can be repeated (ADR 0037):
     *
     *   1. append the event to `events` — a repeat writes nothing: the primary key
     *      (id, occurred_at) is the event's own, copied byte-identically (A-33), so the
     *      database refuses the second copy (C-09 as database physics) and the relay
     *      reads that refusal as "already written";
     *   2. queue every mapped durable consumer (ADR 0011's dispatch map);
     *   3. mark the row relayed.
     *
     * A stop, a crash or a refusing queue anywhere before step 3 leaves the row in the
     * backlog, and the next pass does all three again. That can queue a consumer twice —
     * also the ones that WERE accepted before the refusal — and never zero times. Twice
     * is what C-09 exists for (every consumer is idempotent on event_id); zero times was
     * the fault: the row was marked first, the queue error was only logged, and nothing
     * ever queued the consumer again.
     *
     * Step 1 commits BEFORE step 2 on purpose: a consumer re-reads its event row, and a
     * worker can take the job at once.
     *
     * @param  OutboxRow  $row
     * @return self::RELAYED|self::POISONED|self::QUEUE_REFUSED|self::LOCK_LOST
     */
    private function relayOne(object $row): string
    {
        $connection = DB::connection(PlatformConnection::NAME);
        $id = $row->id;

        try {
            $connection->table('events')->insert([
                // The EVENT's id, not the outbox row's — consumers are idempotent on
                // this, so it must survive a re-publish unchanged (C-09).
                'id' => $row->event_id,
                'tenant_id' => $row->tenant_id,
                'name' => $row->name,
                'schema_version' => $row->schema_version,
                'payload' => $row->payload,
                'correlation_id' => $row->correlation_id,
                'causation_id' => $row->causation_id,
                // Packet #3 (amendment 6): envelope metadata copies byte-identically,
                // like every other envelope field — the relay knows nothing about keys.
                'metadata' => $row->metadata,
                // THE COPY IS THE CONTRACT (A-33, ruled at the S07 step-1 checkpoint;
                // BUILD-STATUS row 9 corrected there): this value is outbox.occurred_at —
                // DB time at publish (the outbox default now()), copied byte-identically so
                // a re-driven row re-produces the SAME composite key and the events PK
                // (id, occurred_at) refuses the duplicate — C-09 as DATABASE PHYSICS.
                // Supplying anything else here (a fresh clock, an app value) is sabotage
                // #21: the A-33 byte-identical proof in EventsOccurredAtTreatmentTest goes
                // red. Ordered reads over events get their guarantee from the T-07
                // watermark + UUIDv7 within-stamp tiebreak (A-33 B-4), not from this stamp
                // being relay-time.
                'occurred_at' => $row->occurred_at,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The event row is there already: an earlier pass wrote it and did not reach
            // the mark (a stop, a crash, a refusing queue). The primary key refused the
            // second copy — that refusal IS the proof, so the row goes on to its consumers.
        } catch (Throwable $e) {
            // The database is away: that says nothing about this row, and the lock is gone with the session.
            if ($e instanceof PDOException && DatabaseAway::isCauseOf($e)) {
                throw $e;
            }

            // A single poisoned row must not stop the backlog. Counted so a row that fails
            // forever becomes visible rather than silently retried at every pass.
            $this->countAttempt($id);

            Log::error('outbox relay failed for one row', [
                'outbox_id' => $id,
                'event_name' => $row->name,
                'attempt' => $row->relay_attempts + 1,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return self::POISONED;
        }

        if (! $this->hasItsSession()) {
            return self::LOCK_LOST;
        }

        if (! $this->dispatchConsumers($row)) {
            $this->countAttempt($id);

            return self::QUEUE_REFUSED;
        }

        $connection->table('outbox')
            ->where('id', $id)
            ->update([
                'relayed_at' => $connection->raw('now()'),
                'relay_attempts' => $connection->raw(self::COUNT_ONE_MORE),
            ]);

        return self::RELAYED;
    }

    private function countAttempt(string $outboxId): void
    {
        $connection = DB::connection(PlatformConnection::NAME);

        $connection->table('outbox')
            ->where('id', $outboxId)
            ->update(['relay_attempts' => $connection->raw(self::COUNT_ONE_MORE)]);
    }

    /**
     * ADR 0011: queue every mapped durable consumer for a row. The consumer is handed
     * the event id ONLY and re-reads the row under its own tenant context; tenant and
     * correlation are stamped from the outbox row so C-14's thread runs unbroken from
     * the originating request into the consumer.
     *
     * A dispatch that THROWS (queue unreachable) stops here and answers false: the row
     * is not marked, and the whole list is queued again on the next pass (ADR 0037).
     * Logged as an error every time, with the attempt number, so a row that is refused
     * again and again is seen. Failures AFTER a successful push (the consumer crashing)
     * are not this method's problem: tries ×3 and the dead-letter machinery own those
     * (FS-02).
     *
     * @param  OutboxRow  $row
     */
    private function dispatchConsumers(object $row): bool
    {
        foreach (ConsumerRegistry::consumersFor($row->name) as $consumerClass) {
            try {
                $job = new $consumerClass($row->event_id);
                $job->tenantId = $row->tenant_id;
                $job->correlationId = $row->correlation_id;

                dispatch($job);
            } catch (Throwable $e) {
                Log::error('outbox consumer could not be queued — the row stays in the backlog and is tried again (ADR 0037)', [
                    'outbox_id' => $row->id,
                    'event_id' => $row->event_id,
                    'event_name' => $row->name,
                    'consumer' => $consumerClass,
                    'attempt' => $row->relay_attempts + 1,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * The relay's lag, in seconds, for §12's ≤2 s p95 budget and its 60 s alert.
     *
     * Measured from the OLDEST unrelayed row, not the newest: the newest tells you the relay
     * is alive, the oldest tells you how far behind it is. A relay processing recent events
     * quickly while one old row sits stuck would look healthy by the wrong measure.
     */
    public function lagSeconds(): float
    {
        return PlatformConnection::run(
            PlatformActor::RetentionJob,
            'outbox lag probe',
            function (): float {
                // GREATEST(0, …) because this metric feeds an alert threshold and a negative
                // lag is meaningless to one — "2 seconds behind" is actionable, "-0.4 seconds
                // behind" is a puzzle, and a comparison like `lag > 60` behaves unpredictably
                // around a value that should be impossible.
                //
                // It CAN go negative, which is why the clamp is here rather than assumed away:
                // `occurred_at` defaults to Postgres `now()`, which is the WRITING
                // transaction's start time, not the moment of the INSERT. A row written late
                // in a long transaction is therefore stamped earlier than it was written —
                // and, read back from a different connection, can appear stamped in the
                // future relative to that reader's statement time. Observed as an
                // intermittently negative lag in tests.
                /** @var list<object{lag: float|string|null}> $rows */
                $rows = DB::connection(PlatformConnection::NAME)->select(
                    'SELECT GREATEST(0, COALESCE(EXTRACT(EPOCH FROM (now() - MIN(occurred_at))), 0)) AS lag
                     FROM outbox WHERE relayed_at IS NULL',
                );

                return (float) ($rows[0]->lag ?? 0);
            },
        );
    }
}
