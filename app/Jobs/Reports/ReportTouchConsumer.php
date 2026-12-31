<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\TouchPlan;
use App\Domain\Reports\Store\Witness;
use App\Domain\Reports\Support\Cast;
use App\Jobs\OutboxConsumer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Doc15/Reporting (T-02, ADR 0060): writes down WHICH objects an event touched and lets the projector count them.
 *
 * C-09: naming an object twice is naming it once, and the count is made from the truth, so a repeated, late or
 * re-driven event changes nothing (AC-06).
 */
final class ReportTouchConsumer extends OutboxConsumer
{
    /** @var list<string>|null */
    private static ?array $events = null;

    /** @return list<string> every event that can change a report or the live floor: ConsumerRegistry's rows for this job */
    public static function events(): array
    {
        return self::$events ??= array_values(array_unique([...TouchPlan::events(), ...FloorPoke::EVENTS]));
    }

    protected function queueFamily(): string
    {
        return 'reports';
    }

    public function handle(TenantContext $context, TouchPlan $plan, Witness $witness, Filler $filler): void
    {
        /** @var object{name: string, payload: string, us: int|string}|null $event */
        $event = DB::selectOne('SELECT name, payload, '.EventTime::us('occurred_at').' AS us FROM events WHERE tenant_id = ? AND id = ?', [$context->tenantId(), $this->eventId]);
        if ($event === null) {
            return;
        }
        $payload = Cast::map($event->payload);
        $us = (int) $event->us;

        DB::transaction(function () use ($event, $payload, $us, $plan, $witness, $filler): void {
            if ($event->name === 'hours.calendar.updated' && ($calendar = Cast::str($payload['calendar_id'] ?? null)) !== null) {
                $witness->calendar($calendar, $us);
            }
            if ($event->name === 'ticket.waiting' && ($ticket = Cast::str($payload['ticket_id'] ?? null)) !== null && ($queue = Cast::str($payload['queue'] ?? null)) !== null) {
                $witness->wait($ticket, $queue, $us);
            }
            if ($event->name === 'tenant.setting_changed') {
                if (($payload['key'] ?? null) === 'tenant.display_timezone') {
                    $filler->moveClock(); // every day begins at another instant now
                }

                return;
            }
            $plan->follow($this->eventId, $event->name, $payload, $us);
        });
        ProjectReports::soon();
        FloorPoke::changed($event->name);
    }
}
