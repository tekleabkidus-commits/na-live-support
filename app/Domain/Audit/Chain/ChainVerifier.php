<?php

declare(strict_types=1);

namespace App\Domain\Audit\Chain;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Walks a company's chain again and says where it breaks (Doc 17 FR-12, FR-13, AC-03).
 *
 * It trusts nothing that is stored: every entry is hashed from its columns, every link from the
 * one before it, every seal from its own fields and the seal before it. The first difference is
 * reported with its day and position.
 *
 * A day that is not sealed yet is `pending`, never "ok" (FS-02). A day that retention has emptied
 * keeps its links and seal; the entries that are gone are counted, not reported as a break,
 * because the seal says how many were removed.
 *
 * @phpstan-type DayResult array{day: string, status: string, entries: int, removed: int, final_hash: string|null, seal_hash: string|null, canon_version: int|null, retroactive: bool, break: array{position: int|null, audit_id: string|null, kind: string}|null}
 * @phpstan-type Report array{id: string, tenant_id: string, from: string, to: string, status: string, checked_at: string, days: list<DayResult>, entries_checked: int, anchors: array{driver: string|null, waiting: int, last_anchored_day: string|null}}
 */
final class ChainVerifier
{
    private const CHUNK = 1000;

    /**
     * @param  list<string>|null  $days  only these days of the range (the nightly sample)
     * @return Report
     */
    public function verify(string $tenantId, string $from, string $to, string $trigger, ?array $days = null): array
    {
        return PlatformConnection::run(PlatformActor::AuditChain, 'verify the audit chain', function () use ($tenantId, $from, $to, $trigger, $days): array {
            $db = DB::connection(PlatformConnection::NAME);

            // One picture of all tables: entries that are linked meanwhile are not half seen.
            return $db->transaction(function () use ($db, $tenantId, $from, $to, $trigger, $days): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $list = $days ?? $this->range($from, $to);
                $results = array_map(fn (string $day): array => $this->day($db, $tenantId, $day), $list);
                $broken = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'mismatch'));
                $status = $broken !== [] ? 'mismatch' : (in_array('pending', array_column($results, 'status'), true) ? 'pending' : 'ok');

                /** @var object{waiting: int, last_day: string|null} $anchors */
                $anchors = $db->selectOne("SELECT count(*) FILTER (WHERE status = 'waiting') AS waiting, max(day) FILTER (WHERE status = 'anchored')::text AS last_day FROM audit_anchors WHERE tenant_id = ?", [$tenantId]);
                $driver = config('audit.anchor.driver');
                $report = [
                    'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'from' => $from, 'to' => $to, 'status' => $status,
                    'checked_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString(), 'days' => $results,
                    'entries_checked' => array_sum(array_column($results, 'entries')),
                    'anchors' => ['driver' => is_string($driver) && $driver !== '' ? $driver : null, 'waiting' => $anchors->waiting, 'last_anchored_day' => $anchors->last_day],
                ];
                $first = $broken[0] ?? null;
                $db->table('audit_verifications')->insert([
                    'id' => $report['id'], 'tenant_id' => $tenantId, 'trigger' => $trigger, 'status' => $status, 'day_from' => $from, 'day_to' => $to,
                    'days_checked' => count($results), 'entries_checked' => $report['entries_checked'],
                    'break_day' => $first['day'] ?? null, 'break_position' => $first['break']['position'] ?? null,
                    'break_audit_id' => $first['break']['audit_id'] ?? null, 'break_kind' => $first['break']['kind'] ?? null,
                    'report' => json_encode(['days' => array_column($results, 'status', 'day'), 'breaks' => (object) array_column($broken, 'break', 'day')], JSON_THROW_ON_ERROR),
                ]);

                return $report;
            });
        });
    }

    /** @return DayResult */
    private function day(Connection $db, string $tenantId, string $day): array
    {
        /** @var object{day: string, entry_count: int, final_hash: string, canon_version: int, next_version: int|null, next_final_hash: string|null, prev_seal_hash: string|null, seal_hash: string, retroactive: bool, expired_count: int|null}|null $seal */
        $seal = $db->selectOne('SELECT day::text, entry_count, final_hash, canon_version, next_version, next_final_hash, prev_seal_hash, seal_hash, retroactive, expired_count FROM audit_day_seals WHERE tenant_id = ? AND day = ?', [$tenantId, $day]);
        $result = [
            'day' => $day, 'status' => $seal === null ? 'pending' : 'ok', 'entries' => 0, 'removed' => 0, 'final_hash' => $seal?->final_hash,
            'seal_hash' => $seal?->seal_hash, 'canon_version' => $seal?->canon_version, 'retroactive' => $seal->retroactive ?? false, 'break' => null,
        ];
        $broken = /** @return DayResult */ static function (string $kind, ?int $position = null, ?string $auditId = null) use (&$result): array {
            /** @var DayResult $result */
            return array_merge($result, ['status' => 'mismatch', 'break' => ['position' => $position, 'audit_id' => $auditId, 'kind' => $kind]]);
        };

        $position = 0;
        $hash = $nextHash = null;
        $version = $next = null;
        do {
            /** @var list<object{position: int, audit_id: string, canon_version: int, entry_hash: string, chain_hash: string, next_version: int|null, next_entry_hash: string|null, next_chain_hash: string|null, id: string|null}> $links */
            $links = $db->select('
                SELECT c.position, c.audit_id, c.canon_version, c.entry_hash, c.chain_hash, c.next_version, c.next_entry_hash, c.next_chain_hash, '.Canonicalizer::COLUMNS.'
                FROM audit_chain c
                LEFT JOIN audit_log a ON a.id = c.audit_id AND a.occurred_at = c.occurred_at AND a.tenant_id = c.tenant_id
                WHERE c.tenant_id = ? AND c.chain_day = ? AND c.position > ? ORDER BY c.position LIMIT ?', [$tenantId, $day, $position, self::CHUNK]);

            foreach ($links as $link) {
                $version ??= $link->canon_version;
                $next ??= $link->next_version;
                $hash ??= Canonicalizer::dayStart($tenantId, $day, $version);
                $nextHash ??= $next === null ? null : Canonicalizer::dayStart($tenantId, $day, $next);

                if ($link->position !== $position + 1) {
                    return $broken('link_missing', $position + 1);
                }
                $position = $link->position;
                if ($link->id === null) {
                    $result['removed']++;
                } else {
                    $result['entries']++;
                    if (Canonicalizer::entryHash($link, $version) !== $link->entry_hash
                        || ($next !== null && Canonicalizer::entryHash($link, $next) !== $link->next_entry_hash)) {
                        return $broken('entry_changed', $position, $link->audit_id);
                    }
                }
                $hash = Canonicalizer::link($hash, $link->entry_hash);
                $nextHash = $next === null ? null : Canonicalizer::link((string) $nextHash, (string) $link->next_entry_hash);
                if ($link->canon_version !== $version || $hash !== $link->chain_hash || $nextHash !== $link->next_chain_hash) {
                    return $broken('link_changed', $position, $link->audit_id);
                }
            }
        } while (count($links) === self::CHUNK);

        // Entries may be gone only as far as the retention run said so.
        if ($result['removed'] > ($seal->expired_count ?? 0)) {
            /** @var object{position: int, audit_id: string} $lost */
            $lost = $db->selectOne('SELECT c.position, c.audit_id FROM audit_chain c WHERE c.tenant_id = ? AND c.chain_day = ? AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.id = c.audit_id AND a.occurred_at = c.occurred_at) ORDER BY c.position LIMIT 1', [$tenantId, $day]);

            return $broken('entry_missing', $lost->position, $lost->audit_id);
        }
        $unlinked = $db->scalar("
            SELECT a.id FROM audit_log a
            WHERE a.tenant_id = ? AND a.occurred_at >= ?::date::timestamp AT TIME ZONE 'UTC' AND a.occurred_at < (?::date + 1)::timestamp AT TIME ZONE 'UTC'
              AND NOT EXISTS (SELECT 1 FROM audit_chain c WHERE c.tenant_id = a.tenant_id AND c.audit_id = a.id)
              AND NOT EXISTS (SELECT 1 FROM audit_chain_pending p WHERE p.tenant_id = a.tenant_id AND p.audit_id = a.id)
            LIMIT 1", [$tenantId, $day, $day]);
        if (is_string($unlinked)) {
            return $broken('entry_without_link', null, $unlinked);
        }

        if ($seal !== null) {
            $previous = $db->scalar('SELECT seal_hash FROM audit_day_seals WHERE tenant_id = ? AND day < ? ORDER BY day DESC LIMIT 1', [$tenantId, $day]);
            $expected = AuditChain::sealHash([
                'tenant_id' => $tenantId, 'day' => $day, 'entry_count' => $seal->entry_count, 'final_hash' => $seal->final_hash, 'canon_version' => $seal->canon_version,
                'next_version' => $seal->next_version, 'next_final_hash' => $seal->next_final_hash, 'prev_seal_hash' => $seal->prev_seal_hash,
            ]);
            if ($expected !== $seal->seal_hash || $previous !== $seal->prev_seal_hash) {
                return $broken('seal_changed');
            }
            // A day whose links were dropped by retention as well has only its seal left.
            $linksKept = $position > 0 || $seal->entry_count === 0;
            if ($linksKept && ($seal->entry_count !== $position || $seal->final_hash !== ($hash ?? Canonicalizer::dayStart($tenantId, $day, $seal->canon_version)))
                || ! $linksKept && $seal->expired_count !== $seal->entry_count) {
                return $broken('seal_differs', $position);
            }
            if (! $linksKept) {
                $result['removed'] = $seal->entry_count;
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function range(string $from, string $to): array
    {
        $days = [];
        for ($day = CarbonImmutable::parse($from, 'UTC'); $day->toDateString() <= $to; $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }
}
