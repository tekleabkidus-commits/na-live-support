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

    /** @var list<array{id: string, calendar: string, from: int, department: ?string, company: bool, active: bool, snapshot: CalendarSnapshot}>|null */
    private ?array $calendars = null;

    /** @var array{queues: array<string, true>, tickets: array<string, true>}|null */
    private ?array $rg = null;

    public function __construct(private readonly TenantContext $context, private readonly SlaClock $clock) {}

    public function forget(): void
    {
        $this->teams = $this->queueDepartments = [];
        $this->calendars = null;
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

    /**
     * Which calendar a department had changes too: one that gets its own today keeps the company's hours for yesterday.
     *
     * @return array{id: string, snapshot: CalendarSnapshot}|null
     */
    private function calendarAt(?string $departmentId, int $atUs): ?array
    {
        $inForce = [];
        foreach ($this->calendars ??= $this->calendarVersions() as $version) {
            if ($version['from'] <= $atUs) {
                $inForce[$version['calendar']] = $version;
            }
        }
        $company = null;
        foreach ($inForce as $version) {
            if ($version['active'] && $departmentId !== null && $version['department'] === $departmentId) {
                return $version;
            }
            $company ??= $version['active'] && $version['company'] ? $version : null;
        }

        return $company; // none: no opening hours were set yet, and every hour counted
    }

    /** @return list<array{id: string, calendar: string, from: int, department: ?string, company: bool, active: bool, snapshot: CalendarSnapshot}> what Witness wrote down, oldest first */
    private function calendarVersions(): array
    {
        $out = [];
        /** @var object{id: string, calendar_id: string, snapshot: string, f: int|string} $row */
        foreach (DB::select('SELECT id, calendar_id, snapshot, '.self::us('began_at').' AS f FROM report_calendars WHERE tenant_id = ? ORDER BY began_at, id', [$this->context->tenantId()]) as $row) {
            /** @var array{timezone: string, weekdays: array<int|string, list<array{open: string, close: string}>>, holidays?: list<array{date: string, recurring: bool}>, serves?: array<string, mixed>} $snapshot */
            $snapshot = json_decode($row->snapshot, true, 16, JSON_THROW_ON_ERROR);
            $serves = $snapshot['serves'] ?? [];
            $out[] = ['id' => $row->id, 'calendar' => $row->calendar_id, 'from' => (int) $row->f, 'department' => Cast::str($serves['department'] ?? null), 'company' => ($serves['company'] ?? false) === true,
                'active' => ($serves['active'] ?? false) === true, 'snapshot' => CalendarSnapshot::fromArray($snapshot)];
        }

        return $out;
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
