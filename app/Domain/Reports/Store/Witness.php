<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Hours\CalendarWriter;
use App\Domain\Routing\Estimator\Estimator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Writes down what nobody else keeps and a later calculation needs: the calendar as it was, and the wait that was shown. */
final class Witness
{
    public function __construct(private readonly TenantContext $context, private readonly CalendarWriter $calendars, private readonly Estimator $estimator) {}

    /** The calendar as it is from this instant on, and for whom it counts (EC-09). The first version of one that exists counts from its beginning. */
    public function calendar(string $calendarId, ?int $atUs): void
    {
        /** @var object{department_id: ?string, is_tenant_default: bool, active: bool}|null $calendar */
        $calendar = DB::table('business_calendars')->where('id', $calendarId)->first(['department_id', 'is_tenant_default', 'active']);
        if ($calendar === null) {
            return;
        }
        $serves = ['department' => $calendar->department_id, 'company' => $calendar->is_tenant_default, 'active' => $calendar->active];
        $json = json_encode($this->calendars->snapshot($calendarId) + ['serves' => $serves], JSON_THROW_ON_ERROR);
        /** @var object{same: bool}|null $last */
        $last = DB::selectOne('SELECT snapshot = ?::jsonb AS same FROM report_calendars WHERE tenant_id = ? AND calendar_id = ? ORDER BY began_at DESC, id DESC LIMIT 1', [$json, $this->context->tenantId(), $calendarId]);
        if ($last !== null && $last->same) {
            return;
        }
        DB::insert('INSERT INTO report_calendars (id, tenant_id, calendar_id, name, snapshot, began_at)
             SELECT ?, ?, b.id, b.name, ?::jsonb, '.($last === null ? 'b.created_at' : "coalesce('epoch'::timestamptz + ?::bigint * interval '1 microsecond', clock_timestamp())").' FROM business_calendars b WHERE b.id = ?',
            [(string) Str::uuid7(), $this->context->tenantId(), $json, ...($last === null ? [] : [$atUs]), $calendarId]);
    }

    /** What a customer who joins a queue is told (Doc 11 FR-12), so that the report can say whether it held (FR-02 Live Chat). */
    public function waitShown(string $ticketId, string $queueId, int $atUs): void
    {
        $band = $this->estimator->forTicket($queueId, $ticketId)['band'];
        DB::insert("INSERT INTO report_wait_estimates (id, tenant_id, ticket_id, queue_id, band, shown_at)
             VALUES (?, ?, ?, ?, ?, 'epoch'::timestamptz + ?::bigint * interval '1 microsecond') ON CONFLICT DO NOTHING", [(string) Str::uuid7(), $this->context->tenantId(), $ticketId, $queueId, $band, $atUs]);
    }
}
