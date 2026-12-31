<?php

declare(strict_types=1);

namespace App\Domain\Audit\Chain;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one writer of a company's audit chain (Doc 17 FR-12, T-03, T-04; ADR 0071).
 *
 * One run works for one company under an advisory lock, so the order is the writer's order
 * (EC-01) and companies do not wait for each other. Links and the removal from the waiting list
 * are one transaction: a run that is killed leaves the rest waiting, and the next run goes on
 * exactly there (NFR-05, FS-01).
 *
 * A day is sealed when it is over in UTC and nothing of it waits any more. Every day gets a seal,
 * also one without entries (EC-02). An entry whose transaction ended after its day was sealed is
 * linked into the first open day.
 */
final class AuditChain
{
    private const LOCKS = 0x61756463; // "audc"

    public function __construct(private readonly EventPublisher $events, private readonly MismatchAlarm $alarm) {}

    /**
     * Link everything that waits, then seal every closed day.
     *
     * @return array{linked: int, sealed: int, busy: bool}
     */
    public function advance(string $tenantId, ?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now('UTC'))->utc()->startOfDay();

        $lost = [];
        $done = PlatformConnection::run(PlatformActor::AuditChain, 'link and seal the audit log', function () use ($tenantId, $today, &$lost): array {
            $linked = 0;
            $first = true;
            do {
                $step = $this->step($tenantId, $first, $lost);
                $first = false;
                if ($step === null) {
                    return ['linked' => $linked, 'sealed' => 0, 'busy' => true];
                }
                $linked += $step;
            } while ($step > 0);

            $sealed = $this->seal($tenantId, $today);

            return ['linked' => $linked, 'sealed' => $sealed ?? 0, 'busy' => $sealed === null];
        });
        $this->alarm->raiseForLost($tenantId, $lost);

