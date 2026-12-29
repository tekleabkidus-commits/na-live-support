<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Domain\Inbox\Realtime\ViewHash;
use App\Domain\Inbox\Views\SavedViews;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FS-02 ON THE READ (Doc 07): a view the fast cache lost is rebuilt from the
 * database the moment somebody reads it — never served as an empty list.
 *
 * WHY "the key is missing" IS NOT THE TEST. A sorted set with no members does
 * not exist in Redis, so a missing key means EITHER "lost" OR "honestly
 * empty". And after a loss the projector keeps writing: the first new ticket
 * re-creates the key with ONE member, and the set then exists while holding a
 * fraction of the truth. So each view carries a small BUILT MARKER beside it:
 *
 *   marker absent                → the set is not known to be whole: reconcile
 *                                  it against the direct query (the loss, the
 *                                  partial-after-loss, and a never-read view
 *                                  all land here);
 *   marker present, set present  → trusted (the projector keeps it true, and
 *                                  NFR-07's hourly check repairs drift);
 *   marker present, set missing  → empty OR evicted alone: one cheap EXISTS
 *                                  on the direct query tells them apart.
 *
 * The marker dies with the cache (same store, same loss), which is the point.
 * C-07: tenant-prefixed, mandatory TTL — its expiry costs one reconcile per
 * view per week, which is also a free self-heal.
 *
 * RECONCILE, NOT FLUSH-AND-FILL: truth rows are added/rescored and strangers
 * removed in place, so a read racing the projector never sees a half-empty
 * set.
 *
 * Scoped A-30 variants keep their own one code path (ViewVariants::ensure).
 */
final class ViewRecovery
{
    private const CONNECTION = 'volatile';

    /** C-07's mandatory TTL — the views' own. */
    private const TTL_SECONDS = 604_800; // 7 days

    public function __construct(
        private readonly ViewZsets $zsets,
        private readonly RedisFactory $redis,
        private readonly TenantContext $context,
        private readonly SavedViews $savedViews,
    ) {}

    /** t:{tenant}:view-built:{key} — beside, never inside, the view keyspace. */
    public function markerKey(string $viewKey): string
    {
        return sprintf('t:%s:view-built:%s', $this->context->tenantId(), $viewKey);
    }

    /**
     * A base or per-user SYSTEM view (`unassigned`, `my_open:{user}` …).
     * Scoped variants and saved views are not this method's business.
     */
    public function ensureSystem(string $viewKey, string $view): void
    {
        if (str_contains($viewKey, ':scope:') || str_starts_with($viewKey, 'saved:')
            || ! in_array($view, [...ViewHash::PER_USER_VIEWS, ...SystemViews::BASE_VIEWS], true)) {
            return;
        }

        $userId = str_contains($viewKey, ':') ? explode(':', $viewKey, 2)[1] : null;
        $query = static fn (): \Illuminate\Database\Query\Builder => SystemViews::directQuery($view, $userId);

        if (! $this->needsRebuild($viewKey, static fn (): bool => DB::query()->fromSub($query(), 'truth')->exists())) {
            return;
        }

        /** @var list<object{id: string, sort_at: string|null}> $rows */
        $rows = $query()->get()->all();
        $this->reconcile($viewKey, $rows);
        $this->markBuilt($viewKey);
    }

    /**
     * A base SAVED view (`saved:{id}`): the definition is re-run in full and
     * re-registered in the projector's index — which the cache lost too.
     *
     * @param  array<string, mixed>  $filters
     */
    public function ensureSaved(string $savedViewId, array $filters): void
    {
        $viewKey = 'saved:'.$savedViewId;
        $registered = in_array($savedViewId, $this->savedViews->materializedIds(), true);

        // Not in the projector's index = lost with the cache: rebuild, whatever
        // the marker says. Registered: the same three-way test as a system
        // view — a missing set with its marker present is rebuilt only when
        // the definition really has rows (honestly empty is left alone).
        $rebuild = $registered
            ? $this->needsRebuild($viewKey, fn (): bool => $this->savedViews->hasRows($filters))
            : $this->logRebuild($viewKey);
        if (! $rebuild) {
            return;
        }

        $this->savedViews->materialize($savedViewId, $filters);
        $this->markBuilt($viewKey);
    }

    /**
     * Make a set equal to its truth, in place. Returns what it changed —
     * NFR-07's checker reports exactly this.
     *
     * @param  list<object{id: string, sort_at: string|null}>  $truthRows
     * @return array{missing: list<string>, extra: list<string>}
     */
    public function reconcile(string $viewKey, array $truthRows): array
    {
        $materialized = array_fill_keys($this->zsets->allIds($viewKey), true);

        $missing = [];
        $truth = [];
        foreach ($truthRows as $row) {
            $truth[$row->id] = true;
            if (! isset($materialized[$row->id])) {
                $missing[] = $row->id;
                $this->zsets->add($viewKey, $row->id, $row->sort_at !== null ? ViewZsets::toMicros($row->sort_at) : 0);
            }
        }

        $extra = [];
        foreach (array_keys($materialized) as $id) {
            $id = (string) $id;
            if (! isset($truth[$id])) {
                $extra[] = $id;
                $this->zsets->remove($viewKey, $id);
            }
        }

        return ['missing' => $missing, 'extra' => $extra];
    }

    public function markBuilt(string $viewKey): void
    {
        $this->redis->connection(self::CONNECTION)->command('setex', [$this->markerKey($viewKey), self::TTL_SECONDS, '1']);
    }

    /**
     * @param  callable(): bool  $truthHasRows  asked ONLY when the marker is present and the set is missing
     */
    private function needsRebuild(string $viewKey, callable $truthHasRows): bool
    {
        $connection = $this->redis->connection(self::CONNECTION);

        /** @var int|string $marked */
        $marked = $connection->command('exists', [$this->markerKey($viewKey)]);
        if ((int) $marked === 0) {
            $this->logRebuild($viewKey);

            return true;
        }

        /** @var int|string $present */
        $present = $connection->command('exists', [$this->zsets->key($viewKey)]);
        if ((int) $present === 1 || ! $truthHasRows()) {
            return false; // whole, or honestly empty
        }

        $this->logRebuild($viewKey);

        return true;
    }

    /** FS-02's perf-degraded flag: the alert rides the log + metric (Doc 18). */
    private function logRebuild(string $viewKey): true
    {
        Log::warning('inbox view ZSET missing — rebuilt on read (FS-02)', [
            'view_key' => $viewKey,
            'metric' => 'inbox.view.rebuilt_on_read',
        ]);

        return true;
    }
}
