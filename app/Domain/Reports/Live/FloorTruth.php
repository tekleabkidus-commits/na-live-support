<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Conversations\Outbound\DeliveryState;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Domain\Tickets\Metrics\MetricExclusion;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * FR-05 / FR-10: the whole company's floor as it is now, read from the tables themselves in one pass (P15-16). Nothing is
 * counted up or down, so nothing can drift (EC-08), and it can be read again at any moment when Redis was lost (FS-03).
 *
 * Spam and test traffic are left out by the one rule (BR-02). Work is grouped by department, queue and holder, so that
 * FloorView can cut out one viewer's part. No customer name and no ticket text stands in it.
 *
 * Each part is read on its own: when one fails, its tiles say so and the others stay (B5-B17).
 *
 * @phpstan-type Work array{department: ?string, queue: ?string, agent: ?string, count: int}
 * @phpstan-type Queue array{id: string, department: string, name: string, strategy: string, capacity: int, is_rg: bool, is_active: bool, depth: int, oldest_us: ?int, starved: int, eligible: int, online: int, members: list<array{id: string, via: string, until_us: ?int}>, spark: list<int>, no_match: ?array{language: ?string, waiting: int, since_us: int, holds: bool}}
 * @phpstan-type Agent array{id: string, name: string, status: string, reason: ?string, since_us: ?int, set_by: ?string, load: int, capacity: int, own_capacity: bool, teams: list<string>, departments: list<string>, languages: list<string>, flagged: int, handled: int, resolved: int, csat: ?float, csat_n: int}
 * @phpstan-type Picture array{read_us: int, day_us: int, cap_minutes: int, departments: list<array{id: string, name: array<string, string>, queues: int}>, queues: list<Queue>, agents: list<Agent>, active: list<Work>, risk: list<array{department: ?string, queue: ?string, agent: ?string, stage: string, count: int}>, breaches: list<array{department: ?string, queue: ?string, agent: ?string, today: int, yesterday: int}>, alerts: list<array<string, mixed>>, failed: list<string>, presence: bool}
 */
final class FloorTruth
{
    /** The line behind a queue: the last hour in steps of five minutes. */
    public const SPARK_STEPS = 12;

    public const SPARK_SECONDS = 300;

    /** @var list<string> */
    private array $failed = [];

    public function __construct(
        private readonly TenantContext $context,
        private readonly MetricExclusion $exclusion,
        private readonly AgentStatus $status,
        private readonly FloorMembers $members,
        private readonly AlertTruth $alerts,
        private readonly SettingsRepository $settings,
        private readonly ReportClock $clock,
    ) {}

    /**
     * @param  bool  $presence  false when Redis is away: then a status counts as it was written down last
     * @return Picture
     */
    public function read(bool $presence = true): array
    {
        $this->failed = [];
        $now = $this->clock->nowUs();
        $day = $this->startOfDay($now);
        $cap = max(1, Cast::int($this->settings->get('routing.starvation.minutes')));

        $departments = $this->departments();
        $queues = $this->queues();
        $waiting = $this->part('waiting', fn (): array => $this->waiting($now - $cap * 60_000_000), []);
        $sparks = $this->part('throughput', fn (): array => $this->sparks($now), []);
        $noMatch = $this->part('waiting', fn (): array => $this->noMatch(), []);
        $members = $this->part('agents', fn (): array => $this->members->byQueue(array_column($queues, 'id'), $now, $presence), []);
        $agents = $this->part('agents', fn (): array => $this->agents($queues, $members, $day, $presence), []);

        $online = [];
        foreach ($agents as $agent) {
            if ($agent['status'] === 'online') {
                $online[$agent['id']] = $agent;
            }
        }
        $rows = [];
        foreach ($queues as $queue) {
            $here = array_values(array_filter($members[$queue['id']] ?? [], static fn (array $member): bool => isset($online[$member['id']])));
            $free = array_filter($here, static fn (array $member): bool => $online[$member['id']]['load'] < ($online[$member['id']]['own_capacity'] ? $online[$member['id']]['capacity'] : $queue['capacity']));
            $wait = $waiting[$queue['id']] ?? null;
            $rows[] = $queue + [
                'depth' => $wait['count'] ?? 0, 'oldest_us' => $wait['oldest_us'] ?? null, 'starved' => $wait['starved'] ?? 0,
                'eligible' => count($free), 'online' => count($here), 'members' => $members[$queue['id']] ?? [],
                'spark' => $sparks[$queue['id']] ?? array_fill(0, self::SPARK_STEPS, 0),
                'no_match' => $noMatch[$queue['id']] ?? null,
            ];
        }

        $active = $this->part('active', fn (): array => $this->active(), []);
        $risk = $this->part('risk', fn (): array => $this->atRisk(), []);
        $breaches = $this->part('breaches', fn (): array => $this->breaches($now, $day), []);
        $alerts = $this->part('alerts', fn (): array => $this->alerts->read($now - AlertTruth::WINDOW_US, $now, $rows, $agents, $cap), []);

        return [
            'read_us' => $now, 'day_us' => $day, 'cap_minutes' => $cap,
            'departments' => $departments, 'queues' => $rows, 'agents' => $agents,
            'active' => $active, 'risk' => $risk, 'breaches' => $breaches, 'alerts' => $alerts,
            'failed' => array_values(array_unique($this->failed)), 'presence' => $presence,
        ];
    }

