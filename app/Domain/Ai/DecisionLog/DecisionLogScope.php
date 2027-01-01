<?php

declare(strict_types=1);

namespace App\Domain\Ai\DecisionLog;

use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Which rows of ai_decisions a person may read. One rule for the list, for every number beside it and for
 * the supervisor's feed, always as a condition of the query: a row that is left out takes no place on a
 * page and is not counted.
 *
 *   Doc 03 FR-03    below tickets scope All, a row that names a conversation or a ticket is there only when
 *                   that is in scope; a conversation is, when one of its tickets is (as at the thread door).
 *                   A row that names neither is about nobody and stays.
 *   Doc 08 BR-03    without customers.rg_flag.view a responsible-gaming case is ABSENT as a whole, from the
 *                   message that caused it to the end of its ticket: the rows that say so, the other rows of
 *                   that message (an alert it caused too), the rows of its ticket, and every row of the
 *                   conversation whose time, from its message to its writing, touches the case. A row that stood
 *                   alone would say that one is missing.
 */
final class DecisionLogScope
{
    public function __construct(
        private readonly TicketScope $tickets,
        private readonly CapabilityMapProvider $capabilities,
    ) {}

    public function seesAll(User $viewer): bool
    {
        return $this->capabilities->mapFor($viewer)->scopeFor('tickets') === 'All';
    }

    /** Asked fresh: this key bypasses the capability cache (Doc 08 NFR-06). */
    public function seesRg(User $viewer): bool
    {
        return $this->capabilities->verdictFor($viewer, 'customers.rg_flag.view')->allowed;
    }

    /**
     * The daily digest, the hourly scan and its bell (Doc 09 FR-17): sums without a person. May this viewer read the
     * ones about responsible gaming? The one place to change that; today the answer is the same as for the rows.
     */
    public function seesRgSums(User $viewer): bool
    {
        return $this->seesRg($viewer);
    }

    /**
     * The bell rows of this viewer. The bell is decided when a row is written; the key can be taken away after it, and
     * older rows went to everybody. A row marked `quiet` is stored for the view "mentions" only (Doc 16 FR-09).
     */
    public function bell(User $viewer): Builder
    {
        $rows = DB::table('inbox_notifications as n')->where('n.user_id', $viewer->identifier())
            ->whereRaw("NOT jsonb_exists(n.payload, 'quiet')");

        return $this->seesRgSums($viewer) ? $rows
            : $rows->whereRaw("NOT (n.category = 'notify.ai.anomaly' AND (coalesce(n.payload->>'intent', '') = 'rg_risk' OR coalesce(n.payload->>'readers', '') = 'with_rg_key'))");
    }

    /**
     * @param  literal-string  $as  the name ai_decisions has in the query
     * @param  Closure(literal-string): literal-string  $among  which rows the query asks about, see rgAbsent()
     * @param  list<string>  $bindings  of $among
     */
    public function constrain(Builder $query, User $viewer, Closure $among, string $as = 'ai_decisions', array $bindings = []): Builder
    {
        $this->inScope($query, $viewer, $as);

        return $this->seesRg($viewer) ? $query : $this->withoutRg($query, $among, $as, $bindings);
    }

    /** @param literal-string $as */
    private function inScope(Builder $query, User $viewer, string $as): void
    {
        if (! $this->seesAll($viewer)) {
            foreach (['conversation_id' => 'conversation_id', 'ticket_id' => 'id'] as $column => $ofTicket) {
                $query->where(fn (Builder $row) => $row->whereNull("{$as}.{$column}")
                    ->orWhereIn("{$as}.{$column}", $this->tickets->query($viewer)->select($ofTicket)->toBase()));
            }
        }
    }

    /**
     * @param  Closure(literal-string): literal-string  $among
     * @param  literal-string  $as
     * @param  list<string>  $bindings  of $among
     */
    public function withoutRg(Builder $query, Closure $among, string $as = 'ai_decisions', array $bindings = []): Builder
    {
        $condition = $this->rgAbsent($as, $among);

        return $query->whereRaw($condition, $bindings === [] ? [] : array_merge(...array_fill(0, intdiv(substr_count($condition, '?'), count($bindings)), $bindings)));
    }

