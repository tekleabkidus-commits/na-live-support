<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Selection;

use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Realtime\ViewHash;
use App\Domain\Inbox\Views\QueueViews;
use App\Domain\Inbox\Views\SavedViewFilters;
use App\Domain\Inbox\Views\ViewVariants;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Bulk\BulkOperation;
use App\Domain\Tickets\Storage\TicketScope;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * T-05 (S07 step 7): "select all in view" mints a SERVER-SIDE selection —
 * view key + filter snapshot + the TRUE count at mint time — consumed by
 * Doc 06's bulk machinery. The proofs the plan ordered BEFORE any bulk
 * wiring, and their sabotages:
 *
 *  - USER-BOUND (SEC-06): only the minting user executes; anyone else gets
 *    the same silent not-found (C-10).
 *  - SINGLE-USE (SEC-06): the consumed_at latch is claimed atomically
 *    (UPDATE … WHERE consumed_at IS NULL — the column grant allows exactly
 *    that latch); a second execute refuses. Sabotage #4 drops the WHERE and
 *    the reuse proof goes red.
 *  - EXECUTION-TIME RESOLUTION + DRIFT REPORT: ids resolve from the CURRENT
 *    view membership at execute, never from a mint-time list; the report
 *    carries what left ("N items left the view and were skipped") — EC-02's
 *    tray renders this server truth.
 *  - THE DOC 06 CAP: chunks of BulkOperation::MAX_ITEMS (200, FR-25's
 *    number) per submitted batch — EC-05's 1k intent becomes queued batches
 *    (the drawer's data; the per-tenant concurrency cap of 1 serializes
 *    them). Sabotage #3 removes the chunking and Doc 06's own bulk-limit
 *    refusal turns the EC-05 golden red.
 */
