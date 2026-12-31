<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Laravel\Horizon\Connectors\RedisConnector;

/** Horizon's connector with the queue class changed (ADR 0054). */
final class PatientRedisConnector extends RedisConnector
{
    /** @param  array{queue: string, connection?: string|null, retry_after?: int, block_for?: int|null, after_commit?: bool}  $config */
    #[\Override]
    public function connect(array $config): PatientRedisQueue
    {
        return new PatientRedisQueue(
            $this->redis,
            $config['queue'],
            $config['connection'] ?? $this->connection,
            $config['retry_after'] ?? 60,
            $config['block_for'] ?? null,
            $config['after_commit'] ?? false,
        );
    }
}
