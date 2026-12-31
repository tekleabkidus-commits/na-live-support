<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Org\Membership\EffectiveMembers;
use App\Domain\Reports\Support\Cast;
use App\Support\Cache\TenantCache;

/**
 * Who belongs to which queue, by the one rule of Doc 11 FR-04 (EffectiveMembers). That rule asks for each member's rights,
 * so its answer is kept for a minute and thrown away the moment a membership or a right changes (FloorPoke::MEMBERS).
 * A temporary membership ends by its own time, never by the cache.
 */
final class FloorMembers
{
    private const KEY = 'reports:live:members';

    private const TTL_SECONDS = 60;

    public function __construct(private readonly EffectiveMembers $members, private readonly TenantCache $cache) {}

    /**
     * @param  list<string>  $queueIds
     * @param  bool  $cached  false when Redis is away
     * @return array<string, list<array{id: string, via: string, until_us: ?int}>> by queue; members who cannot see the queue's department are left out, as routing leaves them out
     */
    public function byQueue(array $queueIds, int $nowUs, bool $cached = true): array
    {
        $kept = $cached ? $this->cache->get(self::KEY) : null;
        $kept = is_array($kept) ? $kept : [];
        if (array_diff($queueIds, array_keys($kept)) !== []) {
            $kept = [];
            foreach ($queueIds as $queueId) {
                $kept[$queueId] = $this->read($queueId);
            }
            if ($cached) {
                $this->cache->put(self::KEY, $kept, self::TTL_SECONDS, 'queue.membership_changed');
            }
        }
        $out = [];
        foreach ($queueIds as $queueId) {
            $out[$queueId] = [];
            foreach (is_array($kept[$queueId] ?? null) ? $kept[$queueId] : [] as $member) {
                $member = Cast::map($member);
                $until = isset($member['until_us']) ? Cast::int($member['until_us']) : null;
                if ($until === null || $until > $nowUs) {
                    $out[$queueId][] = ['id' => Cast::str($member['id'] ?? null) ?? '', 'via' => Cast::str($member['via'] ?? null) ?? 'direct', 'until_us' => $until];
                }
            }
        }

        return $out;
    }

    public static function forget(TenantCache $cache): void
    {
        $cache->forget(self::KEY);
    }

    /** @return list<array{id: string, via: string, until_us: ?int}> */
    private function read(string $queueId): array
    {
        $out = [];
        foreach ($this->members->members($queueId) as $member) {
            if (! $member['config_error']) {
                $out[] = ['id' => $member['user_id'], 'via' => $member['via'], 'until_us' => $member['expires_at'] === null ? null : (int) (new \DateTimeImmutable($member['expires_at']))->format('Uu')];
            }
        }

        return $out;
    }
}
