<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Support\Cast;
use App\Domain\Tickets\Metrics\MetricExclusion;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What a supervisor must hear about (FR-10): what happened, from the event history, and what still stands, from the
 * tables. Something that is over is left out or says that it is over; the feed must never send somebody to a fire that is
 * out. Ids only: AlertFeed finds the words and hides what the reader may not see (SEC-05).
 *
 * @phpstan-type Alert array{id: string, kind: string, at_us: int, department: ?string, queue: ?string, ticket: ?string, agent: ?string, rg: bool, data: array<string, mixed>}
 */
final class AlertTruth
{
    public const WINDOW_US = 3_600_000_000;

    private const LIMIT = 60;

    private const OF_TICKETS = ['sla.warned', 'sla.breached'];

    private const OF_WINDOWS = ['telegram.window.closing', 'telegram.window.expired'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly MetricExclusion $exclusion,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * @param  list<array{id: string, department: string, starved: int, oldest_us: ?int, no_match: ?array{language: ?string, waiting: int, since_us: int, holds: bool}, ...}>  $queues
     * @param  list<array{id: string, status: string, since_us: ?int, departments: list<string>, ...}>  $agents
     * @return list<Alert> newest first
     */
    public function read(int $sinceUs, int $nowUs, array $queues, array $agents, int $capMinutes): array
    {
        $alerts = [
            ...$this->targets($sinceUs, $nowUs), ...$this->windows($sinceUs), ...$this->rescues($sinceUs, $agents),
            ...$this->lines($sinceUs, $nowUs), ...$this->gateways($sinceUs, $nowUs), ...$this->anomalies($sinceUs),
        ];
        foreach ($queues as $queue) {
            if ($queue['starved'] > 0 && $queue['oldest_us'] !== null) {
                $alerts[] = self::alert('starved:'.$queue['id'], 'starved', $queue['oldest_us'] + $capMinutes * 60_000_000, $queue['department'], $queue['id'], data: ['count' => $queue['starved'], 'minutes' => $capMinutes]);
            }
            if ($queue['no_match'] !== null) {
                $alerts[] = self::alert('skill:'.$queue['id'].':'.$queue['no_match']['language'], 'no_skill_match', $queue['no_match']['since_us'], $queue['department'], $queue['id'], data: ['language' => $queue['no_match']['language'], 'waiting' => $queue['no_match']['waiting'], 'holds' => $queue['no_match']['holds']]);
            }
        }
        usort($alerts, static fn (array $a, array $b): int => $b['at_us'] <=> $a['at_us'] ?: strcmp($a['id'], $b['id']));

        return array_slice($alerts, 0, self::LIMIT);
    }

    /** @return list<Alert> service targets that are close or missed */
    private function targets(int $sinceUs, int $nowUs): array
    {
        $out = [];
        /** @var object{id: string, name: string, ticket: string, stage: string, us: int|string, department: ?string, queue: ?string, agent: ?string, open: bool, over: bool} $row */
        foreach (DB::select("SELECT e.id, e.name, t.id AS ticket, e.payload->>'stage' AS stage, ".EventTime::us('e.occurred_at').' AS us, coalesce(t.department_id, q.department_id) AS department, t.queue_id AS queue, t.assignee_id AS agent, '
                .FloorTruth::openSql()." AS open,
                NOT EXISTS (SELECT 1 FROM sla_instances i JOIN sla_instance_stages s ON s.instance_id = i.id WHERE i.ticket_id = t.id AND s.stage = e.payload->>'stage' AND s.cleared_at IS NULL) AS over
               FROM events e JOIN tickets t ON t.id = (e.payload->>'ticket_id')::uuid LEFT JOIN queues q ON q.id = t.queue_id
              WHERE e.tenant_id = ? AND e.name = ANY(?::text[]) AND e.occurred_at >= ?::timestamptz AND ".$this->exclusion->includedSql('t.status', 't.conversation_id')."
                AND NOT (e.name = 'sla.warned' AND EXISTS (SELECT 1 FROM events b WHERE b.tenant_id = e.tenant_id AND b.name = 'sla.breached' AND coalesce(b.payload->>'ticket_id', b.payload->>'source_ticket_id') = t.id::text
                                                             AND b.payload->>'stage' = e.payload->>'stage' AND b.occurred_at >= e.occurred_at))
              ORDER BY e.occurred_at DESC, e.id DESC LIMIT ".self::LIMIT, [$this->context->tenantId(), Cast::toPgArray(self::OF_TICKETS), FloorTruth::at($sinceUs)]) as $row) {
            $missed = $row->name === 'sla.breached';
            $over = $row->over || ! $row->open;
            $out[] = self::alert($row->id, $missed ? 'sla_breached' : 'sla_warned', (int) $row->us, $row->department, $row->queue, $row->ticket, $row->agent, ['stage' => $row->stage, 'over' => $over, 'late_seconds' => $missed && ! $over ? intdiv($nowUs - (int) $row->us, 1_000_000) : null]);
        }

        return $out;
    }

    /** @return list<Alert> reply windows that close or closed; one that a new message opened again is gone */
    private function windows(int $sinceUs): array
    {
        $out = [];
        /** @var object{id: string, name: string, us: int|string, conversation: string, channel: string, expires: int|string|null, ticket: string, department: ?string, queue: ?string, agent: ?string} $row */
        foreach (DB::select('SELECT DISTINCT ON (c.id) e.id, e.name, '.EventTime::us('e.occurred_at').' AS us, c.id AS conversation, c.channel, '.EventTime::us('c.reply_window_expires_at').' AS expires,
                t.id AS ticket, coalesce(t.department_id, q.department_id) AS department, t.queue_id AS queue, t.assignee_id AS agent
               FROM events e JOIN conversations c ON c.id = (e.payload->>\'conversation_id\')::uuid
               JOIN tickets t ON t.conversation_id = c.id AND '.FloorTruth::openSql().' AND '.$this->exclusion->includedSql('t.status', 't.conversation_id').'
               LEFT JOIN queues q ON q.id = t.queue_id
              WHERE e.tenant_id = ? AND e.name = ANY(?::text[]) AND e.occurred_at >= ?::timestamptz
                AND NOT EXISTS (SELECT 1 FROM events o WHERE o.tenant_id = e.tenant_id AND o.name = \'telegram.window.reopened\' AND o.occurred_at >= e.occurred_at AND o.payload->>\'conversation_id\' = c.id::text)
              ORDER BY c.id, e.occurred_at DESC, e.id DESC, t.created_at DESC', [$this->context->tenantId(), Cast::toPgArray(self::OF_WINDOWS), FloorTruth::at($sinceUs)]) as $row) {
            $out[] = self::alert($row->id, $row->name === 'telegram.window.closing' ? 'window_closing' : 'window_expired', (int) $row->us, $row->department, $row->queue, $row->ticket, $row->agent, ['expires_us' => $row->expires === null ? null : (int) $row->expires, 'channel' => $row->channel]);
        }

        return $out;
    }

    /**
     * Doc 11 FR-16: an agent who went silent with live tickets, a line that cannot be answered, tickets whose queue is
     * gone. One row per cause, with the setting that decides whether the tickets went back by themselves (B5-C13).
     *
     * @param  list<array{id: string, status: string, since_us: ?int, departments: list<string>, ...}>  $agents
     * @return list<Alert>
     */
    private function rescues(int $sinceUs, array $agents): array
    {
        $auto = (bool) $this->settings->get('routing.rescue.auto');
        $out = [];
        $counted = $this->exclusion->includedSql('t.status', 't.conversation_id');
        $lost = [];
        /** @var object{ticket: string, reason: string, us: int|string, returned: bool, agent: ?string, department: ?string, queue: ?string} $row */
        foreach (DB::select('SELECT f.ticket_id AS ticket, f.reason, '.EventTime::us('f.flagged_at').' AS us, f.auto_returned AS returned, t.queue_id AS queue, coalesce(t.department_id, q.department_id) AS department,
                -- a ticket that went back has no holder any more: then the last assignment names who it was taken from
                CASE WHEN NOT f.auto_returned THEN t.assignee_id::text ELSE (SELECT e.payload->>\'old_assignee_id\' FROM events e WHERE e.tenant_id = f.tenant_id AND coalesce(e.payload->>\'ticket_id\', e.payload->>\'source_ticket_id\') = t.id::text
                     AND e.name = \'ticket.assigned\' AND e.payload->>\'new_assignee_id\' IS NULL ORDER BY e.occurred_at DESC, e.id DESC LIMIT 1) END AS agent
               FROM rescue_flags f JOIN tickets t ON t.id = f.ticket_id LEFT JOIN queues q ON q.id = t.queue_id
              WHERE f.tenant_id = ? AND (f.cleared_at IS NULL OR (f.auto_returned AND f.flagged_at >= ?::timestamptz)) AND '.$counted.' ORDER BY f.flagged_at', [$this->context->tenantId(), FloorTruth::at($sinceUs)]) as $row) {
            $key = $row->reason.':'.($row->reason === 'orphaned' ? $row->department : $row->agent).':'.($row->returned ? 'back' : 'held');
            $lost[$key] ??= ['row' => $row, 'count' => 0, 'departments' => []];
            $lost[$key]['count']++;
            $lost[$key]['departments'][(string) $row->department] = true;
        }
        $since = array_column($agents, 'since_us', 'id');
        foreach ($lost as $key => $group) {
            $row = $group['row'];
            // An agent's tickets can lie in several departments: then the agent's own departments decide who sees it.
            $department = count($group['departments']) === 1 ? $row->department : null;
            $out[] = self::alert('rescue:'.$key, $row->reason === 'orphaned' ? 'orphaned' : 'heartbeat_lost', (int) $row->us, $department, null, null, $row->reason === 'orphaned' ? null : $row->agent,
                ['count' => $group['count'], 'returned' => $row->returned, 'auto_return' => $auto, 'since_us' => $row->agent === null || $row->returned ? null : ($since[$row->agent] ?? null)]);
        }
        /** @var object{line: ?string, name: ?string, channel: string, department: ?string, n: int|string, us: int|string} $row */
        foreach (DB::select('SELECT c.business_connection_id AS line, (SELECT b.account_name FROM telegram_business_connections b WHERE b.connection_id = c.business_connection_id LIMIT 1) AS name, c.channel, coalesce(t.department_id, q.department_id) AS department, count(*) AS n, '
                .EventTime::us('max(coalesce((SELECT b.last_state_changed_at FROM telegram_business_connections b WHERE b.connection_id = c.business_connection_id LIMIT 1), t.last_status_changed_at))').' AS us
               FROM tickets t JOIN conversations c ON c.id = t.conversation_id LEFT JOIN queues q ON q.id = t.queue_id
              WHERE t.tenant_id = ? AND t.channel_unreachable AND '.FloorTruth::openSql().' AND '.$counted.' GROUP BY 1, 3, 4', [$this->context->tenantId()]) as $row) {
            $out[] = self::alert('unreachable:'.$row->line.':'.$row->department, 'channel_unreachable', (int) $row->us, $row->department, null, data: ['count' => (int) $row->n, 'line' => $row->name, 'channel' => $row->channel, 'auto_return' => false]);
        }

        return $out;
    }

    /** @return list<Alert> the newest state of each line: when it changed within the window, or when it is still not well */
    private function lines(int $sinceUs, int $nowUs): array
    {
        $out = [];
        /** @var object{id: string, us: int|string, channel: string, status: string, name: ?string} $row */
        foreach (DB::select("SELECT DISTINCT ON (e.payload->>'channel', e.payload->>'channel_ref_id') e.id, ".EventTime::us('e.occurred_at')." AS us, e.payload->>'channel' AS channel, e.payload->>'status' AS status,
                (SELECT b.display_name FROM telegram_bots b WHERE b.id::text = e.payload->>'channel_ref_id' UNION ALL SELECT w.name FROM widgets w WHERE w.id::text = e.payload->>'channel_ref_id' LIMIT 1) AS name
               FROM events e WHERE e.tenant_id = ? AND e.name = 'channel.health.changed' AND e.occurred_at >= ?::timestamptz
              ORDER BY e.payload->>'channel', e.payload->>'channel_ref_id', e.occurred_at DESC, e.id DESC", [$this->context->tenantId(), FloorTruth::at(self::dayBefore($nowUs))]) as $row) {
            if ((int) $row->us >= $sinceUs || $row->status !== 'healthy') {
                $out[] = self::alert($row->id, 'channel_health', (int) $row->us, null, null, data: ['channel' => $row->channel, 'status' => $row->status, 'line' => $row->name]);
            }
        }
        /** @var object{id: string, us: int|string, state: string, name: ?string} $row */
        foreach (DB::select("SELECT DISTINCT ON (e.payload->>'connection_id') e.id, ".EventTime::us('e.occurred_at')." AS us, split_part(e.name, '.', 3) AS state,
                (SELECT b.account_name FROM telegram_business_connections b WHERE b.connection_id = e.payload->>'connection_id' LIMIT 1) AS name
               FROM events e WHERE e.tenant_id = ? AND e.name IN ('telegram.connection.active', 'telegram.connection.paused', 'telegram.connection.revoked') AND e.occurred_at >= ?::timestamptz
              ORDER BY e.payload->>'connection_id', e.occurred_at DESC, e.id DESC", [$this->context->tenantId(), FloorTruth::at(self::dayBefore($nowUs))]) as $row) {
            if ((int) $row->us >= $sinceUs || $row->state !== 'active') {
                $out[] = self::alert($row->id, 'connection', (int) $row->us, null, null, data: ['status' => $row->state, 'line' => $row->name]);
            }
        }

        return $out;
    }

    /** @return list<Alert> the newest state of each SMS gateway, with what waits behind one whose circuit is open */
    private function gateways(int $sinceUs, int $nowUs): array
    {
        $out = [];
        /** @var object{id: string, us: int|string, status: string, circuit: ?string, name: ?string, waiting: int|string} $row */
        foreach (DB::select("SELECT DISTINCT ON (e.payload->>'gateway_id') e.id, ".EventTime::us('e.occurred_at')." AS us, e.payload->>'new_health' AS status, g.circuit_state AS circuit, g.name,
                (SELECT count(*) FROM sms_messages m WHERE m.tenant_id = e.tenant_id AND m.gateway_id = g.id AND m.state = 'queued') AS waiting
               FROM events e JOIN sms_gateways g ON g.id = (e.payload->>'gateway_id')::uuid AND g.deleted_at IS NULL
              WHERE e.tenant_id = ? AND e.name = 'sms.gateway.health_changed' AND e.occurred_at >= ?::timestamptz
              ORDER BY e.payload->>'gateway_id', e.occurred_at DESC, e.id DESC", [$this->context->tenantId(), FloorTruth::at(self::dayBefore($nowUs))]) as $row) {
            if ((int) $row->us >= $sinceUs || $row->status !== 'healthy') {
                $out[] = self::alert($row->id, 'gateway', (int) $row->us, null, null, data: ['status' => $row->status, 'circuit' => $row->circuit, 'line' => $row->name, 'waiting' => (int) $row->waiting]);
            }
        }

        return $out;
    }

    /** @return list<Alert> what the hourly look of Doc 09 FR-17 found unusual */
    private function anomalies(int $sinceUs): array
    {
        $out = [];
        /** @var object{id: string, us: int|string, kind: string, intent: ?string, scan: ?string} $row */
        foreach (DB::select('SELECT e.id, '.EventTime::us('e.occurred_at')." AS us, e.payload->>'kind' AS kind, e.payload->>'intent' AS intent, d.response_payload AS scan
               FROM events e JOIN ai_decisions d ON d.id = (e.payload->>'decision_id')::uuid
              WHERE e.tenant_id = ? AND e.name = 'ai.anomaly.detected' AND e.occurred_at >= ?::timestamptz ORDER BY e.occurred_at DESC, e.id DESC LIMIT 20", [$this->context->tenantId(), FloorTruth::at($sinceUs)]) as $row) {
            // Doc 08 BR-03: the scan keeps what a reader without the RG key may know beside the whole. AlertFeed takes the one that fits.
            $found = [];
            foreach (['whole' => true, 'without_rg' => false] as $for => $seesRgSums) {
                foreach (AnomalyScan::alertsFor(Cast::map($row->scan), $seesRgSums) as $alert) {
                    if (($alert['kind'] ?? null) === $row->kind && ($row->kind !== 'intent' || ($alert['intent'] ?? null) === $row->intent)) {
                        $found[$for] = ['delta' => isset($alert['delta_pct']) ? Cast::int($alert['delta_pct']) : null];
                    }
                }
            }
            $out[] = self::alert($row->id, 'ai_anomaly', (int) $row->us, null, null, rg: ! isset($found['without_rg']), data: ['kind' => $row->kind, 'intent' => $row->kind === 'intent' ? $row->intent : null, 'found' => $found]);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Alert
     */
    private static function alert(string $id, string $kind, int $atUs, ?string $department, ?string $queue, ?string $ticket = null, ?string $agent = null, array $data = [], bool $rg = false): array
    {
        return ['id' => $id, 'kind' => $kind, 'at_us' => $atUs, 'department' => $department, 'queue' => $queue, 'ticket' => $ticket, 'agent' => $agent, 'rg' => $rg, 'data' => $data];
    }

    private static function dayBefore(int $nowUs): int
    {
        return $nowUs - 86_400_000_000;
    }
}