final class SelectionTokens
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ViewZsets $zsets,
        private readonly BulkOperation $bulk,
        private readonly TicketScope $scope,
        private readonly ViewHash $viewHash,
        private readonly ViewVariants $variants,
        private readonly QueueViews $queues,
        private readonly WaitingSets $waitingSets,
    ) {}

    /**
     * The members of the named view this person may see (Doc 07 BR-03 for the count,
     * Doc 03 FR-03 for the action), inside the filter bar's filters when it is in use (FR-24).
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function members(User $user, string $view, array $filters): array
    {
        if (str_starts_with($view, 'queue:')) {
            return $this->waiting($user, substr($view, 6), $filters);
        }

        $saved = $this->savedFilters($view);
        $key = $this->storedKey($user, $view, $saved);
        if ($key === null) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $this->zsets->allIds($key);
        $ofTheViewer = SavedViewFilters::ofTheViewer($saved ?? []);
        if ($ofTheViewer !== []) {
            // What the stored set cannot say for this person. That set can be every ticket, so its ids are not sent.
            /** @var list<string> $theirs */
            $theirs = SavedViewFilters::sql(DB::table('ticket_list_items as li'), $ofTheViewer, $user->identifier())->pluck('li.ticket_id')->all();
            $ids = array_values(array_intersect($ids, $theirs));
        }
        if ($filters !== []) {
            /** @var list<string> $shown */
            $shown = SavedViewFilters::sql(DB::table('ticket_list_items as li'), $filters, $user->identifier())->whereIn('li.ticket_id', $ids)->pluck('li.ticket_id')->all();
            $ids = array_values(array_intersect($ids, $shown));
        }

        return $this->scope->visibleIds($user, $ids);
    }

    /**
     * A queue view shows what waits in the queue (Doc 07 FR-05), to its members only, and the filter bar
     * changes nothing there. So with a filter nothing is taken: more than the person asked for would be wrong.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function waiting(User $user, string $queueId, array $filters): array
    {
        if ($filters !== [] || ! Str::isUuid($queueId) || ! $this->queues->isMember($user, $queueId)) {
            return [];
        }

        // The set can still name a ticket that a person took, moved or closed: the ticket's own row decides.
        $waiting = DB::table('tickets')->where('queue_id', $queueId)->whereNull('assignee_id')
            ->whereIn('status', TicketStatus::openFamily())
            ->whereIn('id', $this->waitingSets->head($queueId, 0)) // 0: to the end
            ->pluck('id')->all();

        /** @var list<string> $waiting */
        return $this->scope->visibleIds($user, $waiting);
    }

    /** @return array<string, mixed>|null */
    private function savedFilters(string $view): ?array
    {
        $savedId = str_starts_with($view, 'saved:') ? substr($view, 6) : '';
        $raw = Str::isUuid($savedId)
            ? DB::table('inbox_saved_views')->where('id', $savedId)->whereNull('deleted_at')->value('filters')
            : null;
        if (! is_string($raw)) {
            return null;
        }
        /** @var array<string, mixed> $filters */
        $filters = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

        return $filters;
    }

    /**
     * The browser sends the NAME of a view; the stored key is derived here for this person,
     * exactly as the list itself does (ListController). Anything else is no view: null.
     *
     * @param  array<string, mixed>|null  $filters  the saved view's own; null when it is none
     */
    private function storedKey(User $user, string $view, ?array $filters): ?string
    {
        if ($filters !== null) {
            $key = $this->viewHash->savedZsetKeyForViewer(substr($view, 6), $user);
        } elseif (in_array($view, [...ViewHash::PER_USER_VIEWS, ...ViewHash::SHARED_VIEWS], true)) {
            $key = $this->viewHash->zsetKeyForViewer($view, $user);
        } else {
            return null;
        }

        if (! str_contains($key, ':scope:')) {
            return $key;
        }
        [$base, $signature] = explode(':scope:', $key, 2);

        return $this->variants->ensure($base, $signature, $filters);
    }

    /**
     * @param  array<string, mixed>  $filterSnapshot
     * @return array{id: string, count: int, open_windows: int}
     */
    public function mint(User $user, string $view, array $filterSnapshot = []): array
    {
        if (! SavedViewFilters::validate($filterSnapshot)) {
            throw new DomainException('view_filters_invalid');
        }
        $ids = $this->members($user, $view, $filterSnapshot);
        $count = count($ids);
        if ($count === 0) {
            throw new DomainException('empty_selection');
        }

        $id = (string) Str::uuid7();
        DB::table('inbox_selection_tokens')->insert([
            'id' => $id,
            'tenant_id' => $this->context->tenantId(),
            'user_id' => $user->identifier(),
            'view_hash' => $view,
            'filter_snapshot' => json_encode($filterSnapshot, JSON_THROW_ON_ERROR),
            'item_count' => $count,
        ]);

        // C16's drawn consequence line ("Customers on 41 of these still have
        // an open reply window") — SERVER truth at mint, compared in DB time
        // (C-11): the client never derives window state.
        $openWindows = DB::table('ticket_list_items')
            ->whereIn('ticket_id', $ids)
            ->whereRaw('window_expires_at > clock_timestamp()')
            ->count();

        return ['id' => $id, 'count' => $count, 'open_windows' => $openWindows];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{resolved: int, skipped: int, bulk_job_ids: list<string>}
     */
    public function execute(User $user, string $tokenId, string $action, array $params = []): array
    {
        /** @var object{id: string, user_id: string, view_hash: string, filter_snapshot: string, item_count: int}|null $token */
        $token = DB::table('inbox_selection_tokens')->where('id', $tokenId)->first();

        // SEC-06 user binding — a foreign token answers exactly like a
        // missing one (C-10: no existence probing).
        if ($token === null || $token->user_id !== $user->identifier()) {
            throw new DomainException('token_not_found');
        }

        // Asked before the claim: a refused destination does not use up the selection.
        $this->bulk->assertParams($action, $params);

        // SEC-06 single-use: claim the latch atomically; losing the race (or
        // re-presenting a consumed token) refuses. Sabotage #4's target.
        $claimed = DB::table('inbox_selection_tokens')
            ->where('id', $tokenId)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => DB::raw('clock_timestamp()')]);
        if ($claimed !== 1) {
            throw new DomainException('token_consumed');
        }

        // T-05: resolve at EXECUTION from the live view — membership drift
        // since minting is REPORTED, never silently absorbed.
        /** @var array<string, mixed> $filters */
        $filters = json_decode($token->filter_snapshot, true, 16, JSON_THROW_ON_ERROR);
        $currentIds = $this->members($user, $token->view_hash, $filters);
        $resolved = count($currentIds);
        $skipped = max(0, $token->item_count - $resolved);

        // EC-05: chunk per the Doc 06 cap — each batch is a first-class
        // ticket_bulk_jobs row (the queued-batches drawer subscribes to each).
        $boundTenant = $this->context->tenantId();
        $jobIds = [];
        foreach (array_chunk($currentIds, BulkOperation::MAX_ITEMS) as $chunk) {
            $jobIds[] = $this->bulk->submit($user, $action, $chunk, $params);

            // GUARDED RESTORE (the sync-driver middleware semantics, the
            // session's SECOND sighting of it — the sighting that produced
            // ruling A-35): under queue=sync, TicketBulkJob runs INLINE inside
            // submit() and BindTenantContextToJob used to CLEAR the ambient
            // binding in its finally instead of restoring the caller's. A-35
            // made the middleware restore-what-you-found, so this branch is
            // now unreachable in practice — it REMAINS as defense in depth
            // per A-35 condition (4). Production (redis queues) never enters
            // it either way.
            if ($this->context->tenantIdOrNull() === null) {
                $this->context->bind($boundTenant, ResolutionSource::StaffSession);
                app(RlsSession::class)->set($boundTenant);
            }
        }

        return ['resolved' => $resolved, 'skipped' => $skipped, 'bulk_job_ids' => $jobIds];
    }
}
