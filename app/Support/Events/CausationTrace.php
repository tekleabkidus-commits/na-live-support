<?php

declare(strict_types=1);

namespace App\Support\Events;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

/**
 * C-09 by causation, for work that no domain event caused (a Telegram update, a broadcast chunk).
 *
 * SmsEventConsumer already does this with the consumed event's id: the event it publishes carries
 * that id as `causation_id`, and a redelivery that finds it stops. Work without such an id derives
 * one from what identifies the delivery, so the same delivery always gives the same id.
 *
 * `seen()` is only exact while the caller holds a row lock, in the transaction that publishes.
 */
final class CausationTrace
{
    public static function idFor(string ...$identity): string
    {
        return Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'na-live-support:'.implode(':', $identity))->toRfc4122();
    }

    /** Has this delivery already published $name? Relayed outbox rows may be pruned, so the events log is asked too. */
    public static function seen(string $name, string $causationId): bool
    {
        return DB::table('outbox')->where('causation_id', $causationId)->where('name', $name)->exists()
            || DB::table('events')->where('causation_id', $causationId)->where('name', $name)->exists();
    }
}
