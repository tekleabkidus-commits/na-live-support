<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Egress\EgressGuard;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Do messages and tickets get where they belong? (Doc 18 FR-18, Doc 04 FS-05.) These lines look
 * at the work itself, so they also see a fault for which every process looks alive.
 *
 * They only read, for all companies at once, and only for companies that are active: for the
 * others nothing is sent and nobody can sign in to repair it (Doc 01 FR-05). Ages are database
 * time (C-11). No customer, no text and no number of a person is ever in a sentence.
 */
final class MessageChecks
{
    /**
     * Replies that wait for no good reason. Never counted: a later part of a split text behind a
     * part that was not sent, because the lane holds it on purpose. A retry keeps the row's old
     * created_at, so its age is the later of the two times. The lower bound keeps old partitions
     * out of it.
     *
     * `held`: another reply of this conversation is being tried right now, or is such a part
     * (LaneWorker::waitBehind, 10 minutes). This one may wait behind it or be lost, and the rows
     * cannot tell which, so for these minutes nothing is said: no problem and no "solved".
     *
     * `late` is a reply that waits longer than the first number of `started_over.replies`; the
     * others wait longer than the second one, so nothing is over yet.
     *
     * Only what stood in front of a reply can hold it: a newer one that was sent proves that the
     * lane went past it. The longest wait for a retry is ten minutes (FR-13), so such a reply
     * waits for no good reason only when its own time for the next try is over.
     */
    private const WAITING_REPLIES = <<<'SQL'
        WITH waiting AS MATERIALIZED (
            SELECT t.id AS tenant_id, q.*, greatest(q.created_at, q.updated_at) AS since,
                   greatest(q.created_at, q.updated_at, q.next_try, t.state_changed_at) < now() - make_interval(mins => :late) AS late
              FROM tenants t
             CROSS JOIN LATERAL (
                SELECT m.conversation_id, m.created_at, m.updated_at,
                       CASE WHEN m.delivery_state = 'failed_retryable' THEN (m.delivery_error->>'next_attempt_at')::timestamptz END AS next_try,
                       m.channel_meta->'split'->>'id' AS split_id, (m.channel_meta->'split'->>'index')::int AS split_index
                  FROM messages m
                 WHERE m.tenant_id = t.id AND m.direction = 'out' AND m.delivery_state IN ('queued', 'failed_retryable')
                   AND m.created_at > now() - interval '35 days' AND m.created_at < now() - make_interval(mins => :soon)
                OFFSET 0
             ) q
             WHERE t.state = 'active'
               AND greatest(q.created_at, q.updated_at, q.next_try, t.state_changed_at) < now() - make_interval(mins => :soon_again)
        ), judged AS (
        SELECT w.since, w.late, w.since > now() - interval '24 hours' AS recent, EXISTS (
                SELECT 1 FROM messages p
                 WHERE p.tenant_id = w.tenant_id AND p.conversation_id = w.conversation_id
                   AND p.created_at > now() - interval '35 days' AND p.created_at <= w.since
                   AND p.direction = 'out' AND p.delivery_state NOT IN ('queued', 'delivered')
                   AND greatest(p.updated_at, CASE WHEN p.delivery_state = 'failed_retryable' THEN (p.delivery_error->>'next_attempt_at')::timestamptz END) > now() - CASE WHEN p.delivery_state = 'failed_final' AND p.channel_meta->'split' IS NOT NULL
                                                   THEN interval '11 minutes' ELSE interval '5 minutes' END) AS held
          FROM waiting w
          JOIN conversations c ON c.id = w.conversation_id AND c.tenant_id = w.tenant_id AND c.state <> 'blocked'
         WHERE NOT EXISTS (
                SELECT 1 FROM messages e
                 WHERE w.split_id IS NOT NULL
                   AND e.tenant_id = w.tenant_id AND e.conversation_id = w.conversation_id
                   AND e.created_at BETWEEN w.created_at - interval '1 hour' AND w.created_at + interval '1 hour'
                   AND e.direction = 'out' AND e.channel_meta->'split'->>'id' = w.split_id
                   AND (e.channel_meta->'split'->>'index')::int < w.split_index
                   AND e.delivery_state NOT IN ('sent', 'delivered')))
        SELECT count(*) FILTER (WHERE late) AS waiting,
               count(*) FILTER (WHERE late AND recent AND NOT held) AS recent,
               count(*) FILTER (WHERE late AND recent AND held) AS held,
               count(*) FILTER (WHERE NOT late) AS soon,
               coalesce(extract(epoch FROM now() - min(since) FILTER (WHERE late AND recent AND NOT held)) / 60, 0)::int AS minutes
          FROM judged
        SQL;