    /**
     * The newest rows of $query that this viewer may read: a page. It asks about a few of the newest rows of the query, and
     * about the next ones only when too many of them are absent. So a page does not cost the whole history.
     *
     * @param  Builder  $query  of ai_decisions, without an order
     * @param  bool  $scoped  follow the tickets scope too; the supervisor page has a rule of its own for it
     * @return Collection<int, stdClass>
     */
    public function newest(Builder $query, User $viewer, int $limit, bool $scoped = true): Collection
    {
        if ($scoped) {
            $this->inScope($query, $viewer, 'ai_decisions');
        }
        $query->orderByDesc('ai_decisions.created_at')->orderByDesc('ai_decisions.id');

        return $this->numbers(function () use ($query, $viewer, $limit): Collection {
            if ($this->seesRg($viewer)) {
                return $query->limit($limit)->get();
            }
            $page = new Collection;
            $next = clone $query;
            for ($look = max(60, 2 * $limit); ; $look = min(5000, 4 * $look)) {
                /** @var Collection<int, object{id: string, at: string}> $looked  newest first */
                $looked = $next->select('ai_decisions.id')->selectRaw('ai_decisions.created_at::text AS at')->limit($look)->get();
                [$first, $last] = [$looked->first(), $looked->last()];
                if ($first === null || $last === null) {
                    return $page;
                }
                $page = $page->concat($this->withoutRg(clone $query, static fn (string $row): string => "{$row}.id = ANY (?::uuid[]) AND {$row}.created_at BETWEEN ?::timestamptz AND ?::timestamptz",
                    bindings: ['{'.$looked->implode('id', ',').'}', $last->at, $first->at])->limit($limit - $page->count())->get());
                if ($page->count() >= $limit || $looked->count() < $look) {
                    return $page;
                }
                $next = (clone $query)->whereRaw('(ai_decisions.created_at, ai_decisions.id) < (?::timestamptz, ?::uuid)', [$last->at, $last->id]);
            }
        });
    }

    /**
     * Every read that follows the rule below goes through here: PostgreSQL would take seconds to compile (JIT) a query
     * that runs in a fraction of one. SET LOCAL ends with the transaction and does not reach the next request of the worker.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function numbers(Closure $read): mixed
    {
        return DB::transaction(static function () use ($read): mixed {
            DB::statement('SET LOCAL jit = off');

            return $read();
        });
    }

    /**
     * Which of some rows belong to such a case, for a reader that is no person: the numbers of the reports are marked
     * with it (Doc 15 SEC-05) and the marked ones are left out when somebody without the key looks.
     *
     * @param  Closure(literal-string): literal-string  $among  see rgAbsent()
     * @param  list<string>  $bindings  of $among
     * @return array<string, true> by the id of the row
     */
    public function ofCases(Closure $among, array $bindings): array
    {
        $absent = $this->rgAbsent('d', $among);
        /** @var list<object{id: string}> $told */
        $told = $this->numbers(static fn (): array => DB::select("SELECT d.id FROM ai_decisions d WHERE ({$among('d')}) AND NOT {$absent}",
            array_merge($bindings, ...array_fill(0, intdiv(substr_count($absent, '?'), count($bindings)), $bindings))));

        $ids = [];
        foreach ($told as $row) {
            $ids[$row->id] = true;
        }

        return $ids;
    }

