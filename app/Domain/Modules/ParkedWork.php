<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What arrived for a module while it was off (Doc 16 FR-12, EC-06, BR-04; B6-S13 L07): kept
 * whole, counted on the module's card, run in the order it came when the module is on again.
 *
 * Two kinds use it: a durable consumer (`work_class` is the consumer, the event row is the
 * content) and a raw inbound update (`reference` holds it). Both are one row per piece of
 * work, so a delivery that comes twice waits once (C-09).
 */
final class ParkedWork
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  class-string  $workClass
     * @param  array<string, mixed>  $reference
     */
    public function park(string $featureKey, string $workClass, string $eventId, array $reference = []): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO parked_module_work (id, tenant_id, feature_key, work_class, event_id, reference)
            VALUES (?, ?, ?, ?, ?, ?::jsonb)
            ON CONFLICT ON CONSTRAINT parked_module_work_once
                DO UPDATE SET released_at = NULL, handed_out_at = NULL, feature_key = EXCLUDED.feature_key, reference = EXCLUDED.reference
            SQL, [
            (string) Str::uuid7(), $this->context->tenantId(), $featureKey, $workClass, $eventId,
            json_encode($reference === [] ? new \stdClass : $reference, JSON_THROW_ON_ERROR),
        ]);
    }

    /** This piece of work was let through already: it must run now and not wait again. */
    public function wasReleased(string $workClass, string $eventId): bool
    {
        return DB::table('parked_module_work')->where('work_class', $workClass)->where('event_id', $eventId)->whereNotNull('released_at')->exists();
    }

    public function anyWaiting(string $featureKey): bool
    {
        return DB::table('parked_module_work')->where('feature_key', $featureKey)->whereNull('released_at')->exists();
    }

    /** @return array<string, int> waiting pieces per switch; a switch with none is not in the list */
    public function counts(): array
    {
        $counts = [];
        /** @var object{feature_key: string, n: int|string} $row */
        foreach (DB::table('parked_module_work')->whereNull('released_at')->groupBy('feature_key')->selectRaw('feature_key, count(*) AS n')->get() as $row) {
            $counts[$row->feature_key] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * Takes the oldest waiting pieces out of the wait, under a lock, so that two releases
     * never hand out the same one. A piece that was taken and not handed out (the worker died
     * in between) is taken again after five minutes: everything here is safe to run twice.
     *
     * @return list<array{id: string, work_class: class-string, event_id: string, reference: array<string, mixed>}>
     */
    public function takeOldest(string $featureKey, int $limit): array
    {
        return DB::transaction(function () use ($featureKey, $limit): array {
            /** @var list<object{id: string, work_class: class-string, event_id: string, reference: string}> $rows */
            $rows = DB::table('parked_module_work')->where('feature_key', $featureKey)->whereNull('handed_out_at')
                ->where(static fn (Builder $q): Builder => $q->whereNull('released_at')->orWhere('released_at', '<', DB::raw("clock_timestamp() - interval '5 minutes'")))
                ->orderBy('id')->limit($limit)->lockForUpdate()->get(['id', 'work_class', 'event_id', 'reference'])->all();
            if ($rows === []) {
                return [];
            }
            DB::table('parked_module_work')->whereIn('id', array_column($rows, 'id'))->update(['released_at' => DB::raw('clock_timestamp()')]);

            return array_map(static function (object $row): array {
                /** @var array<string, mixed> $reference */
                $reference = json_decode($row->reference, true, 64, JSON_THROW_ON_ERROR);

                return ['id' => $row->id, 'work_class' => $row->work_class, 'event_id' => $row->event_id, 'reference' => $reference];
            }, $rows);
        });
    }

    /** Rows that only say "this was let through", a month later: nothing asks about them any more. What waits cannot be removed (BR-04). */
    public function forgetHandedOut(): int
    {
        return DB::table('parked_module_work')->whereRaw("handed_out_at < clock_timestamp() - interval '30 days'")->delete();
    }

    /** The work is in its queue: what it said is not kept here any longer. */
    public function handedOut(string $id): void
    {
        DB::table('parked_module_work')->where('id', $id)->update(['handed_out_at' => DB::raw('clock_timestamp()'), 'reference' => '{}']);
    }
}