    /**
     * A customer's message must have had an open ticket at some moment after it came. With AI
     * off that is always so. While AI is on, a chat that was answered needs no ticket, and one
     * that was stopped as spam gets none on purpose. A blocked customer never gets one.
     * A closed ticket counts until it was RESOLVED: the automatic close comes days later and
     * would hide a message whose ticket was not opened again. What the AI finished before it was
     * switched off stays finished.
     */
    private const NO_TICKET = <<<'SQL'
        WITH loose AS MATERIALIZED (
            SELECT t.id AS tenant_id, t.name AS company, m.conversation_id, m.created_at, m.created_at > now() - interval '24 hours' AS recent
              FROM tenants t
              JOIN conversations c ON c.tenant_id = t.id AND c.state = 'active'
                                  AND c.last_customer_message_at > now() - interval '49 hours'
              JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
              JOIN messages m ON m.tenant_id = c.tenant_id AND m.conversation_id = c.id
                             AND m.created_at > now() - interval '48 hours' AND m.created_at < now() - interval '5 minutes'
                             AND m.direction = 'in' AND m.author_type = 'customer' AND NOT m.quarantined
             WHERE t.state = 'active'
               AND NOT EXISTS (
                    SELECT 1 FROM tickets k
                     WHERE k.tenant_id = m.tenant_id AND k.conversation_id = m.conversation_id
                       AND CASE k.status WHEN 'spam' THEN k.spam_marked_at
                                         WHEN 'resolved' THEN k.resolved_at
                                         WHEN 'closed' THEN coalesce(k.resolved_at, k.closed_at)
                                         ELSE 'infinity' END >= m.created_at)
        )
        SELECT m.company, count(DISTINCT m.conversation_id) FILTER (WHERE m.recent) AS chats, count(DISTINCT m.conversation_id) AS all_chats
          FROM loose m
         WHERE NOT ((:ai_is_on OR EXISTS (
                    SELECT 1 FROM ai_decisions w
                     WHERE w.tenant_id = m.tenant_id AND w.conversation_id = m.conversation_id AND w.created_at >= m.created_at
                       AND w.action IN ('answer', 'resolve', 'deflect', 'spam_stop') AND w.error_category IS NULL)) AND (
                EXISTS (
                    SELECT 1 FROM messages a
                     WHERE a.tenant_id = m.tenant_id AND a.conversation_id = m.conversation_id
                       AND a.created_at > m.created_at
                       AND a.author_type IN ('ai', 'agent') AND a.kind <> 'note' AND NOT a.is_internal
                       AND coalesce(a.delivery_state, '') NOT IN ('failed_final', 'canceled')
                       AND coalesce(a.client_idempotency_key, '') NOT LIKE 'unsupported:%' -- "I cannot read this": the handover comes after it
                       AND coalesce(a.client_idempotency_key, '') NOT LIKE 'rg-override:%') -- a fixed text that promises a person: the handover comes after it
                OR EXISTS (
                    SELECT 1 FROM ai_decisions d
                     WHERE d.tenant_id = m.tenant_id AND d.conversation_id = m.conversation_id
                       AND d.created_at >= m.created_at AND d.action = 'spam_stop')))
         GROUP BY m.tenant_id, m.company
         ORDER BY m.company
        SQL;

