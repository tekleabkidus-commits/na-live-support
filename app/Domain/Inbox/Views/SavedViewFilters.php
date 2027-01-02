<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Views;

use App\Domain\Inbox\ReadModels\ReadMarkers;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * FR-06's filter set, defined ONCE in the two executable forms the read-model
 * architecture demands (the SystemViews discipline applied to saved views):
 *
 *   - sql():     the materializer/checker/rebuild form over ticket_list_items
 *   - matches(): the projector's per-row form (incremental patching)
 *
 * The CLOSED key set (FR-06's own list): status[], priority[], department_id,
 * queue_id, assignee_id ('unassigned' sentinel for ∅), tags[] (any overlap),
 * language, channel, has_draft, created_from/created_to,
 * updated_from/updated_to. `has_draft` is VIEWER-RELATIVE (Doc 04 drafts are
 * per user). A saved view's stored set is one for many people, so it holds the
 * tickets of all the OTHER filters; every read (list, number, "select all")
 * then asks this one for the person who looks, and so does the filter bar (FR-24).
 */
final class SavedViewFilters
{
    public const KEYS = [
        'status', 'priority', 'department_id', 'queue_id', 'assignee_id',
        'tags', 'language', 'channel', 'has_draft',
        'created_from', 'created_to', 'updated_from', 'updated_to',
    ];

    /** @param array<string, mixed> $filters */
    public static function validate(array $filters): bool
    {
        if (array_diff(array_keys($filters), self::KEYS) !== []) {
            return false;
        }

        // Types are part of the closed contract: list-of-strings for the
        // array keys, scalar strings elsewhere, bool for has_draft.
        foreach ($filters as $key => $value) {
            $ok = match ($key) {
                'status', 'priority', 'tags' => is_array($value) && $value === array_values(array_filter($value, is_string(...))),
                'has_draft' => is_bool($value),
                default => is_string($value) && $value !== '',
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * The part of a saved view that its stored set cannot hold: it depends on who looks.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function ofTheViewer(array $filters): array
    {
        return array_intersect_key($filters, ['has_draft' => true]);
    }

    /** A validated string value (validate() enforces; this makes the contract explicit). */
    private static function str(mixed $value): string
    {
        if (! is_string($value)) {
            throw new \InvalidArgumentException('saved-view filter value escaped validation — not a string');
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (! is_array($value)) {
            throw new \InvalidArgumentException('saved-view filter value escaped validation — not a list');
        }

        return array_values(array_map(static fn (mixed $v): string => self::str($v), $value));
    }

    /**
     * The SQL form over ticket_list_items (aliased li).
     *
     * @param  array<string, mixed>  $filters
     * @param  string|null  $viewerId  the person who filters; null for a set that is stored for many
     */
    public static function sql(Builder $query, array $filters, ?string $viewerId = null): Builder
    {
        if (isset($filters['has_draft']) && $viewerId !== null) {
            // Nobody learns here that a colleague is writing: only the viewer's own rows are read.
            $mine = ReadMarkers::openDrafts($viewerId)->whereColumn('message_drafts.conversation_id', 'li.conversation_id');
            $query->addWhereExistsQuery($mine->selectRaw('1'), not: $filters['has_draft'] === false);
        }
        if (isset($filters['status']) && is_array($filters['status'])) {
            $query->whereIn('li.status', self::strings($filters['status']));
        }
        if (isset($filters['priority']) && is_array($filters['priority'])) {
            $query->whereIn('li.priority', self::strings($filters['priority']));
        }
        if (isset($filters['department_id'])) {
            $query->where('li.department_id', self::str($filters['department_id']))
                ->whereNotExists(fn (Builder $shielded): Builder => self::inShieldedQueue($shielded)->whereColumn('placed.id', 'li.ticket_id'));
        }
        if (isset($filters['queue_id'])) {
            $query->where('li.queue_id', self::str($filters['queue_id']));
        }
        if (isset($filters['assignee_id'])) {
            $filters['assignee_id'] === 'unassigned'
                ? $query->whereNull('li.assignee_id')
                : $query->where('li.assignee_id', self::str($filters['assignee_id']));
        }
        if (isset($filters['tags']) && is_array($filters['tags']) && $filters['tags'] !== []) {
            // jsonb ?| — any overlap with the filter's tag list. WRITTEN ??|:
            // a bare ? in Laravel raw SQL is a PDO placeholder under native
            // prepares — CI run 31465925984 caught the binding being eaten
            // ("li.tags {vip}| ?::text[]") while local emulated prepares
            // masked it. ?? is the framework's documented escape.
            $query->whereRaw('li.tags ??| ?::text[]', ['{'.implode(',', self::strings($filters['tags'])).'}']);
        }
        if (isset($filters['language'])) {
            $query->where('li.language', self::str($filters['language']));
        }
        if (isset($filters['channel'])) {
            $query->where('li.channel', self::str($filters['channel']));
        }
        if (isset($filters['created_from'])) {
            $query->where('li.ticket_created_at', '>=', self::str($filters['created_from']));
        }
        if (isset($filters['created_to'])) {
            $query->where('li.ticket_created_at', '<=', self::str($filters['created_to']));
        }
        if (isset($filters['updated_from'])) {
            $query->where('li.last_activity_at', '>=', self::str($filters['updated_from']));
        }
        if (isset($filters['updated_to'])) {
            $query->where('li.last_activity_at', '<=', self::str($filters['updated_to']));
        }

        return $query;
    }

    /**
     * The per-row form — MUST agree with sql(); ReplayCounting/NFR-07-style
     * equality between the two is asserted in SavedViewsTest.
     *
     * @param  array<string, mixed>  $filters
     * @param  object{ticket_id: string, status: string, priority: string, department_id: string|null, queue_id: string|null, assignee_id: string|null, language: string|null, channel: string, tags: string, ticket_created_at: string, last_activity_at: string}  $row
     */
    public static function matches(array $filters, object $row): bool
    {
        if (isset($filters['status']) && ! in_array($row->status, self::strings($filters['status']), true)) {
            return false;
        }
        if (isset($filters['priority']) && ! in_array($row->priority, self::strings($filters['priority']), true)) {
            return false;
        }
        if (isset($filters['department_id']) && ($row->department_id !== self::str($filters['department_id'])
            || self::inShieldedQueue(DB::query())->where('placed.id', $row->ticket_id)->exists())) {
            return false;
        }
        if (isset($filters['queue_id']) && $row->queue_id !== self::str($filters['queue_id'])) {
            return false;
        }
        if (isset($filters['assignee_id'])) {
            if ($filters['assignee_id'] === 'unassigned' ? $row->assignee_id !== null : $row->assignee_id !== self::str($filters['assignee_id'])) {
                return false;
            }
        }
        if (isset($filters['tags']) && is_array($filters['tags']) && $filters['tags'] !== []) {
            /** @var list<string> $rowTags */
            $rowTags = json_decode($row->tags, true, 8, JSON_THROW_ON_ERROR);
            if (array_intersect(self::strings($filters['tags']), $rowTags) === []) {
                return false;
            }
        }
        if (isset($filters['language']) && $row->language !== self::str($filters['language'])) {
            return false;
        }
        if (isset($filters['channel']) && $row->channel !== self::str($filters['channel'])) {
            return false;
        }
        if (isset($filters['created_from']) && strcmp($row->ticket_created_at, self::str($filters['created_from'])) < 0) {
            return false;
        }
        if (isset($filters['created_to']) && strcmp($row->ticket_created_at, self::str($filters['created_to'])) > 0) {
            return false;
        }
        if (isset($filters['updated_from']) && strcmp($row->last_activity_at, self::str($filters['updated_from'])) < 0) {
            return false;
        }
        if (isset($filters['updated_to']) && strcmp($row->last_activity_at, self::str($filters['updated_to'])) > 0) {
            return false;
        }

        return true;
    }

    /**
     * Doc 08 BR-03: a saved view is one list for everybody it is shared with, so a filter by department
     * never says which tickets wait for the gambling-help team. That team has its own queue view.
     */
    private static function inShieldedQueue(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('tickets as placed')->join('queues as pq', 'pq.id', '=', 'placed.queue_id')->where('pq.is_rg', true);
    }
}
