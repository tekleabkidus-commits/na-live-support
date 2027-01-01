<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Events\Conversations\RealtimePush;
use App\Jobs\Reports\AnnounceFloor;
use App\Support\Cache\TenantCache;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Something on the floor changed" (T-03, NFR-02). Called from the event consumer for every event of EVENTS; it costs two
 * or three Redis calls and never throws, because no event may fail for the sake of a screen.
 *
 * What goes out on `tenant.{id}.supervisor` is a version number and nothing else (P15-16, SEC-05): each screen then asks
 * for the part its reader may see. At most one announcement a second goes out; the change that came last is never lost,
 * one short job tells it.
 */
final class FloorPoke
{
    public const EVENT = 'floor.changed';

    /** The events that change something a supervisor sees. */
    public const EVENTS = [
        'ticket.created', 'ticket.assigned', 'ticket.waiting', 'ticket.routed', 'ticket.status_changed', 'ticket.transferred', 'ticket.assignee_deactivated',
        'ticket.resolved', 'ticket.reopened', 'ticket.closed', 'ticket.merged', 'ticket.unmerged', 'ticket.spam_marked', 'ticket.spam_unmarked',
        'agent.status_changed', 'message.queued', 'csat.received', 'rescue.flagged', 'routing.starvation_boosted', 'routing.no_skill_match',
        'sla.stage.changed', 'sla.warned', 'sla.breached', 'telegram.window.closing', 'telegram.window.expired', 'telegram.window.reopened',
        'telegram.connection.active', 'telegram.connection.paused', 'telegram.connection.revoked', 'channel.health.changed',
        'ai.anomaly.detected', 'sms.gateway.health_changed', ...self::MEMBERS,
    ];

    /** Of these, the ones after which the list of queue members is read again. */
    public const MEMBERS = [
        'queue.membership_changed', 'queue.temporary_grant.created', 'queue.temporary_grant.expired',
        'org.department.created', 'org.department.updated', 'org.department.deleted', 'org.team.created', 'org.team.updated', 'org.team.deleted',
        'org.queue.created', 'org.queue.updated', 'org.queue.deleted',
        'rbac.role.updated', 'rbac.user.role_changed', 'rbac.override.added', 'rbac.override.removed', 'rbac.override.expired', 'tenant.setting_changed',
    ];

    private const THROTTLE = 'reports:live:announced';

    private const PLANNED = 'reports:live:announcement-planned';

    /** @param string|null $event the event's name; null = look again in any case */
    public static function changed(?string $event = null): void
    {
        if ($event !== null && ! in_array($event, self::EVENTS, true)) {
            return;
        }
        try {
            $cache = app(TenantCache::class);
            $store = app(FloorStore::class);
            if ($event === null || in_array($event, self::MEMBERS, true)) {
                FloorMembers::forget($cache);
            }
            $version = $store->bump();
            if (! $store->watched()) {
                return;
            }
            if ($store->firstThisSecond(self::THROTTLE)) {
                self::announce($version);
            } elseif ($store->firstThisSecond(self::PLANNED)) {
                AnnounceFloor::dispatch()->delay(1);
            }
        } catch (Throwable $e) {
            Log::warning('the live floor could not be told of a change', ['event' => $event, 'reason' => $e->getMessage(), 'metric' => 'reports.live.poke_failed']);
        }
    }

    /** AnnounceFloor's half: the change that was held back by the one-second rule. */
    public static function announceHeldBack(FloorStore $store): void
    {
        self::announce($store->version());
    }

    private static function announce(int $version): void
    {
        RealtimePush::dispatch(sprintf('tenant.%s.supervisor', app(TenantContext::class)->tenantId()), self::EVENT, ['v' => 1, 'version' => $version]);
    }
}