    /**
     * Waiting is what the router calls waiting: in a queue, open, nobody has it. Members come
     * directly, for a limited time, or through a team (EffectiveMembers).
     */
    private const WAITING_TICKETS = <<<'SQL'
        SELECT t.id AS tenant_id, t.name AS company, q.name AS queue, k.waiting, coalesce(s.marked, '[]') AS marked
          FROM (SELECT tenant_id, queue_id, count(*) AS waiting
                  FROM tickets
                 WHERE assignee_id IS NULL AND queue_id IS NOT NULL
                   AND status IN ('new', 'open', 'pending_customer', 'pending_internal', 'escalated')
                 GROUP BY tenant_id, queue_id) k
          JOIN tenants t ON t.id = k.tenant_id AND t.state = 'active'
          JOIN queues q ON q.id = k.queue_id
          LEFT JOIN LATERAL (
                SELECT json_agg(DISTINCT u.id) AS marked
                  FROM (SELECT user_id FROM queue_members
                         WHERE queue_id = q.id AND ended_at IS NULL AND (kind = 'direct' OR expires_at > now())
                        UNION
                        SELECT tm.user_id
                          FROM queue_teams qt
                          JOIN teams te ON te.id = qt.team_id AND te.deleted_at IS NULL
                          JOIN team_members tm ON tm.team_id = qt.team_id
                         WHERE qt.queue_id = q.id) m
                  JOIN users u ON u.id = m.user_id AND u.disabled_at IS NULL
                  JOIN agent_statuses a ON a.tenant_id = t.id AND a.user_id = u.id AND a.status = 'online'
                 WHERE q.deleted_at IS NULL) s ON true
         ORDER BY t.name, q.name
        SQL;

    public function __construct(private readonly EgressGuard $egress) {}

    /** @return list<Check> */
    public function all(): array
    {
        return [
            new Check('waiting replies', $this->replies(...), 'Could not count them. Check the database lines above.'),
            new Check('messages without a ticket', $this->withoutTicket(...), 'Could not count them. Check the database lines above.'),
            new Check('parked messages', $this->parked(...), 'Could not count them. Check the database lines above.'),
            new Check('waiting tickets', $this->nobodyOnline(...), 'Could not count them. Check the database lines and the "fast cache" line above.'),
        ];
    }

    /** A lost reply cannot be cleared by anybody: after a day it must not hide the next fault. */
    private function replies(): string
    {
        [$late, $soon] = Limits::startedOver('replies');
        $row = $this->read('counts replies that wait', self::WAITING_REPLIES, ['late' => $late, 'soon' => $soon, 'soon_again' => $soon])[0] ?? [];
        $recent = self::number($row['recent'] ?? null);
        $waiting = self::number($row['waiting'] ?? null);

        return match (true) {
            $recent > 0 => throw Finding::problem("{$recent} reply(s) to customers are not sent, the oldest for ".self::number($row['minutes'] ?? null).' minutes. Look at the line "message lanes" and at the worker\'s log. A reply that stays here is lost: the agent must write it again.', count: $recent),
            self::number($row['held'] ?? null) > 0 => throw Finding::unclear('A reply waits, and another one of the same chat is being tried now. Look again in some minutes.'),
            self::number($row['soon'] ?? null) > 0 => throw Finding::unclear("A reply waits for more than {$soon} minutes. Look again in some minutes."),
            $waiting > 0 => throw Finding::old("{$waiting} reply(s) of the last weeks were lost and never sent. None of the last 24 hours."),
            default => "none waits longer than {$soon} minutes",
        };
    }

    private function withoutTicket(): string
    {
        $aiIsOff = $this->egress->enforced() && in_array('ai', config()->array('egress.off'), true);
        $rows = $this->read('looks for messages without a ticket', self::NO_TICKET, ['ai_is_on' => ! $aiIsOff]);
        $recent = array_values(array_filter($rows, static fn (array $row): bool => self::number($row['chats'] ?? null) > 0));

        return match (true) {
            $recent !== [] => throw Finding::problem('Customers wrote more than 5 minutes ago and nobody has a ticket for it. Chats: '.self::perCompany($recent, 'chats').'. Look at the lines "event relay" and "failed jobs".', count: array_sum(array_map(static fn (array $row): int => self::number($row['chats'] ?? null), $recent))),
            $rows !== [] => throw Finding::old('Customers wrote yesterday and still have no ticket. Chats: '.self::perCompany($rows, 'all_chats').'. Open these chats by hand.'),
            default => 'none in the last 24 hours',
        };
    }

