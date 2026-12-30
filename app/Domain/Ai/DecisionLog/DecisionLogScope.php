<?php

declare(strict_types=1);

namespace App\Domain\Ai\DecisionLog;

use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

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
     * older rows went to everybody.
     */
    public function bell(User $viewer): Builder
    {
        $rows = DB::table('inbox_notifications as n')->where('n.user_id', $viewer->identifier());

        return $this->seesRgSums($viewer) ? $rows
            : $rows->whereRaw("NOT (n.category = 'notify.ai.anomaly' AND (coalesce(n.payload->>'intent', '') = 'rg_risk' OR coalesce(n.payload->>'readers', '') = 'with_rg_key'))");
    }

    /** @param literal-string $as the name ai_decisions has in the query */
    public function constrain(Builder $query, User $viewer, string $as = 'ai_decisions', bool $page = false): Builder
    {
        if (! $this->seesAll($viewer)) {
            foreach (['conversation_id' => 'conversation_id', 'ticket_id' => 'id'] as $column => $ofTicket) {
                $query->where(fn (Builder $row) => $row->whereNull("{$as}.{$column}")
                    ->orWhereIn("{$as}.{$column}", $this->tickets->query($viewer)->select($ofTicket)->toBase()));
            }
        }

        return $this->seesRg($viewer) ? $query : $this->withoutRg($query, $as, $page);
    }

    /** @param literal-string $as */
    public function withoutRg(Builder $query, string $as = 'ai_decisions', bool $page = false): Builder
    {
        return $query->whereRaw($this->rgAbsent($as, $page));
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
     * The condition "this row belongs to no such case", for a query written by hand. The answer is the same with and
     * without $page. A page of some newest rows ($page) is fast when each row looks for itself (OFFSET 0 keeps it so);
     * a number over many rows is fast when PostgreSQL joins the two sides, so the two looks stand side by side.
     *
     * @param  literal-string  $as
     * @return literal-string
     */
    public function rgAbsent(string $as, bool $page = false): string
    {
        $perRow = $page ? 'OFFSET 0' : '';
        $named = "ai_decisions named WHERE named.tenant_id = near.tenant_id AND named.conversation_id = near.conversation_id AND named.message_id = near.message_id
                   AND named.ticket_id IS NOT NULL AND ({$this->tells('named')})";
        $own = "(SELECT min(t.created_at) FROM tickets t WHERE t.tenant_id = near.tenant_id AND t.id IN (SELECT named.ticket_id FROM {$named}))";
        $done = "coalesce(its.resolved_at, CASE WHEN its.status IN ('closed', 'spam') THEN its.last_status_changed_at ELSE 'infinity' END)";

        // IS NOT TRUE: a row with empty fields tells nothing. A closed ticket keeps closed_at when it is opened again, so
        // the end is asked of the status. When the chat had an open ticket already, no row names it: then "its"
        // finds it from the row of the override.
        // A row that names only the ticket of a case (a review) belongs to it too, also when no row names that ticket. A
        // ticket that was already resolved at the message is not one of them. When the first ticket is done, the case may
        // get one of its own; the first one stays a ticket of the case. A reopening clears resolved_at: then it stays too,
        // unless closed_at, which a reopening keeps, is before the message.
        return "(({$this->tells($as)}) IS NOT TRUE
            AND NOT EXISTS (
                SELECT 1 FROM ai_decisions near
                 WHERE near.tenant_id = {$as}.tenant_id AND near.conversation_id = {$as}.conversation_id
                   AND ({$this->tells('near')})
                   AND (near.message_id = {$as}.message_id
                        OR ({$as}.created_at >= {$this->since('near')} AND EXISTS (
                            SELECT 1 FROM tickets its
                             WHERE its.tenant_id = near.tenant_id AND its.conversation_id = near.conversation_id
                               AND (its.id = near.ticket_id
                                    OR (near.action = 'rg_override' AND its.created_at <= near.created_at AND {$this->since('near')} <= {$this->end('its')}
                                        AND NOT EXISTS (
                                            SELECT 1 FROM ai_decisions named
                                             WHERE named.tenant_id = near.tenant_id AND named.conversation_id = near.conversation_id
                                               AND named.message_id = near.message_id AND named.ticket_id IS NOT NULL AND ({$this->tells('named')}))))
                               AND (its.id = {$as}.ticket_id OR {$this->since($as)} <= {$this->end('its')}))))
                 {$perRow})
            AND NOT EXISTS (
                SELECT 1 FROM ai_decisions near
                 WHERE near.tenant_id = {$as}.tenant_id AND near.ticket_id = {$as}.ticket_id
                   AND ({$this->tells('near')}) AND {$as}.created_at >= {$this->since('near')}
                 {$perRow})
            AND NOT EXISTS (
                SELECT 1 FROM ai_decisions near JOIN tickets its ON its.tenant_id = near.tenant_id AND its.conversation_id = near.conversation_id
                 WHERE its.tenant_id = {$as}.tenant_id AND its.id = {$as}.ticket_id AND near.action = 'rg_override'
                   AND {$as}.created_at >= {$this->since('near')} AND its.created_at <= near.created_at AND {$this->since('near')} <= {$this->end('its')}
                   AND {$done} >= {$this->since('near')}
                   AND (NOT EXISTS (SELECT 1 FROM {$named}) OR {$done} <= {$own}
                        OR (its.reopened_count > 0 AND (its.closed_at < {$this->since('near')}) IS NOT TRUE))
                 {$perRow}))";
    }

    /**
     * The time of the message a row is about; its own time when it names none. The queue may write rows late and in
     * another order, the message does not move.
     *
     * @param  literal-string  $as
     * @return literal-string
     */
    private function since(string $as): string
    {
        return "coalesce((SELECT min(m.created_at) FROM messages m WHERE m.tenant_id = {$as}.tenant_id AND m.id = {$as}.message_id), {$as}.created_at)";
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
