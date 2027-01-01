<?php

declare(strict_types=1);

namespace App\Domain\Audit\Anchors;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Brings waiting seals to the outside anchor (Doc 17 FS-04). A place that is away costs nothing
 * but time: the seal waits, is tried again with growing pauses (at most a day), and the
 * verification report says how many wait.
 */
final class AnchorSeals
{
    public function __construct(private readonly Container $container) {}

    /** @return array{anchored: int, waiting: int} */
    public function run(int $limit = 200): array
    {
        return PlatformConnection::run(PlatformActor::AuditChain, 'anchor the daily seals', function () use ($limit): array {
            $db = DB::connection(PlatformConnection::NAME);
            /** @var list<object{id: string, tenant_id: string, day: string, driver: string, seal_hash: string, attempts: int}> $rows */
            $rows = $db->select("SELECT id, tenant_id, day::text, driver, seal_hash, attempts FROM audit_anchors WHERE status = 'waiting' AND next_attempt_at <= now() ORDER BY day, id LIMIT ?", [$limit]);
            $anchored = $waiting = 0;
            foreach ($rows as $row) {
                try {
                    // The company's id is a random number to anybody outside; no name leaves.
                    $reference = $this->driver($row->driver)->write(['tenant' => $row->tenant_id, 'day' => $row->day, 'seal_hash' => $row->seal_hash]);
                    $db->update("UPDATE audit_anchors SET status = 'anchored', reference = ?, anchored_at = now(), attempts = attempts + 1, last_error = NULL WHERE id = ?", [$reference, $row->id]);
                    $anchored++;
                } catch (Throwable $e) {
                    $waiting++;
                    $db->update('UPDATE audit_anchors SET attempts = attempts + 1, last_error = ?, next_attempt_at = now() + least(interval \'1 day\', interval \'5 minutes\' * power(2, least(attempts, 10))) WHERE id = ?', [$e::class, $row->id]);
                    Log::warning('a daily audit seal could not be anchored outside', ['metric' => 'audit.anchor_failed', 'tenant_id' => $row->tenant_id, 'day' => $row->day, 'exception' => $e::class]);
                }
            }

            return ['anchored' => $anchored, 'waiting' => $waiting];
        });
    }

    private function driver(string $name): AnchorDriver
    {
        return match ($name) {
            'http' => $this->container->make(HttpAnchor::class),
            's3' => $this->container->make(S3ObjectLockAnchor::class),
            default => throw new InvalidArgumentException("Unknown anchor driver {$name}."),
        };
    }
}
