<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use Illuminate\Support\Facades\DB;

/**
 * What the seal column says about a day (Doc 17 FR-13, FS-02): sealed, pending, or mismatch.
 * "Sealed" is never said of a day that is not, and a mismatch stays until a later check of the
 * same day found it good.
 *
 * @phpstan-type DayState array{day: string, state: 'sealed'|'pending'|'mismatch', entries: int|null, sealed_at: string|null, retroactive: bool, removed: int, anchored: bool|null, position: int|null, kind: string|null}
 */
final class SealStates
{
    /**
     * @param  list<string>  $days
     * @return array<string, DayState>
     */
    public function of(array $days): array
    {
        if ($days === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($days), '?'));
        /** @var list<object{day: string, entry_count: int, sealed_at: string, retroactive: bool, expired_count: int|null, anchor: string|null}> $seals */
        $seals = DB::select("
            SELECT s.day::text, s.entry_count, to_char(s.sealed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS sealed_at, s.retroactive, s.expired_count,
                   (SELECT x.status FROM audit_anchors x WHERE x.tenant_id = s.tenant_id AND x.day = s.day ORDER BY x.status LIMIT 1) AS anchor
            FROM audit_day_seals s WHERE s.day IN ({$marks})", $days);
        $breaks = array_column($this->openBreaks(), null, 'day');

        $states = [];
        foreach ($days as $day) {
            $states[$day] = ['day' => $day, 'state' => 'pending', 'entries' => null, 'sealed_at' => null, 'retroactive' => false, 'removed' => 0, 'anchored' => null, 'position' => null, 'kind' => null];
        }
        foreach ($seals as $seal) {
            $states[$seal->day] = [
                'state' => 'sealed', 'entries' => $seal->entry_count, 'sealed_at' => $seal->sealed_at, 'retroactive' => $seal->retroactive,
                'removed' => $seal->expired_count ?? 0, 'anchored' => $seal->anchor === null ? null : $seal->anchor === 'anchored',
            ] + $states[$seal->day];
        }
        foreach (array_intersect_key($breaks, $states) as $day => $break) {
            $states[$day] = ['state' => 'mismatch', 'position' => $break['position'], 'kind' => $break['kind']] + $states[$day];
        }

        return $states;
    }

    /** @return list<array{day: string, position: int|null, kind: string, found_at: string}> newest first */
    public function openBreaks(): array
    {
        /** @var list<object{day: string, position: int|null, kind: string, found_at: string}> $rows */
        $rows = DB::select("
            SELECT DISTINCT ON (b.day) b.day, (b.break->>'position')::int AS position, b.break->>'kind' AS kind, to_char(v.checked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS found_at
            FROM audit_verifications v CROSS JOIN LATERAL jsonb_each(v.report->'breaks') AS b (day, break)
            WHERE v.status = 'mismatch' AND NOT EXISTS (
                SELECT 1 FROM audit_verifications later WHERE later.tenant_id = v.tenant_id AND later.checked_at > v.checked_at AND later.report->'days'->>b.day = 'ok')
            ORDER BY b.day DESC, v.checked_at DESC LIMIT 50");

        return array_map(static fn (object $r): array => ['day' => $r->day, 'position' => $r->position, 'kind' => $r->kind, 'found_at' => $r->found_at], $rows);
    }
}
