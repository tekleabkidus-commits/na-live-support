<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Domain\Customers\Rg\RgFlagService;
use App\Domain\Customers\Rollups\CustomerRollups;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Uid\UuidV7;

/**
 * FR-11/FR-12's merge, ONE DATABASE TRANSACTION (ADR 0044), so the pair is NEVER left half-merged
 * (FS-02): everybody else sees the two profiles as they were, or merged. Whatever goes wrong on the way
 * — an error, a killed process, a lost connection — the database takes all of it back by itself.
 *
 * The locks, their order, the limits and the tries are ProfileTransaction's; the plan is made after the locks.
 *
 * The SNAPSHOT holds the full re-pointing map (every conversation/ticket/note/identity id, the field diff
 * with chosen values, the survivor's pre-merge values, the merged row whole, the linked_work flags):
 * AC-03's byte-identical undo is only reachable if this payload is exhaustive. undone_at is the one
 * app-updatable column (the countersigned grant); only the undo sets it.
 *
 * The steps still run in batches of 500; their progress messages leave after the COMMIT, all together.
 *
 * FR-12's linked_work flags are applied at FINALIZE through a COLUMN write +
 * NotesWriter::addSystemNote (Doc 06's public system-note door) — linked_work
 * is not a status, so the sole-status-writer law is untouched and the
 * escalation-#4 forecast RESOLVES TO CONSUMPTION: no Doc 06 file edited.
 *
 * PINNED-NOTE COLLISION (the union's one conflict): notes always union, but
 * one pin per customer is a partial-unique FACT — when both sides carry a
 * pinned note the SURVIVOR's pin wins and the merged one arrives unpinned
 * (recorded in the snapshot for byte-identical undo).
 *
 * SEC-02: reason MANDATORY (the B4-S04 frames draw no reason input — a
 * design-vs-document divergence filed for step 11's frame mapping; the
 * document wins here and now).
 */
final class CustomerMerge
{
    private const CHUNK = 500;

    private const STEPS = ['conversations', 'tickets', 'notes_files', 'customer_identities'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly MergePlan $planner,
        private readonly CustomerRollups $rollups,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly RealtimePusher $realtime,
        private readonly RgFlagService $rg,
        private readonly MergeLock $lock,
        private readonly ProfileTransaction $transaction,
    ) {}

