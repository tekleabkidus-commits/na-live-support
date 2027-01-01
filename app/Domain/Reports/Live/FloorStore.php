<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Support\Cache\TenantCache;
use Throwable;

/**
 * One picture of the floor per company, shared by everybody who looks (R-03: no query per viewer). It is read again from
 * the truth when something changed, at most once a second, and when it is older than eight seconds although nothing was
 * heard: that is the truth-sync of T-03. Whoever asks in between gets the last picture with its age, and is told that a
 * newer one is coming.
 *
 * Without Redis the truth is read directly and the answer says so (FS-03, B5-K05).
 *
 * @phpstan-import-type Picture from FloorTruth
 *
 * @phpstan-type Floor array{picture: Picture, version: int, behind: bool, degraded: bool}
 */
final class FloorStore
{
    /** A picture older than this is read again even if nothing was heard: a dimmed tile starts at ten seconds. */
    public const QUIET_SECONDS = 8;

    private const PICTURE = 'reports:live:floor';

    private const VERSION = 'reports:live:version';

    private const LIMITER = 'reports:live:reading';

    private const WATCHED = 'reports:live:watched';

    private const TTL_SECONDS = 60;

    private const DAY = 86_400;

    public function __construct(private readonly TenantCache $cache, private readonly FloorTruth $truth, private readonly ReportClock $clock) {}

    /** @return Floor */
    public function read(): array
    {
        try {
            $this->cache->put(self::WATCHED, 1, self::TTL_SECONDS, 'nobody looked at the floor for a minute');
            $kept = $this->kept();
            // asked before the truth is read: whatever changes meanwhile makes this picture an old one
            $version = $this->version();
            if ($kept !== null && $kept['version'] === $version && $this->clock->nowUs() - $kept['picture']['read_us'] < self::QUIET_SECONDS * 1_000_000) {
                return $kept + ['behind' => false, 'degraded' => false];
            }
            if (! $this->firstThisSecond(self::LIMITER)) {
                $kept ??= $this->waitForTheOther();
                if ($kept !== null) {
                    return $kept + ['behind' => $kept['version'] !== $version, 'degraded' => false];
                }
            }
            $picture = $this->truth->read();
            if ($picture['failed'] === []) { // a picture with a hole in it is shown once, never kept
                $this->cache->put(self::PICTURE, ['picture' => $picture, 'version' => $version], self::TTL_SECONDS, 'any event of FloorPoke');
            }

            return ['picture' => $picture, 'version' => $version, 'behind' => false, 'degraded' => false];
        } catch (Throwable $e) {
            report($e);

            return ['picture' => $this->truth->read(presence: false), 'version' => 0, 'behind' => false, 'degraded' => true];
        }
    }

    public function version(): int
    {
        return Cast::int($this->cache->get(self::VERSION));
    }

    /** Something on the floor changed. @return int the new version */
    public function bump(): int
    {
        return $this->cache->increment(self::VERSION, 1, self::DAY, 'the count starts again after a day; screens compare for "different", not for "more"');
    }

    /** Did anybody look within the last minute? Without a reader nothing is announced. */
    public function watched(): bool
    {
        return $this->cache->get(self::WATCHED) !== null;
    }

    /** True for one caller per second of the database clock. The second is part of the key, so no mark can outlive its time. */
    public function firstThisSecond(string $what): bool
    {
        return $this->cache->increment($what.':'.intdiv($this->clock->nowUs(), 1_000_000), 1, 5, 'the second is over') === 1;
    }

    /** @return array{picture: Picture, version: int}|null */
    private function kept(): ?array
    {
        /** @var array{picture: Picture, version: int}|null $kept */
        $kept = $this->cache->get(self::PICTURE);

        return is_array($kept) ? $kept : null;
    }

    /** @return array{picture: Picture, version: int}|null the first picture of the day is being read by somebody else at this moment */
    private function waitForTheOther(): ?array
    {
        for ($i = 0; $i < 20; $i++) {
            usleep(50_000);
            if (($kept = $this->kept()) !== null) {
                return $kept;
            }
        }

        return null;
    }
}