    /**
     * The condition "this row belongs to no such case", for a query written by hand. $among says which rows the query
     * asks about, for a given name of the row: a time window, a page, one chat. Only the chats and tickets of these
     * rows are looked at. A row outside $among is absent. A time window must be wider than the one of the query: each
     * clock_timestamp() of a query is another moment.
     *
     * A closed ticket keeps closed_at when it is opened again, so the end is asked of the status. When the chat had an open
     * ticket already, no row names it: then the case takes it from the row of the override. When that ticket is done, the
     * case may get one of its own, which its rows name from then on; the first one stays a ticket of the case (named_from).
     *
     * A row that names only the ticket of a case (a review, a pre-score) belongs to it like a row that names the chat
     * (ticket_since). A ticket that was already resolved at the message is not one of them. A reopening clears
     * resolved_at: then the first one stays a ticket of the case, unless closed_at, which stays, is before the message.
     *
     * The form is on purpose. PostgreSQL guesses the numbers of these rows badly. Two sets meet only by INTERSECT or by
     * GROUP BY, everything else is one look per chat, ticket or row (LATERAL, OFFSET 0), and what one chat has many of
     * travels as one value: arrays, and the joined time spans of its cases (turned: a ticket that ended before the message
     * of its case). So a bad guess cannot make it compare every row with every other one, and the work grows evenly.
     * Only the tickets of one chat are compared with each of its overrides, as numbers in an array.
     * The rows that tell are read from the index ai_decisions_tells_rg_index, which holds the text of tells().
     *
     * @param  literal-string  $as
     * @param  Closure(literal-string): literal-string  $among
     * @return literal-string
     */
    public function rgAbsent(string $as, Closure $among): string
    {
        $ticket = "SELECT its.id, its.created_at, its.closed_at, its.reopened_count > 0 AS reopened, {$this->end('its')} AS till,
                              coalesce(its.resolved_at, CASE WHEN its.status IN ('closed', 'spam') THEN its.last_status_changed_at ELSE 'infinity' END) AS done
                         FROM tickets its WHERE its.tenant_id = told.tenant_id AND its.conversation_id = told.conversation_id";

        return "(({$among($as)}) AND ({$this->tells($as)}) IS NOT TRUE AND NOT jsonb_exists((
            WITH looked AS MATERIALIZED (
                SELECT DISTINCT seen.tenant_id, seen.conversation_id, seen.ticket_id FROM ai_decisions seen WHERE ({$among('seen')})),
            telling AS MATERIALIZED (
                SELECT DISTINCT near.tenant_id, near.conversation_id, near.ticket_id FROM ai_decisions near WHERE ({$this->tells('near')})),
            chat AS MATERIALIZED (
                (SELECT tenant_id, conversation_id FROM looked WHERE conversation_id IS NOT NULL
                 UNION
                 SELECT named.tenant_id, named.conversation_id FROM (SELECT DISTINCT tenant_id, ticket_id FROM looked WHERE ticket_id IS NOT NULL) ticket CROSS JOIN LATERAL (
                        SELECT t.tenant_id, t.conversation_id FROM tickets t WHERE t.tenant_id = ticket.tenant_id AND t.id = ticket.ticket_id OFFSET 0) named)
                INTERSECT
                SELECT tenant_id, conversation_id FROM telling),
            told AS MATERIALIZED (
                SELECT rows.*, message_id IS NOT NULL AND bool_or(ticket_id IS NOT NULL) OVER message AS named,
                       min((SELECT t.created_at FROM tickets t WHERE t.tenant_id = rows.tenant_id AND t.id = rows.ticket_id)) OVER message AS named_from
                  FROM (SELECT one.* FROM chat CROSS JOIN LATERAL (
                               SELECT near.id, near.tenant_id, near.conversation_id, near.message_id, near.ticket_id, near.action, near.created_at, {$this->since('near')} AS since
                                 FROM ai_decisions near WHERE near.tenant_id = chat.tenant_id AND near.conversation_id = chat.conversation_id AND ({$this->tells('near')}) OFFSET 0) one
                        UNION
                        SELECT one.* FROM (SELECT tenant_id, ticket_id FROM looked WHERE ticket_id IS NOT NULL INTERSECT SELECT tenant_id, ticket_id FROM telling) ticket CROSS JOIN LATERAL (
                               SELECT near.id, near.tenant_id, near.conversation_id, near.message_id, near.ticket_id, near.action, near.created_at, {$this->since('near')} AS since
                                 FROM ai_decisions near WHERE near.tenant_id = ticket.tenant_id AND near.ticket_id = ticket.ticket_id AND ({$this->tells('near')}) OFFSET 0) one) rows
                WINDOW message AS (PARTITION BY tenant_id, conversation_id, message_id)),
            cases AS MATERIALIZED (
                SELECT tenant_id, conversation_id, ticket_id, till, min(since) AS since, min(ticket_since) AS ticket_since FROM (
                       SELECT told.tenant_id, told.conversation_id, ticket.id AS ticket_id, ticket.till, told.since, NULL::timestamptz AS ticket_since
                         FROM (SELECT tenant_id, conversation_id, ticket_id, min(since) AS since FROM told WHERE conversation_id IS NOT NULL AND ticket_id IS NOT NULL GROUP BY 1, 2, 3) told
                        CROSS JOIN LATERAL ({$ticket} AND its.id = told.ticket_id OFFSET 0) ticket
                       UNION ALL
                       SELECT told.tenant_id, told.conversation_id, ticket.id, ticket.till, started.since, started.ticket_since
                         FROM (SELECT tenant_id, conversation_id, array_agg(created_at) AS created, array_agg(since) AS since, array_agg(named) AS named, array_agg(named_from) AS named_from
                                 FROM told WHERE conversation_id IS NOT NULL AND action = 'rg_override' GROUP BY 1, 2) told
                        CROSS JOIN LATERAL ({$ticket} OFFSET 0) ticket
                        CROSS JOIN LATERAL (
                              SELECT min(one.since) FILTER (WHERE NOT one.named) AS since, min(one.since) FILTER (WHERE ticket.done >= one.since) AS ticket_since
                                FROM unnest(told.created, told.since, told.named, told.named_from) AS one (created_at, since, named, named_from)
                               WHERE ticket.created_at <= one.created_at AND one.since <= ticket.till AND (NOT one.named OR ticket.done <= one.named_from
                                    OR (ticket.reopened AND (ticket.closed_at < one.since) IS NOT TRUE))) started) both_ways
                 GROUP BY 1, 2, 3, 4),
            own AS MATERIALIZED (
                SELECT span.tenant_id, span.conversation_id, one.message_id, one.id,
                       CASE WHEN one.created_at <@ span.during THEN true
                            WHEN one.created_at > lower(span.during) OR span.turned IS NOT NULL
                            THEN (SELECT about.span && span.during OR EXISTS (SELECT 1 FROM unnest(span.turned) AS a_case (span) WHERE a_case.span <@ about.span)
                                    FROM (SELECT tstzrange({$this->since('one')}, one.created_at, '[]') AS span OFFSET 0) about) END AS inside
                  FROM (SELECT chat.tenant_id, chat.conversation_id, range_agg(tstzrange(cases.since, cases.till, '[]')) FILTER (WHERE cases.since <= cases.till) AS during,
                               array_agg(tstzrange(cases.till, cases.since, '[]')) FILTER (WHERE cases.since > cases.till) AS turned
                          FROM chat LEFT JOIN cases USING (tenant_id, conversation_id) GROUP BY 1, 2) span
                 CROSS JOIN LATERAL (
                       SELECT seen.id, seen.tenant_id, seen.message_id, seen.created_at FROM ai_decisions seen
                        WHERE seen.tenant_id = span.tenant_id AND seen.conversation_id = span.conversation_id AND ({$among('seen')}) OFFSET 0) one)
            SELECT coalesce(jsonb_object_agg(hidden.id, 1), '{}') FROM (
                SELECT id FROM own WHERE inside
                UNION ALL
                SELECT id FROM (SELECT id, bool_or(tells) OVER (PARTITION BY tenant_id, conversation_id, message_id) AS same_message
                                  FROM (SELECT tenant_id, conversation_id, message_id, id, false AS tells FROM own WHERE message_id IS NOT NULL
                                        UNION ALL SELECT tenant_id, conversation_id, message_id, NULL, true FROM told) mixed) message
                 WHERE id IS NOT NULL AND same_message
                UNION ALL
                SELECT one.id FROM (
                       SELECT tenant_id, ticket_id, min(since) AS since
                         FROM (SELECT tenant_id, ticket_id, since FROM told WHERE ticket_id IS NOT NULL UNION ALL SELECT tenant_id, ticket_id, ticket_since FROM cases) pair
                        GROUP BY 1, 2) ticket CROSS JOIN LATERAL (
                       SELECT seen.id FROM ai_decisions seen WHERE seen.tenant_id = ticket.tenant_id AND seen.ticket_id = ticket.ticket_id AND seen.created_at >= ticket.since AND ({$among('seen')}) OFFSET 0) one
            ) hidden), {$as}.id::text))";
    }

    /**
     * The time of the message a row is about; its own time when it names none. The queue may write rows late and in
     * another order, the message does not move. The months around the row are asked first: messages has a part for each
     * month, and a look into all of them is dear.
     *
     * @param  literal-string  $as
     * @return literal-string
     */
    private function since(string $as): string
    {
        $message = "SELECT min(m.created_at) FROM messages m WHERE m.tenant_id = {$as}.tenant_id AND m.id = {$as}.message_id";

        return "CASE WHEN {$as}.message_id IS NULL THEN {$as}.created_at ELSE least({$as}.created_at, coalesce(
                ({$message} AND m.created_at BETWEEN {$as}.created_at - interval '7 days' AND {$as}.created_at), ({$message}))) END";
    }

    /**
     * A merge closes the source, but the work goes on in the ticket it was merged into (Doc 06 FR-20, EC-03): the end is
     * that of the last ticket of the chain, and never before the merge itself. 32 is the limit of MergeChain; a chain without an end counts as not ended.
     *
     * @param  literal-string  $as
     * @return literal-string
     */
    private function end(string $as): string
    {
        return "(CASE WHEN {$as}.merged_into IS NOT NULL THEN greatest({$as}.last_status_changed_at, coalesce((
                WITH RECURSIVE chain AS (
                    SELECT t.status, t.last_status_changed_at, t.merged_into, 1 AS hop FROM tickets t WHERE t.tenant_id = {$as}.tenant_id AND t.id = {$as}.merged_into
                    UNION ALL
                    SELECT t.status, t.last_status_changed_at, t.merged_into, chain.hop + 1 FROM chain JOIN tickets t ON t.tenant_id = {$as}.tenant_id AND t.id = chain.merged_into WHERE chain.hop < 32)
                SELECT CASE WHEN chain.status IN ('closed', 'spam') THEN chain.last_status_changed_at END FROM chain WHERE chain.merged_into IS NULL), 'infinity'))
            WHEN {$as}.status IN ('closed', 'spam') THEN {$as}.last_status_changed_at ELSE 'infinity' END)";
    }

    /**
     * RgOverride writes a second row for its handover; that one is the only classify_message row with the action
     * "handoff". The bot may hand over for this reason too. "policy" is the answer of the rule on the day of the row, so
     * a new threshold moves no old row. ReduceAiDecisionPayloads clears it after 30 days: then the platform's default
     * (Thresholds) decides, a fixed number for the same cause.
     *
     * @param  literal-string  $as
     * @return literal-string
     */
    private function tells(string $as): string
    {
        return "{$as}.action = 'rg_override' OR {$as}.intent = 'rg_risk'
             OR ({$as}.task = 'classify_message' AND {$as}.action = 'handoff')
             OR {$as}.response_payload->>'policy' = 'rg_override'
             OR 'rg_risk' IN ({$as}.response_payload->>'handoff_reason', {$as}.response_payload->>'model_reason', {$as}.response_payload->>'intent')
             OR ({$as}.response_payload IS NULL AND {$as}.rg_risk >= 0.8)";
    }
}