    /**
     * @param  array<string, 'survivor'|'merged'>  $fieldChoices  per-field pick (FR-11 step 2)
     * @param  callable(string): void|null  $onChunk  test/chaos hook + progress seam
     * @return string the snapshot id
     */
    public function execute(string $survivorId, string $mergedId, array $fieldChoices, string $reason, string $actorId, ?callable $onChunk = null): string
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('a merge requires a reason (SEC-02)');
        }

        return $this->lock->hold([$survivorId, $mergedId], fn (): string => $this->run($survivorId, $mergedId, $fieldChoices, $reason, $actorId, $onChunk));
    }

    /**
     * @param  array<string, 'survivor'|'merged'>  $fieldChoices
     * @param  callable(string): void|null  $onChunk
     */
    private function run(string $survivorId, string $mergedId, array $fieldChoices, string $reason, string $actorId, ?callable $onChunk): string
    {
        $snapshotId = (string) new UuidV7;
        $this->transaction->run(
            [$survivorId, $mergedId],
            $mergedId,
            fn () => $this->merge($snapshotId, $survivorId, $mergedId, $fieldChoices, $reason, $actorId, $onChunk),
            static fn (): bool => DB::table('customer_merge_snapshots')->where('id', $snapshotId)->exists(),
        );

        // The merge IS saved: from here on nothing turns it into an error. RollupConsumer computes the
        // counters again from customer.merged.
        rescue(fn () => $this->rollups->recompute($survivorId));
        foreach (self::STEPS as $step) { // NFR-02's progress: over user.{requester}, Doc 04's one door
            rescue(fn () => $this->realtime->toUser($actorId, 'customer.merge.progress', ['chunk' => $step]));
        }

        return $snapshotId;
    }

    /**
     * @param  array<string, 'survivor'|'merged'>  $fieldChoices
     * @param  callable(string): void|null  $onChunk
     */
    private function merge(string $snapshotId, string $survivorId, string $mergedId, array $fieldChoices, string $reason, string $actorId, ?callable $onChunk): void
    {
        $plan = $this->planner->build($survivorId, $mergedId);
        [$survivorId, $mergedId] = [$plan['survivor']->id, $plan['merged']->id];

        // Resolve the field choices against the live diff.
        $applied = [];
        foreach ($plan['field_diff'] as $field => $pair) {
            $choice = $fieldChoices[$field] ?? 'survivor';
            $applied[$field] = $choice === 'merged' ? $pair['merged'] : $pair['survivor'];
        }

        // The merged side's pinned note arrives unpinned when the survivor
        // already holds a pin (partial-unique physics; snapshot records it).
        /** @var string|null $mergedPinned */
        $mergedPinned = DB::table('customer_notes')->where('customer_id', $mergedId)->where('pinned', true)->value('id');
        $survivorPinned = DB::table('customer_notes')->where('customer_id', $survivorId)->where('pinned', true)->exists();
        $unpinOnMove = ($mergedPinned !== null && $survivorPinned) ? $mergedPinned : null;

        $payload = [
            'requested_by' => $actorId,
            'reason' => $reason,
            'applied_fields' => $applied,
            'survivor_before' => [
                'display_name' => $plan['survivor']->display_name,
                'language' => $plan['survivor']->language,
                'language_source' => $plan['survivor']->language_source,
                'country' => $plan['survivor']->country,
                'country_source' => $plan['survivor']->country_source,
                'tags' => $plan['survivor']->tags,
            ],
            'merged_row' => (array) $plan['merged'],
            'moved' => [
                'conversations' => $plan['conversations'],
                'tickets' => $plan['tickets'],
                'notes' => $plan['notes'],
                'identities' => $plan['identities'],
            ],
            'linked_work_flagged' => $plan['linked_work_to_flag'],
            'unpinned_note' => $unpinOnMove,
            'tags_union' => $plan['tags_union'],
        ];

        DB::table('customer_merge_snapshots')->insert([
            'id' => $snapshotId,
            'tenant_id' => $this->context->tenantId(),
            'survivor_id' => $survivorId,
            'merged_id' => $mergedId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'expires_at' => DB::raw("clock_timestamp() + interval '30 days'"),
        ]);

        $this->repoint('conversations', $plan['conversations'], $survivorId, $onChunk);
        $this->repoint('tickets', $plan['tickets'], $survivorId, $onChunk);
        if ($unpinOnMove !== null) {
            DB::table('customer_notes')->where('id', $unpinOnMove)->update(['pinned' => false, 'updated_at' => now()]);
        }
        if ($plan['notes'] !== []) {
            DB::table('customer_notes')->whereIn('id', $plan['notes'])->update(['customer_id' => $survivorId]);
        }
        // Files ride their conversations (media hangs off messages) — the conversations step already
        // carried them (T-03's "files/notes" slot, stated).
        $this->stepDone('notes_files', $onChunk);
        $this->repoint('customer_identities', $plan['identities'], $survivorId, $onChunk);

        $this->finalize($snapshotId, $survivorId, $mergedId, $plan, $applied, $reason, $actorId);
    }

    /**
     * The undo's restoration (UnmergeCustomer), over the snapshot lists; stamps undone_at; NO audit,
     * NO rollups — the caller owns attribution and recompute.
     *
     * @return object{id: string, survivor_id: string, merged_id: string, payload: string, created_at: string}|null
     */
    public function restore(string $snapshotId): ?object
    {
        /** @var object{id: string, survivor_id: string, merged_id: string, payload: string, created_at: string}|null $snapshot */
        $snapshot = DB::table('customer_merge_snapshots')->where('id', $snapshotId)->first(['id', 'survivor_id', 'merged_id', 'payload', 'created_at']);
        if ($snapshot === null) {
            return null;
        }
        /** @var array{moved: array{conversations: list<string>, tickets: list<string>, notes: list<string>, identities: list<string>}, linked_work_flagged: list<string>, unpinned_note: ?string, survivor_before: array<string, mixed>} $payload */
        $payload = json_decode($snapshot->payload, true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($snapshot, $payload): void {
            // One pin for a profile (partial-unique physics). The note that the merge unpinned comes back as the
            // pinned one (AC-03); otherwise a pinned note that comes home. Any other pin that would stand beside
            // it is taken off: one set on a moved note since, or one set on the merged-away profile from a page
            // that was still open. The notes themselves stay.
            $pin = $payload['unpinned_note'] ?? DB::table('customer_notes')->whereIn('id', $payload['moved']['notes'])
                ->where('customer_id', $snapshot->survivor_id)->where('pinned', true)->value('id');
            if ($pin !== null) {
                DB::table('customer_notes')->where('pinned', true)->where('id', '<>', $pin)
                    ->where(static fn (Builder $note) => $note->where('customer_id', $snapshot->merged_id)->orWhereIn('id', $payload['moved']['notes']))
                    ->update(['pinned' => false, 'updated_at' => now()]);
            }
            foreach ([['conversations', 'conversations'], ['tickets', 'tickets'], ['customer_notes', 'notes'], ['customer_identities', 'identities']] as [$table, $key]) {
                foreach (array_chunk($payload['moved'][$key], self::CHUNK) as $ids) {
                    DB::table($table)->whereIn('id', $ids)->where('customer_id', $snapshot->survivor_id)->update(['customer_id' => $snapshot->merged_id]);
                }
            }
            if ($payload['linked_work_flagged'] !== []) {
                DB::table('tickets')->whereIn('id', $payload['linked_work_flagged'])->update(['linked_work' => false]);
            }
            if (($payload['unpinned_note'] ?? null) !== null) {
                DB::table('customer_notes')->where('id', $payload['unpinned_note'])->update(['pinned' => true]);
            }
            DB::table('customers')->where('id', $snapshot->survivor_id)->update($payload['survivor_before']);
            DB::table('customers')->where('id', $snapshot->merged_id)->update(['merged_into_id' => null]);
            DB::table('customer_merge_snapshots')->where('id', $snapshot->id)->update(['undone_at' => DB::raw('clock_timestamp()')]);
        });

        return $snapshot;
    }

    /**
     * @param  'conversations'|'tickets'|'customer_identities'  $table
     * @param  list<string>  $ids
     */
    private function repoint(string $table, array $ids, string $survivorId, ?callable $onChunk): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $batch) {
            DB::table($table)->whereIn('id', $batch)->update(['customer_id' => $survivorId]);
        }
        $this->stepDone($table, $onChunk);
    }

    /** @param value-of<self::STEPS> $name */
    private function stepDone(string $name, ?callable $onChunk): void
    {
        if ($onChunk !== null) {
            $onChunk($name);
        }
    }

    /** @param array<string, mixed> $plan
     * @param array<string, mixed> $applied */
    private function finalize(string $snapshotId, string $survivorId, string $mergedId, array $plan, array $applied, string $reason, string $actorId): void
    {
        /** @var list<string> $tagsUnion */
        $tagsUnion = $plan['tags_union'];
        $tags = '{'.implode(',', $tagsUnion).'}';
        DB::table('customers')->where('id', $survivorId)->update($applied + ['tags' => $tags]);

        /** @var list<string> $toFlag */
        $toFlag = $plan['linked_work_to_flag'];
        if ($toFlag !== []) {
            DB::table('tickets')->whereIn('id', $toFlag)->update(['linked_work' => true]);
            // FR-12's system note on each flagged ticket's conversation —
            // Doc 06's public system-note door, consumed not edited.
            /** @var list<object{id: string, conversation_id: string}> $flagged */
            $flagged = DB::table('tickets')->whereIn('id', $toFlag)->get(['id', 'conversation_id'])->all();
            $notes = app(\App\Domain\Conversations\Notes\NotesWriter::class);
            foreach ($flagged as $ticket) {
                /** @var \App\Models\Conversation $conversation */
                $conversation = \App\Models\Conversation::query()->findOrFail($ticket->conversation_id);
                $notes->addSystemNote($conversation, __('customers.merge.linked_work_note'));
            }
        }

        // Flagged on either side = flagged after the merge.
        $this->rg->carry($mergedId, $survivorId, $actorId, 'merge');

        DB::table('customers')->where('id', $mergedId)->update(['merged_into_id' => $survivorId]);

        $this->events->publish('customer.merged', [
            'tenant_id' => $this->context->tenantId(),
            'survivor_id' => $survivorId,
            'merged_id' => $mergedId,
            'snapshot_id' => $snapshotId,
        ]);
        $this->audit->record('customer.merged', 'customer', $survivorId, AuditActor::Staff, [
            'reason' => $reason,
            'snapshot_id' => $snapshotId,
            'merged_id' => $mergedId,
            'moved_conversations' => is_countable($plan['conversations']) ? count($plan['conversations']) : 0,
            'moved_tickets' => is_countable($plan['tickets']) ? count($plan['tickets']) : 0,
        ], actorId: $actorId);
    }
}