    public function startOfDay(int $nowUs): int
    {
        $midnight = (new DateTimeImmutable('@'.intdiv($nowUs, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()))->setTime(0, 0);

        return $midnight->getTimestamp() * 1_000_000;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @param  T  $empty
     * @return T
     */
    private function part(string $name, Closure $read, mixed $empty): mixed
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);
            $this->failed[] = $name;

            return $empty;
        }
    }

    /** @return list<array{id: string, name: array<string, string>, queues: int}> */
    private function departments(): array
    {
        $out = [];
        /** @var object{id: string, name: string, queues: int|string} $row */
        foreach (DB::select('SELECT d.id, d.name, (SELECT count(*) FROM queues q WHERE q.department_id = d.id AND q.deleted_at IS NULL AND q.is_active) AS queues
               FROM departments d WHERE d.tenant_id = ? AND d.deleted_at IS NULL AND d.is_active ORDER BY d.position, d.id', [$this->context->tenantId()]) as $row) {
            $name = [];
            foreach (Cast::map($row->name) as $language => $text) {
                $name[$language] = Cast::str($text) ?? '';
            }
            $out[] = ['id' => $row->id, 'name' => $name, 'queues' => (int) $row->queues];
        }

        return $out;
    }

    /** @return list<array{id: string, department: string, name: string, strategy: string, capacity: int, is_rg: bool, is_active: bool}> */
    private function queues(): array
    {
        $default = max(1, Cast::int($this->settings->get('routing.capacity.default')));
        $out = [];
        /** @var object{id: string, department_id: string, name: string, assignment_strategy: string, capacity_per_agent: ?int, is_rg: bool, is_active: bool} $row */
        foreach (DB::select('SELECT q.id, q.department_id, q.name, q.assignment_strategy, q.capacity_per_agent, q.is_rg, q.is_active
               FROM queues q JOIN departments d ON d.id = q.department_id AND d.deleted_at IS NULL
              WHERE q.tenant_id = ? AND q.deleted_at IS NULL ORDER BY d.position, q.position, q.id', [$this->context->tenantId()]) as $row) {
            $out[] = ['id' => $row->id, 'department' => $row->department_id, 'name' => $row->name, 'strategy' => $row->assignment_strategy, 'capacity' => (int) $row->capacity_per_agent > 0 ? (int) $row->capacity_per_agent : $default, 'is_rg' => $row->is_rg, 'is_active' => $row->is_active];
        }

        return $out;
    }

    /**
     * Who waits, where. The same truth Doc 11 mirrors in its waiting sets: open, nobody's, in this queue.
     *
     * @return array<string, array{count: int, oldest_us: int, starved: int}>
     */
    private function waiting(int $starvedBeforeUs): array
    {
        $out = [];
        /** @var object{queue_id: string, n: int|string, oldest: int|string, starved: int|string} $row */
        foreach (DB::select('SELECT w.queue_id, count(*) AS n, min(w.us) AS oldest, count(*) FILTER (WHERE w.us <= ?) AS starved
               FROM (SELECT t.queue_id, '.EventTime::us('coalesce(t.queued_at, t.created_at)').' AS us FROM tickets t
                      WHERE t.tenant_id = ? AND t.assignee_id IS NULL AND t.queue_id IS NOT NULL AND '.self::openSql().' AND '.$this->counted().') w
              GROUP BY w.queue_id', [$starvedBeforeUs, $this->context->tenantId()]) as $row) {
            $out[$row->queue_id] = ['count' => (int) $row->n, 'oldest_us' => (int) $row->oldest, 'starved' => (int) $row->starved];
        }

        return $out;
    }

    /** @return list<Work> open work that somebody holds */
    private function active(): array
    {
        /** @var list<object{department: ?string, queue: ?string, agent: ?string, n: int|string}> $rows */
        $rows = DB::select('SELECT '.self::PLACE.', count(*) AS n FROM tickets t LEFT JOIN queues q ON q.id = t.queue_id
              WHERE t.tenant_id = ? AND t.assignee_id IS NOT NULL AND '.self::openSql().' AND '.$this->counted().' GROUP BY 1, 2, 3', [$this->context->tenantId()]);

        return array_map(static fn (object $row): array => ['department' => $row->department, 'queue' => $row->queue, 'agent' => $row->agent, 'count' => (int) $row->n], $rows);
    }

    /** @return list<array{department: ?string, queue: ?string, agent: ?string, stage: string, count: int}> warned, not missed yet */
    private function atRisk(): array
    {
        /** @var list<object{department: ?string, queue: ?string, agent: ?string, stage: string, n: int|string}> $rows */
        $rows = DB::select('SELECT '.self::PLACE.', s.stage, count(*) AS n
               FROM tickets t JOIN sla_instances i ON i.tenant_id = t.tenant_id AND i.ticket_id = t.id
               JOIN sla_instance_stages s ON s.tenant_id = i.tenant_id AND s.instance_id = i.id AND s.cleared_at IS NULL AND s.warned AND NOT s.breached
               LEFT JOIN queues q ON q.id = t.queue_id
              WHERE t.tenant_id = ? AND '.self::openSql().' AND '.$this->counted().' GROUP BY 1, 2, 3, 4', [$this->context->tenantId()]);

        return array_map(static fn (object $row): array => ['department' => $row->department, 'queue' => $row->queue, 'agent' => $row->agent, 'stage' => $row->stage, 'count' => (int) $row->n], $rows);
    }

    /**
     * Targets missed today, and yesterday up to the same time of day: half a day against a whole one would always look good.
     *
     * @return list<array{department: ?string, queue: ?string, agent: ?string, today: int, yesterday: int}>
     */
    private function breaches(int $now, int $day): array
    {
        $yesterday = $this->startOfDay($day - 1);
        /** @var list<object{department: ?string, queue: ?string, agent: ?string, today: int|string, yesterday: int|string}> $rows */
        $rows = DB::select('SELECT '.self::PLACE.", count(*) FILTER (WHERE e.occurred_at >= ?::timestamptz) AS today, count(*) FILTER (WHERE e.occurred_at < ?::timestamptz) AS yesterday
               FROM events e JOIN tickets t ON t.id = (e.payload->>'ticket_id')::uuid LEFT JOIN queues q ON q.id = t.queue_id
              WHERE e.tenant_id = ? AND e.name = 'sla.breached' AND e.occurred_at >= ?::timestamptz
                AND (e.occurred_at < ?::timestamptz OR e.occurred_at >= ?::timestamptz) AND ".$this->counted().' GROUP BY 1, 2, 3',
            [self::at($day), self::at($day), $this->context->tenantId(), self::at($yesterday), self::at($yesterday + ($now - $day)), self::at($day)]);

        return array_map(static fn (object $row): array => ['department' => $row->department, 'queue' => $row->queue, 'agent' => $row->agent, 'today' => (int) $row->today, 'yesterday' => (int) $row->yesterday], $rows);
    }

    /**
     * How many tickets each queue handed to somebody, per five minutes, oldest first.
     *
     * @return array<string, list<int>>
     */
    private function sparks(int $now): array
    {
        $from = $now - self::SPARK_STEPS * self::SPARK_SECONDS * 1_000_000;
        $out = [];
        /** @var object{queue_id: string, step: int|string, n: int|string} $row */
        foreach (DB::select('SELECT t.queue_id, ('.EventTime::us('e.occurred_at').' - ?::bigint) / '.(self::SPARK_SECONDS * 1_000_000)." AS step, count(*) AS n
               FROM events e JOIN tickets t ON t.id = (e.payload->>'ticket_id')::uuid
              WHERE e.tenant_id = ? AND e.name = 'ticket.assigned' AND e.occurred_at > ?::timestamptz AND e.payload->>'new_assignee_id' IS NOT NULL
                AND t.queue_id IS NOT NULL AND ".$this->counted().' GROUP BY 1, 2', [$from, $this->context->tenantId(), self::at($from)]) as $row) {
            $out[$row->queue_id] ??= array_fill(0, self::SPARK_STEPS, 0);
            $step = max(0, min(self::SPARK_STEPS - 1, (int) $row->step));
            $out[$row->queue_id][$step] += (int) $row->n;
        }

        return array_map(array_values(...), $out);
    }

    /**
     * Skill queues in which somebody waits because nobody who is online has the skill: the newest routing record of each
     * waiting ticket says so (Doc 11 FR-11, EC-04). The last hundred tickets are enough to know it.
     *
     * @return array<string, array{language: ?string, waiting: int, since_us: int, holds: bool}>
     */
    private function noMatch(): array
    {
        $out = [];
        /** @var object{queue_id: string, language: ?string, holds: bool, n: int|string, since: int|string} $row */
        foreach (DB::select("SELECT w.queue_id, r.language, w.skill_fallback = 'wait' AS holds, count(*) AS n, min(w.us) AS since
               FROM (SELECT t.id, t.queue_id, q.skill_fallback, ".EventTime::us('coalesce(t.queued_at, t.created_at)')." AS us FROM tickets t JOIN queues q ON q.id = t.queue_id AND q.deleted_at IS NULL AND q.assignment_strategy = 'skill_based'
                      WHERE t.tenant_id = ? AND t.assignee_id IS NULL AND ".self::openSql().' AND '.$this->counted()." ORDER BY t.queued_at DESC NULLS LAST LIMIT 100) w
               JOIN LATERAL (SELECT s->'input'->>'note_code' AS code, s->'input'->'note_slots'->>'language' AS language
                               FROM (SELECT record FROM routing_decisions WHERE ticket_id = w.id ORDER BY at DESC, id DESC LIMIT 1) d, jsonb_array_elements(d.record->'steps') s
                              WHERE s->'input'->>'note_code' IN ('strategy.skill.hold', 'strategy.skill.none') LIMIT 1) r ON true
              GROUP BY 1, 2, 3 ORDER BY 4", [$this->context->tenantId()]) as $row) {
            $out[$row->queue_id] = ['language' => $row->language, 'waiting' => (int) $row->n, 'since_us' => (int) $row->since, 'holds' => $row->holds];
        }

        return $out;
    }

    /**
     * The people of the floor: members of a queue, holders of open work, and whoever is signed in to work now.
     *
     * @param  list<array{id: string, department: string, name: string, strategy: string, capacity: int, is_rg: bool, is_active: bool}>  $queues
     * @param  array<string, list<array{id: string, via: string, until_us: ?int}>>  $members
     * @return list<Agent>
     */
    private function agents(array $queues, array $members, int $day, bool $presence): array
    {
        $inQueues = [];
        $default = max(1, Cast::int($this->settings->get('routing.capacity.default')));
        foreach ($queues as $queue) {
            foreach ($members[$queue['id']] ?? [] as $member) {
                $inQueues[$member['id']]['capacity'] = max($inQueues[$member['id']]['capacity'] ?? 0, $queue['capacity']);
                $inQueues[$member['id']]['departments'][$queue['department']] = true;
            }
        }
        $countPending = (bool) $this->settings->get('routing.capacity.count_pending');
        /** @var list<object{id: string, name: string, open_assigned: int|string|null, pending: int|string|null, own: int|string|null, teams: ?string, departments: ?string, languages: ?string, flagged: int|string, status: ?string, reason: ?string, since: int|string|null, set_by: ?string}> $rows */
        $rows = DB::select('SELECT u.id, u.name, a.open_assigned, a.pending_customer_assigned AS pending, c.capacity AS own, k.languages,
                      st.status, st.reason, '.EventTime::us('st.since')." AS since, st.set_by_user_id AS set_by,
                      (SELECT array_agg(m.team_id::text) FROM team_members m WHERE m.user_id = u.id) AS teams,
                      (SELECT array_agg(DISTINCT d.department_id::text) FROM user_departments d WHERE d.user_id = u.id AND d.ended_at IS NULL AND (d.kind = 'direct' OR d.expires_at > clock_timestamp())) AS departments,
                      (SELECT count(*) FROM rescue_flags f JOIN tickets t ON t.id = f.ticket_id WHERE f.cleared_at IS NULL AND f.reason = 'heartbeat_lost' AND t.assignee_id = u.id) AS flagged
               FROM users u
               LEFT JOIN agent_statuses st ON st.user_id = u.id
               LEFT JOIN agent_assignment_stats a ON a.user_id = u.id
               LEFT JOIN user_routing_capacity c ON c.user_id = u.id
               LEFT JOIN user_skills k ON k.user_id = u.id
              WHERE u.tenant_id = ? AND u.disabled_at IS NULL AND u.service_account_at IS NULL
                AND (u.id = ANY(?::uuid[]) OR coalesce(a.open_assigned, 0) > 0 OR st.status IN ('online', 'away'))
              ORDER BY u.name, u.id", [$this->context->tenantId(), Cast::toPgArray(array_map(strval(...), array_keys($inQueues)))]);
        $live = $presence ? $this->status->currentMany(array_map(static fn (object $row): string => $row->id, $rows)) : [];
        $today = $this->part('today', fn (): array => $this->today($day), []);

        $out = [];
        foreach ($rows as $row) {
            // current() may have written "lost" a moment ago: its answer is newer than the row read above.
            $now = $live[$row->id] ?? null;
            $changed = $now !== null && $now['status'] !== $row->status;
            $open = (int) $row->open_assigned;
            $own = (int) $row->own > 0;
            $done = $today[$row->id] ?? [];
            $out[] = [
                'id' => $row->id, 'name' => $row->name,
                'status' => $now['status'] ?? $row->status ?? 'offline', 'reason' => $changed ? $now['reason'] : $row->reason,
                'since_us' => $changed ? $this->clock->nowUs() : ($row->since === null ? null : (int) $row->since), 'set_by' => $changed ? null : $row->set_by,
                'load' => $countPending ? $open : max(0, $open - (int) $row->pending),
                'capacity' => $own ? (int) $row->own : ($inQueues[$row->id]['capacity'] ?? $default), 'own_capacity' => $own,
                'teams' => Cast::pgArray($row->teams), 'departments' => array_values(array_unique([...array_map(strval(...), array_keys($inQueues[$row->id]['departments'] ?? [])), ...Cast::pgArray($row->departments)])),
                'languages' => Cast::pgArray($row->languages), 'flagged' => (int) $row->flagged,
                'handled' => $done['handled'] ?? 0, 'resolved' => $done['resolved'] ?? 0, 'csat' => $done['csat'] ?? null, 'csat_n' => $done['csat_n'] ?? 0,
            ];
        }

        return $out;
    }

    /**
     * What each person did today so far, by the rules of the reports (TicketFacts, SurveyFacts), so that tomorrow's report
     * tells the same story (SS-02): handled = their first public answer on the ticket fell on this day; resolved and rated
     * count for whoever held the ticket at the resolution, not for whoever has it now.
     *
     * @return array<string, array{handled?: int, resolved?: int, csat?: float, csat_n?: int}>
     */
    private function today(int $day): array
    {
        $tenant = $this->context->tenantId();
        $since = self::at($day);
        $public = "m.direction = 'out' AND m.author_type = 'agent' AND NOT m.is_internal";
        $states = Cast::toPgArray(array_map(static fn (DeliveryState $state): string => $state->value, DeliveryState::cases())); // names every state so that the index on it is used
        $out = [];
        /** @var object{agent: string, n: int|string} $row */
        foreach (DB::select("SELECT said.author_id AS agent, count(*) AS n
               FROM (SELECT DISTINCT m.conversation_id, m.author_id FROM messages m WHERE m.tenant_id = ? AND m.delivery_state = ANY(?::text[]) AND m.created_at >= ?::timestamptz AND {$public} AND m.author_id IS NOT NULL) said
               JOIN tickets t ON t.tenant_id = ? AND t.conversation_id = said.conversation_id AND ".$this->counted()."
               JOIN LATERAL (SELECT min(m.created_at) AS at FROM messages m WHERE m.tenant_id = t.tenant_id AND m.conversation_id = t.conversation_id AND m.author_id = said.author_id AND {$public} AND m.created_at >= t.created_at
                               AND (t.status <> 'closed' OR m.created_at <= t.last_status_changed_at + interval '1 second')) first ON first.at >= ?::timestamptz
              GROUP BY 1", [$tenant, $states, $since, $tenant, $since]) as $row) {
            $out[$row->agent]['handled'] = (int) $row->n;
        }
        $holder = self::HOLDER;
        /** @var object{agent: ?string, n: int|string} $row */
        foreach (DB::select("SELECT coalesce({$holder}, CASE WHEN e.payload->>'actor_type' = 'staff' THEN e.payload->>'actor_id' END) AS agent, count(*) AS n
               FROM events e JOIN tickets t ON t.id = (e.payload->>'ticket_id')::uuid
              WHERE e.tenant_id = ? AND e.name = 'ticket.resolved' AND e.occurred_at >= ?::timestamptz AND coalesce(e.payload->>'actor_type', '') <> 'ai' AND t.merged_into IS NULL AND ".$this->counted().'
              GROUP BY 1', [$tenant, $since]) as $row) {
            if ($row->agent !== null) {
                $out[$row->agent]['resolved'] = (int) $row->n;
            }
        }
        /** @var object{agent: ?string, average: float|string, n: int|string} $row */
        foreach (DB::select("SELECT {$holder} AS agent, avg(r.score) AS average, count(*) AS n
               FROM survey_responses r JOIN surveys s ON s.id = r.survey_id JOIN tickets t ON t.id = s.ticket_id
               LEFT JOIN events e ON e.id = s.resolution_event_id
              WHERE r.tenant_id = ? AND r.responded_at >= ?::timestamptz AND s.resolver_type <> 'ai' AND t.merged_into IS NULL AND ".$this->counted().'
              GROUP BY 1', [$tenant, $since]) as $row) {
            if ($row->agent !== null) {
                $out[$row->agent]['csat'] = round((float) $row->average, 2);
                $out[$row->agent]['csat_n'] = (int) $row->n;
            }
        }

        return $out;
    }

    /** Who held ticket t at event e: the first assignment after it still names the holder; without one it is today's. */
    private const HOLDER = "(SELECT CASE WHEN n.found THEN n.old ELSE t.assignee_id::text END
        FROM (SELECT count(*) > 0 AS found, (array_agg(x.payload->>'old_assignee_id' ORDER BY x.occurred_at, x.id))[1] AS old
                FROM events x WHERE x.tenant_id = t.tenant_id AND coalesce(x.payload->>'ticket_id', x.payload->>'source_ticket_id') = t.id::text
                 AND x.name = 'ticket.assigned' AND (x.occurred_at, x.id) > (e.occurred_at, e.id)) n)";

    private const PLACE = 'coalesce(t.department_id, q.department_id) AS department, t.queue_id AS queue, t.assignee_id AS agent';

    /** @return literal-string */
    public static function openSql(): string
    {
        return "t.status IN ('new', 'open', 'pending_customer', 'pending_internal', 'escalated')";
    }

    private function counted(): string
    {
        return $this->exclusion->includedSql('t.status', 't.conversation_id');
    }

    /** An instant in microseconds as Postgres reads it. */
    public static function at(int $us): string
    {
        return gmdate('Y-m-d H:i:s', intdiv($us, 1_000_000)).sprintf('.%06d+00', $us % 1_000_000);
    }
}
