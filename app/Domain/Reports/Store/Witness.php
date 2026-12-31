<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Hours\CalendarWriter;
use App\Domain\Reports\Support\Cast;
use App\Domain\Routing\Estimator\Estimator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Writes down what nobody else keeps and a later calculation needs: the calendar as it was, and the wait that was shown. */
final class Witness
{
    public function __construct(private readonly TenantContext $context, private readonly CalendarWriter $calendars, private readonly Estimator $estimator) {}

    /** The calendar as it is from this instant on (EC-09). The first version of one that exists counts from its beginning. */
    public function calendar(string $calendarId, ?int $atUs): void
    {
        $name = Cast::str(DB::table('business_calendars')->where('id', $calendarId)->value('name'));
        $snapshot = $name === null ? null : $this->calendars->snapshot($calendarId);
        if ($name === null || $snapshot === null) {
            return;
        }
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        /** @var object{same: bool}|null $last */
        $last = DB::selectOne('SELECT snapshot = ?::jsonb AS same FROM report_calendars WHERE tenant_id = ? AND calendar_id = ? ORDER BY began_at DESC, id DESC LIMIT 1', [$json, $this->context->tenantId(), $calendarId]);
        if ($last !== null && $last->same) {
            return;
        }
        DB::insert('INSERT INTO report_calendars (id, tenant_id, calendar_id, name, snapshot, began_at)
             SELECT ?, ?, b.id, b.name, ?::jsonb, '.($last === null ? 'b.created_at' : "'epoch'::timestamptz + ?::bigint * interval '1 microsecond'").' FROM business_calendars b WHERE b.id = ?',
            [(string) Str::uuid7(), $this->context->tenantId(), $json, ...($last === null ? [] : [$atUs]), $calendarId]);
    }

    /** What a customer who joins a queue is told (Doc 11 FR-12), so that the report can say whether it held (FR-02 Live Chat). */
    public function wait(string $ticketId, string $queueId, int $atUs): void
    {
        $band = $this->estimator->forTicket($queueId, $ticketId)['band'];
        DB::insert("INSERT INTO report_wait_estimates (id, tenant_id, ticket_id, queue_id, band, shown_at)
             VALUES (?, ?, ?, ?, ?, 'epoch'::timestamptz + ?::bigint * interval '1 microsecond') ON CONFLICT DO NOTHING", [(string) Str::uuid7(), $this->context->tenantId(), $ticketId, $queueId, $band, $atUs]);
    }
}
