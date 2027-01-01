<?php

declare(strict_types=1);

namespace App\Jobs\Inbox;

use App\Domain\Inbox\Search\SearchIndex;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Meilisearch\Contracts\DocumentsQuery;
use RuntimeException;

/**
 * The event-driven indexer's WORKER (T-04, S07 step 6): dispatched by the
 * ListProjector after a recompute — DELIBERATELY A SEPARATE QUEUED JOB so a
 * Meilisearch outage fails THIS job into retry ×3 → dead-letter → re-drive
 * (FS-03's "indexer catches up on recovery") and never touches the list
 * projection riding the same event. Idempotent by construction: Meilisearch
 * addDocuments is an upsert keyed on id (C-09's posture for derived work).
 *
 * Documents carry the SCOPE KEYS the proxy filters on (department_id,
 * assignee_id) — copied from the same canonical row the lists read, so
 * search visibility and list visibility cannot drift. When the ticket changed,
 * the documents of its earlier messages get the new scope keys as well.
 *
 * TENANCY VIA RunsWithinTenant, NOT the TenantAware middleware — a
 * DELIBERATE choice with a found defect behind it: BindTenantContextToJob
 * used to CLEAR context in its finally (correct on a queue worker), so a
 * job dispatched mid-flow under the sync driver stripped the DISPATCHER's
 * ambient binding — the projector's own suite went MissingTenantContext the
 * moment this job was wired in (the FIRST of the two sightings behind
 * ruling A-35, which made the middleware restore-what-you-found).
 * RunsWithinTenant restores the caller's binding (and skips the rebind
 * entirely when already inside the tenant); it REMAINS here as defense in
 * depth per A-35 condition (4). FR-03f's guarantee is kept by hand: a null
 * tenant fails before the handler works.
 */
final class IndexSearchDocuments implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    /** Documents brought up to date in one step. */
    private const BATCH = 1000;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $ticketId,
        public readonly ?string $messageId = null,
    ) {
        $this->onQueue('search'); // ADR 0034: never the queue that puts new tickets into the lists
    }

    public function handle(SearchIndex $search): void
    {
        $this->withinTenant($this->tenantId, function () use ($search): void {
            $this->index($search);
        });
    }

    private function index(SearchIndex $search): void
    {
        /** @var object{ticket_id: string, number: int|string, subject: string|null, tags: string, customer_display_name: string|null, customer_id: string|null, department_id: string|null, assignee_id: string|null, status: string, conversation_id: string}|null $row */
        $row = DB::table('ticket_list_items')->where('ticket_id', $this->ticketId)->first();
        if ($row === null) {
            return; // no canonical row yet — the projector's next pass re-dispatches
        }

        /** @var object{username: string|null, phone: string|null}|null $customer */
        $customer = $row->customer_id !== null
            ? DB::table('customers')->where('id', $row->customer_id)->first()
            : null;

        $client = $search->client();
        $tickets = $search->ensureTickets();
        /** @var array{taskUid: int} $task */
        $task = $tickets->addDocuments([[
            'id' => $row->ticket_id,
            // The palette opens a ticket hit IN PLACE (FR-25) — the thread
            // keys on the conversation, so the doc carries it like the
            // messages doc below (same canonical row, no drift).
            'conversation_id' => $row->conversation_id,
            'number' => (string) $row->number,
            'subject' => $row->subject,
            'tags' => json_decode($row->tags, true, 8, JSON_THROW_ON_ERROR),
            'customer_display_name' => $row->customer_display_name,
            'customer_username' => $customer->username ?? null,
            'customer_phone' => $customer->phone ?? null,
            'department_id' => $row->department_id,
            'assignee_id' => $row->assignee_id,
            'status' => $row->status,
        ]]);
        $client->waitForTask($task['taskUid']);

        if ($this->messageId !== null) {
            /** @var object{id: string, body: string|null, kind: string}|null $message */
            $message = DB::table('messages')->where('id', $this->messageId)->whereNull('deleted_at')
                ->select(['id', 'body', 'kind'])->first();

            // Notes never index (N-04's posture: internal content stays out
            // of the shared search surface until Doc 10/12 rule otherwise);
            // media-only messages have no body to index.
            if ($message !== null && $message->kind !== 'note' && is_string($message->body) && $message->body !== '') {
                // Before ensureMessages(): new settings can take long on a large index, and the server works
                // in order. Handed over first, the message is found as soon as possible.
                /** @var array{taskUid: int} $task */
                $task = $search->messages()->addDocuments([[
                    'id' => $message->id,
                    'ticket_id' => $row->ticket_id,
                    'conversation_id' => $row->conversation_id,
                    'body' => $message->body,
                    'department_id' => $row->department_id,
                    'assignee_id' => $row->assignee_id,
                ]], 'id');
                $client->waitForTask($task['taskUid']);
            }
        }

        $this->refreshMessages($search, $row->assignee_id, $row->department_id);
    }

    /**
     * Gives every message document of this ticket that still has another assignee or department
     * the present ones. It asks for what differs, so it does not matter which event changed the
     * ticket, a second run finds nothing to do (C-09), and it touches this ticket only.
     */
    private function refreshMessages(SearchIndex $search, ?string $assigneeId, ?string $departmentId): void
    {
        $client = $search->client();
        $messages = $search->ensureMessages();
        $differs = static fn (string $field, ?string $now): string => $now === null
            ? "({$field} EXISTS AND {$field} IS NOT NULL)"
            : "{$field} != '{$now}'";
        $outdated = (new DocumentsQuery)
            ->setFilter([sprintf("ticket_id = '%s' AND (%s OR %s)", $this->ticketId, $differs('assignee_id', $assigneeId), $differs('department_id', $departmentId))])
            ->setFields(['id'])
            ->setLimit(self::BATCH);

        $before = [];
        while (true) {
            /** @var list<array{id: string}> $documents */
            $documents = $messages->getDocuments($outdated)->getResults();
            $ids = array_column($documents, 'id');
            if ($ids === []) {
                return;
            }
            if (array_intersect($ids, $before) !== []) {
                // The server did not take the last step. Stop here: the queue tries again later.
                Log::error('inbox.search.refresh_failed', ['ticket_id' => $this->ticketId]);

                throw new RuntimeException("The message documents of ticket {$this->ticketId} could not be brought up to date.");
            }

            /** @var array{taskUid: int} $task */
            $task = $messages->updateDocuments(array_map(static fn (string $id): array => [
                'id' => $id, 'assignee_id' => $assigneeId, 'department_id' => $departmentId,
            ], $ids));
            $client->waitForTask($task['taskUid']);
            $before = $ids;
        }
    }
}