    /** It only reads: AgentStatus::current() would also WRITE "away" for a browser that went silent. */
    private function nobodyOnline(): string
    {
        $empty = [];
        $rows = $this->read('counts waiting tickets', self::WAITING_TICKETS);
        foreach ($rows as $row) {
            $marked = json_decode(is_string($row['marked'] ?? null) ? $row['marked'] : '[]', true);
            $keys = [];
            foreach (is_array($marked) ? $marked : [] as $userId) {
                // AgentStatus::heartbeatKey(): Online counts only while the browser says so.
                $keys[] = sprintf('t:%s:agent_heartbeat:%s', is_string($row['tenant_id'] ?? null) ? $row['tenant_id'] : '', is_string($userId) ? $userId : '');
            }
            $alive = $keys === [] ? 0 : Redis::connection('volatile')->command('exists', $keys);
            if (self::number($alive) === 0) {
                $empty[] = ['company' => self::text($row['company'] ?? null).', '.self::text($row['queue'] ?? null)] + $row;
            }
        }

        return $empty === []
            ? 'every queue with waiting tickets has somebody Online'
            : throw Finding::warning('Tickets wait in a queue where nobody is Online: '.self::perCompany($empty, 'waiting').'.');
    }

    /**
     * A message that nobody can read may stay here for ever: nobody may delete it (Doc 04 FS-05).
     * So it calls for one day, and each newer one is told again although the line is open already.
     */
    private function parked(): string
    {
        $rows = $this->read('counts parked messages', <<<'SQL'
            SELECT t.name AS company, p.parked, p.recent, p.mark, to_char(p.newest AT TIME ZONE t.timezone_name, 'DD.MM. HH24:MI') AS newest
              FROM tenants t
             CROSS JOIN LATERAL (
                SELECT count(*) AS parked, max(d.created_at) AS newest, (extract(epoch FROM max(d.created_at)) * 1000000)::bigint AS mark,
                       count(*) FILTER (WHERE d.created_at > now() - interval '24 hours') AS recent
                  FROM message_dead_letters d WHERE d.tenant_id = t.id AND d.status = 'parked'
             ) p
             WHERE t.state = 'active' AND p.parked > 0
             ORDER BY t.name
            SQL);
        if ($rows === []) {
            return 'none';
        }
        $places = implode(', ', array_map(static fn (array $row): string => self::text($row['company'] ?? null).' ('.self::number($row['parked'] ?? null).', the newest '.self::text($row['newest'] ?? null).')', $rows));
        $todo = 'In that company, open '.url('/conversations/dead-letters').' and press Re-drive.';

        throw array_sum(array_map(static fn (array $row): int => self::number($row['recent'] ?? null), $rows)) > 0
            ? Finding::problem("Customer messages could not be read and wait for a person: {$places}. {$todo}", mark: max(array_map(static fn (array $row): int => self::number($row['mark'] ?? null), $rows)))
            : Finding::old("Customer messages could not be read, none of them in the last 24 hours: {$places}. {$todo}");
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    private function read(string $what, string $sql, array $values = []): array
    {
        $rows = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            "ADR 0026: ops:doctor {$what}",
            static fn (): array => DB::connection(PlatformConnection::NAME)->select($sql, $values),
        );

        $out = [];
        foreach ($rows as $row) {
            $fields = [];
            foreach ((array) $row as $column => $value) {
                $fields[(string) $column] = $value;
            }
            $out[] = $fields;
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function perCompany(array $rows, string $column): string
    {
        return implode(', ', array_map(static fn (array $row): string => self::text($row['company'] ?? null).' ('.self::number($row[$column] ?? null).')', $rows));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '?';
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
