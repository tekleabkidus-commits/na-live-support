<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Support\Cast;
use App\Domain\Sla\Clock\CalendarSnapshot;
use App\Domain\Sla\Clock\IntervalSet;
use App\Domain\Sla\Clock\SlaClock;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What was true AT AN INSTANT, for facts that are derived later: the teams a person was in (EC-04), the department a
 * queue belongs to, the business calendar that counted (EC-09). Remembered for one projector run only.
 */
final class EventTime
{
    /** @var array<string, list<array{team: string, from: int, until: ?int}>> */
    private array $teams = [];

    /** @var array<string, ?string> */
    private array $queueDepartments = [];

    /** @var array<string, list<array{id: string, from: int, snapshot: CalendarSnapshot}>> */
    private array $calendars = [];

    /** @var array{queues: array<string, true>, tickets: array<string, true>}|null */
    private ?array $rg = null;

    /** @var array<string, ?string>|null department id ('' = the company) → calendar id */
    private ?array $calendarOf = null;

    public function __construct(private readonly TenantContext $context, private readonly SlaClock $clock) {}

    public function forget(): void
    {
        $this->teams = $this->queueDepartments = $this->calendars = [];
        $this->calendarOf = null;
        $this->rg = null;
    }

    /**
     * Is this a queue for responsible-gaming cases, or was it one (Doc 08 BR-03, P15-14)? A queue that was replaced or
     * deleted loses its mark, and its old cases must not come to light by that; the audit log still knows.
     */
    public function rgQueue(?string $queueId): bool
    {
        return $queueId !== null && isset($this->rg()['queues'][$queueId]);
    }

    /** A case that had no such queue to go to (routing wrote that down). */
    public function rgTicket(string $ticketId): bool
    {
        return isset($this->rg()['tickets'][$ticketId]);
    }

    /** @return array{queues: array<string, true>, tickets: array<string, true>} */
    private function rg(): array
    {
        if ($this->rg === null) {
            $tenant = $this->context->tenantId();
            $queues = DB::select("SELECT id::text AS id FROM queues WHERE tenant_id = ? AND is_rg
                UNION SELECT payload->>'rg_queue_id' FROM audit_log WHERE tenant_id = ? AND action_key = 'routing.rg_routed'
                UNION SELECT entity_id::text FROM audit_log WHERE tenant_id = ? AND action_key = 'org.queue.updated' AND jsonb_exists(payload->'changed', 'is_rg')", [$tenant, $tenant, $tenant]);
            $tickets = DB::select("SELECT DISTINCT entity_id::text AS id FROM audit_log WHERE tenant_id = ? AND action_key = 'routing.rg_queue_missing'", [$tenant]);
            $this->rg = ['queues' => array_fill_keys(Cast::strings(array_column($queues, 'id')), true), 'tickets' => array_fill_keys(Cast::strings(array_column($tickets, 'id')), true)];
        }

        return $this->rg;
    }

    /** @return list<string> */
    public function teamsOf(?string $userId, int $atUs): array
    {
        if ($userId === null) {
            return [];
        }
        if (! isset($this->teams[$userId])) {
            $this->teams[$userId] = [];
            /** @var list<object{team_id: string, f: int|string, u: int|string|null}> $rows */
            $rows = DB::select('SELECT team_id, '.self::us('began_at').' AS f, '.self::us('ended_at').' AS u FROM report_team_memberships WHERE tenant_id = ? AND user_id = ? ORDER BY began_at', [$this->context->tenantId(), $userId]);
            foreach ($rows as $row) {
                $this->teams[$userId][] = ['team' => $row->team_id, 'from' => (int) $row->f, 'until' => $row->u === null ? null : (int) $row->u];
            }
        }
        $out = [];
        foreach ($this->teams[$userId] as $span) {
            if ($span['from'] <= $atUs && ($span['until'] === null || $span['until'] > $atUs)) {
                $out[] = $span['team'];
            }
        }

        return array_values(array_unique($out));
    }

    public function departmentOfQueue(?string $queueId): ?string
    {
        if ($queueId === null) {
            return null;
        }
        if (! array_key_exists($queueId, $this->queueDepartments)) {
            $this->queueDepartments[$queueId] = Cast::str(DB::table('queues')->where('id', $queueId)->value('department_id'));
        }

        return $this->queueDepartments[$queueId];
    }

    /**
     * The business time between two instants, on the calendar the department (else the company) used when the work began.
     * Null calendar = always open, so both variants are then the same.
     *
     * @return array{seconds: int, calendar: ?string}
     */
    public function businessSeconds(?string $departmentId, int $fromUs, int $untilUs): array
    {
        $version = $this->calendarAt($departmentId, $fromUs);
        $us = $this->clock->elapsedMicroseconds(new IntervalSet([[$fromUs, max($fromUs, $untilUs)]]), $version['snapshot'] ?? null, new IntervalSet([]));

        return ['seconds' => (int) round($us / 1_000_000), 'calendar' => $version['id'] ?? null];
    }

    /** @return array{id: string, from: int, snapshot: CalendarSnapshot}|null */
    private function calendarAt(?string $departmentId, int $atUs): ?array
    {
        if ($this->calendarOf === null) {
            $this->calendarOf = [];
            /** @var list<object{id: string, department_id: ?string, is_tenant_default: bool}> $rows */
            $rows = DB::select('SELECT id, department_id, is_tenant_default FROM business_calendars WHERE tenant_id = ? AND active', [$this->context->tenantId()]);
            foreach ($rows as $row) {
                if ($row->department_id !== null) {
                    $this->calendarOf[$row->department_id] = $row->id;
                }
                if ($row->is_tenant_default) {
                    $this->calendarOf[''] = $row->id;
                }
            }
        }
        $calendarId = $this->calendarOf[$departmentId ?? ''] ?? $this->calendarOf[''] ?? null;
        if ($calendarId === null) {
            return null;
        }
        if (! isset($this->calendars[$calendarId])) {
            $this->calendars[$calendarId] = [];
            /** @var list<object{id: string, snapshot: string, f: int|string}> $rows */
            $rows = DB::select('SELECT id, snapshot, '.self::us('began_at').' AS f FROM report_calendars WHERE tenant_id = ? AND calendar_id = ? ORDER BY began_at', [$this->context->tenantId(), $calendarId]);
            foreach ($rows as $row) {
                /** @var array{timezone: string, weekdays: array<int|string, list<array{open: string, close: string}>>, holidays?: list<array{date: string, recurring: bool}>} $snapshot */
                $snapshot = json_decode($row->snapshot, true, 16, JSON_THROW_ON_ERROR);
                $this->calendars[$calendarId][] = ['id' => $row->id, 'from' => (int) $row->f, 'snapshot' => CalendarSnapshot::fromArray($snapshot)];
            }
        }
        $found = $this->calendars[$calendarId][0] ?? null; // before the first record: the oldest version known
        foreach ($this->calendars[$calendarId] as $version) {
            if ($version['from'] <= $atUs) {
                $found = $version;
            }
        }

        return $found;
    }

    /**
     * A timestamptz column as whole microseconds since 1970.
     *
     * @param  literal-string  $column  @return literal-string
     */
    public static function us(string $column): string
    {
        return "(extract(epoch from {$column}) * 1000000)::bigint";
    }
}
