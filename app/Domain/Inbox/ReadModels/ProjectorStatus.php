<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Jobs\Inbox\ListProjectorConsumer;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;

/**
 * FS-01's staleness signal: the projector heartbeats on every applied event;
 * the workspace reads the gap. Lists FREEZE CORRECT-AS-OF when the projector
 * is down (the ZSETs simply stop moving — nothing here fabricates
 * freshness), the pill appears past 30 s, and NO agent action is blocked —
 * writes ride the normal APIs untouched. HONEST CORRECTION (step 14): this
 * docblock used to say the pill was "rendered at step 8" — it was not; the
 * prop was plumbed and nothing consumed it, found when the relay ruling's
 * FS-01 re-drill went looking for the surface it had to prove. The banner
 * renders at step 14, fed by the 30 s status heartbeat, and shows only for
 * staleness WITH pending work (a quiet stack is not an outage).
 *
 * The heartbeat is OPS METADATA, not an ordering key or metric (R-19b
 * analysis: wall-clock seconds are fine here; nothing orders by it, and the
 * staleness test drives the STORED VALUE, never a sleep).
 *
 * SABOTAGE #18's TARGET: suppress the heartbeat (or hardcode staleSeconds)
 * and the FS-01 staleness proof in InboxResilienceTest goes red.
 */
final class ProjectorStatus
{
    private const CONNECTION = 'volatile';

    public const STALE_AFTER_SECONDS = 30;

    /** `outbox.occurred_at` and the beat are whole seconds: an event can look this much newer than its own handling. */
    private const ROUNDING_SECONDS = 1;

    public function __construct(
        private readonly RedisFactory $redis,
        private readonly TenantContext $context,
    ) {}

    public function key(): string
    {
        return sprintf('t:%s:inbox:projector_heartbeat', $this->context->tenantId());
    }

    /** Called by the consumer after every applied event. */
    public function beat(): void
    {
        $this->redis->connection(self::CONNECTION)->command('set', [$this->key(), (string) time()]);
    }

    /** Seconds since the last applied event; null = never beat (cold tenant). */
    public function staleSeconds(): ?int
    {
        /** @var string|false|null $raw */
        $raw = $this->redis->connection(self::CONNECTION)->command('get', [$this->key()]);
        if ($raw === false || $raw === null) {
            return null;
        }

        return max(0, time() - (int) $raw);
    }

    public function isStale(): bool
    {
        $stale = $this->staleSeconds();

        return $stale !== null && $stale > self::STALE_AFTER_SECONDS;
    }

    /**
     * What the banner needs, for everybody who looks at a list (BR-01), Online or not: how old
     * the lists are, and whether they miss anything. Beat-age ALONE lies on a quiet stack (no
     * events ≠ a dead projector), so the banner shows only for staleness WITH pending work:
     * a change the relay still holds (whatever its kind: a stopped relay delays everything), or
     * one the projector gets and has not applied. Kinds it never gets cannot make a list old.
     *
     * WITHOUT A BEAT (a new company, or a fast cache that lost it) the age is that of the
     * oldest change still waiting, by the database's clock (C-11); nothing waits = no age.
     *
     * statement_timestamp(), not clock_timestamp(): only a time that stands still during the
     * query can bound an index, and `events` is a year of history.
     *
     * @return array{stale_seconds: int|null, pending: bool}
     */
    public function answer(): array
    {
        $stale = $this->staleSeconds();
        if ($stale === null) {
            $waiting = max($this->oldestUnrelayed(), $this->oldestUnapplied());

            return ['stale_seconds' => $waiting > 0 ? $waiting : null, 'pending' => $waiting > self::STALE_AFTER_SECONDS];
        }

        return ['stale_seconds' => $stale, 'pending' => $stale > self::STALE_AFTER_SECONDS && ($this->oldestUnrelayed() > 0
            || DB::table('events')
                ->whereIn('name', self::projectedEvents())
                ->whereRaw('occurred_at > statement_timestamp() - make_interval(secs => ?)', [$stale - self::ROUNDING_SECONDS])
                ->whereRaw('occurred_at < statement_timestamp() - make_interval(secs => ?)', [self::STALE_AFTER_SECONDS])
                ->exists())];
    }

    /** Age of the oldest change the relay has not passed on for longer than the threshold; 0 = none. */
    private function oldestUnrelayed(): int
    {
        // Oldest first by id (UUIDv7, C-11): the partial index of unrelayed rows, one row read.
        /** @var int|null $age */
        $age = DB::table('outbox')
            ->where('tenant_id', $this->context->tenantId())
            ->whereNull('relayed_at')
            ->whereRaw('occurred_at < statement_timestamp() - make_interval(secs => ?)', [self::STALE_AFTER_SECONDS])
            ->orderBy('id')->limit(1)
            ->selectRaw('ceil(extract(epoch FROM clock_timestamp() - occurred_at))::int AS age')->value('age');

        return $age ?? 0;
    }

    /**
     * Age of the oldest change that was passed on but not applied; 0 = none. The projector stamps
     * the list row at every ticket event, so a row that is older than the event, or missing, says
     * that its turn has not come. Asked only without a beat: the newest 100 such events of a day.
     */
    private function oldestUnapplied(): int
    {
        $recent = DB::table('events')
            ->where('tenant_id', $this->context->tenantId())
            ->whereIn('name', self::stampingEvents())
            ->whereRaw('occurred_at < statement_timestamp() - make_interval(secs => ?)', [self::STALE_AFTER_SECONDS])
            ->whereRaw("occurred_at > statement_timestamp() - interval '1 day'")
            ->orderByDesc('occurred_at')->limit(100)
            ->selectRaw("occurred_at, (payload->>'ticket_id')::uuid AS ticket_id");

        /** @var int|null $age */
        $age = DB::query()->fromSub($recent, 'e')
            ->join('tickets as t', 't.id', '=', 'e.ticket_id')
            ->leftJoin('ticket_list_items as li', 'li.ticket_id', '=', 'e.ticket_id')
            ->whereRaw('(li.ticket_id IS NULL OR li.updated_at < e.occurred_at - make_interval(secs => ?))', [self::ROUNDING_SECONDS])
            ->selectRaw('ceil(extract(epoch FROM clock_timestamp() - min(e.occurred_at)))::int AS age')->value('age');

        return $age ?? 0;
    }

    /** @return list<string> the kinds the projector gets (ConsumerRegistry, the one list) */
    public static function projectedEvents(): array
    {
        return array_keys(array_filter(ConsumerRegistry::map(), static fn (array $consumers): bool => in_array(ListProjectorConsumer::class, $consumers, true)));
    }

    /** @return list<string> of those, the kinds that name ONE ticket: each of them stamps its list row */
    public static function stampingEvents(): array
    {
        return array_values(array_filter(self::projectedEvents(), static fn (string $name): bool => str_starts_with($name, 'ticket.')
            && in_array('ticket_id', EventCatalog::definition($name)['payload'], true)));
    }
}