        return $done;
    }

    /**
     * Link one batch; null when another run has the lane.
     *
     * @param  list<array{day: string, audit_id: string}>  $lost
     */
    private function step(string $tenantId, bool $first, array &$lost): ?int
    {
        return $this->alone($tenantId, function (Connection $db) use ($tenantId, $first, &$lost): int {
            $lastSealed = $db->scalar('SELECT max(day)::text FROM audit_day_seals WHERE tenant_id = ?', [$tenantId]);
            if ($lastSealed === null && $first) { // it compares the whole log, so once a run
                $this->adopt($db, $tenantId);
            }

            /** @var list<object{seq: int, audit_id: string, adopted: bool, id: string|null, at: string|null, utc_day: string, action_key: string, visibility: string, correlation_id: string|null, fresh: bool}> $waiting */
            $waiting = $db->select('
                SELECT p.seq, p.audit_id, p.adopted, (p.occurred_at AT TIME ZONE \'UTC\')::date::text AS utc_day,
                       p.occurred_at::text AS at, '.Canonicalizer::COLUMNS.'
                FROM audit_chain_pending p
                LEFT JOIN audit_log a ON a.id = p.audit_id AND a.occurred_at = p.occurred_at AND a.tenant_id = p.tenant_id
                WHERE p.tenant_id = ? ORDER BY p.seq LIMIT ?', [$tenantId, config()->integer('audit.chain.batch')]);
            if ($waiting === []) {
                return 0;
            }

            $links = [];
            $days = [];
            foreach ($waiting as $entry) {
                $day = is_string($lastSealed) && $entry->utc_day <= $lastSealed
                    ? CarbonImmutable::parse($lastSealed, 'UTC')->addDay()->toDateString()
                    : $entry->utc_day;
                $days[$day] ??= $this->dayState($db, $tenantId, $day);
                $state = &$days[$day];

                if ($entry->id === null) {
                    // Gone before it was linked. Its place in the chain stays, with nothing behind
                    // it: from now on every check of this day says that an entry is missing.
                    $lost[] = ['day' => $day, 'audit_id' => $entry->audit_id];
                }
                $entryHash = $entry->id === null ? hash('sha256', 'lost|'.$entry->audit_id) : Canonicalizer::entryHash($entry, $state['version']);
                $state['hash'] = Canonicalizer::link($state['hash'], $entryHash);
                $nextEntryHash = null;
                if ($state['next'] !== null) {
                    $nextEntryHash = $entry->id === null ? $entryHash : Canonicalizer::entryHash($entry, $state['next']);
                    $state['next_hash'] = Canonicalizer::link((string) $state['next_hash'], $nextEntryHash);
                }
                $state['position']++;
                $links[] = [
                    'tenant_id' => $tenantId, 'chain_day' => $day, 'position' => $state['position'], 'audit_id' => $entry->audit_id, 'occurred_at' => $entry->at,
                    'canon_version' => $state['version'], 'entry_hash' => $entryHash, 'chain_hash' => $state['hash'],
                    'next_version' => $state['next'], 'next_entry_hash' => $nextEntryHash, 'next_chain_hash' => $state['next_hash'],
                ];
                unset($state);
            }

            $db->table('audit_chain')->insert($links);
            $this->feed($db, $tenantId, $waiting);
            $db->table('audit_chain_pending')->where('tenant_id', $tenantId)->whereIn('seq', array_column($waiting, 'seq'))->delete();

            return count($waiting);
        });
    }

    /**
     * FR-05: high entries go to the security feed, from here and not from the action, so that a
     * feed that is away can never hold up a write (EC-11).
     *
     * @param  list<object{audit_id: string, adopted: bool, id: string|null, action_key: string, visibility: string, correlation_id: string|null}>  $entries
     */
    private function feed(Connection $db, string $tenantId, array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->visibility === 'high' && ! $entry->adopted && $entry->id !== null) {
                $this->events->publishOn($db, $tenantId, 'audit.high_visibility_recorded', [
                    'tenant_id' => $tenantId, 'audit_id' => $entry->audit_id, 'action_key' => $entry->action_key,
                ], $entry->correlation_id);
            }
        }
    }

    /** Seal every closed day; null when another run has the lane. */
    private function seal(string $tenantId, CarbonImmutable $today): ?int
    {
        return $this->alone($tenantId, function (Connection $db) use ($tenantId, $today): int {
            /** @var object{day: string, seal_hash: string}|null $last */
            $last = $db->selectOne('SELECT day::text, seal_hash FROM audit_day_seals WHERE tenant_id = ? ORDER BY day DESC LIMIT 1', [$tenantId]);
            $first = $last === null
                ? $db->scalar("SELECT least((SELECT min(chain_day) FROM audit_chain WHERE tenant_id = t.id), (t.created_at AT TIME ZONE 'UTC')::date)::text FROM tenants t WHERE t.id = ?", [$tenantId])
                : CarbonImmutable::parse($last->day, 'UTC')->addDay()->toDateString();
            if (! is_string($first)) {
                return 0;
            }
            $waits = $db->scalar("SELECT min((occurred_at AT TIME ZONE 'UTC')::date)::text FROM audit_chain_pending WHERE tenant_id = ?", [$tenantId]);

            $previous = $last?->seal_hash;
            $sealed = 0;
            for ($day = CarbonImmutable::parse($first, 'UTC'); $day->lessThan($today) && ($waits === null || $day->toDateString() < $waits); $day = $day->addDay()) {
                $state = $this->dayState($db, $tenantId, $day->toDateString());
                $seal = [
                    'tenant_id' => $tenantId, 'day' => $day->toDateString(), 'entry_count' => $state['position'],
                    'final_hash' => $state['hash'], 'canon_version' => $state['version'],
                    'next_version' => $state['next'], 'next_final_hash' => $state['next_hash'], 'prev_seal_hash' => $previous,
                ];
                $previous = self::sealHash($seal);
                $db->table('audit_day_seals')->insert($seal + [
                    'id' => (string) Str::uuid7(), 'seal_hash' => $previous,
                    // The first run seals the days before it: they were linked afterwards.
                    'retroactive' => $last === null && $day->lessThan($today->subDay()),
                ]);
                if (is_string($driver = config('audit.anchor.driver')) && $driver !== '') {
                    $db->table('audit_anchors')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'day' => $day->toDateString(), 'driver' => $driver, 'seal_hash' => $previous]);
                }
                $sealed++;
            }

            return $sealed;
        });
    }

    /** @param array{tenant_id: string, day: string, entry_count: int, final_hash: string, canon_version: int, next_version: int|null, next_final_hash: string|null, prev_seal_hash: string|null} $seal */
    public static function sealHash(array $seal): string
    {
        return hash('sha256', implode("\n", ['audit-seal', $seal['tenant_id'], $seal['day'], $seal['entry_count'], $seal['canon_version'],
            $seal['final_hash'], $seal['next_version'] ?? '-', $seal['next_final_hash'] ?? '-', $seal['prev_seal_hash'] ?? '-']));
    }

    /** Entries from before the chain began join the waiting list once, oldest first (D-4). */
    private function adopt(Connection $db, string $tenantId): void
    {
        $db->insert('
            INSERT INTO audit_chain_pending (tenant_id, audit_id, occurred_at, adopted)
            SELECT a.tenant_id, a.id, a.occurred_at, true FROM audit_log a
            WHERE a.tenant_id = ?
              AND NOT EXISTS (SELECT 1 FROM audit_chain c WHERE c.tenant_id = a.tenant_id AND c.audit_id = a.id)
              AND NOT EXISTS (SELECT 1 FROM audit_chain_pending p WHERE p.tenant_id = a.tenant_id AND p.audit_id = a.id)
            ORDER BY a.occurred_at, a.id', [$tenantId]);
    }

    /**
     * Where a day stands. A day keeps the canonical forms of its first link (EC-07).
     *
     * @return array{position: int, hash: string, version: int, next: int|null, next_hash: string|null}
     */
    private function dayState(Connection $db, string $tenantId, string $day): array
    {
        /** @var object{position: int, chain_hash: string, canon_version: int, next_version: int|null, next_chain_hash: string|null}|null $last */
        $last = $db->selectOne('SELECT position, chain_hash, canon_version, next_version, next_chain_hash FROM audit_chain WHERE tenant_id = ? AND chain_day = ? ORDER BY position DESC LIMIT 1', [$tenantId, $day]);
        if ($last !== null) {
            return ['position' => $last->position, 'hash' => $last->chain_hash, 'version' => $last->canon_version, 'next' => $last->next_version, 'next_hash' => $last->next_chain_hash];
        }
        $version = config()->integer('audit.chain.version');
        $next = config('audit.chain.next');
        $next = is_int($next) ? $next : null;

        return [
            'position' => 0, 'hash' => Canonicalizer::dayStart($tenantId, $day, $version), 'version' => $version,
            'next' => $next, 'next_hash' => $next === null ? null : Canonicalizer::dayStart($tenantId, $day, $next),
        ];
    }

    /**
     * @template T
     *
     * @param  callable(Connection): T  $work
     * @return T|null null when another run works for this company
     */
    private function alone(string $tenantId, callable $work): mixed
    {
        $db = DB::connection(PlatformConnection::NAME);

        return $db->transaction(static fn (): mixed => $db->scalar('SELECT pg_try_advisory_xact_lock(?, hashtext(?))', [self::LOCKS, $tenantId]) === true ? $work($db) : null);
    }
}
