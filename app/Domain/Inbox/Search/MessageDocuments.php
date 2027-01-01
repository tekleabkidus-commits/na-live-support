<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Search;

use Exception;
use Illuminate\Support\Facades\DB;
use Meilisearch\Contracts\DocumentsQuery;
use Meilisearch\Exceptions\ApiException;
use RuntimeException;

/**
 * Doc 07 T-04 over Doc 04 BR-03 / FR-11 / FR-21: the message index holds what the open conversation shows. A
 * deleted message and one that was held back have no document, an edited one has its present text.
 *
 * WHO WRITES LAST: a job can read a text just before it changes and hand it over just after. So every writer reads
 * the message again after its write, and writes again when it is another one. The search server works in the order
 * in which it gets its tasks, so the last word is always the present state (C-09, C-11).
 */
final class MessageDocuments
{
    /** Changes that may land while one writer is at work; more than this is a fault, and the queue tries again. */
    private const ROUNDS = 5;

    public function __construct(private readonly SearchIndex $search) {}

    /**
     * What may be found of these messages now: id => text, or null for one that is not shown.
     *
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    public function texts(array $ids): array
    {
        $texts = [];
        /** @var object{id: string, body: string|null, shown: bool} $row */
        foreach (DB::table('messages')->whereIn('id', $ids)->select(['id', 'body'])
            ->selectRaw("(kind <> 'note' AND deleted_at IS NULL AND NOT quarantined) AS shown")->get() as $row) {
            $texts[$row->id] = $row->shown && is_string($row->body) && $row->body !== '' ? $row->body : null;
        }

        return $texts;
    }

    /**
     * Gives a new message to the index, under the ticket it came with.
     *
     * @param  array{ticket_id: string, conversation_id: string, department_id: string|null, assignee_id: string|null}  $under
     */
    public function add(string $id, array $under): void
    {
        $text = $this->texts([$id])[$id] ?? null;
        if ($text === null) {
            // A note (N-04) or a photo without words. Or a deleted message: an earlier try of this job can have given
            // its text to the server without hearing the answer.
            if (DB::table('messages')->where('id', $id)->whereNotNull('deleted_at')->exists()) {
                $this->follow([$id]);
            }

            return;
        }
        $this->done($this->search->messages()->addDocuments([['id' => $id, 'body' => $text] + $under], 'id'));
        if (($this->texts([$id])[$id] ?? null) !== $text) {
            $this->follow([$id]);
        }
    }

    /**
     * Brings the documents of messages that were edited or deleted up to date.
     *
     * @param  list<string>  $ids
     */
    public function follow(array $ids): void
    {
        for ($round = 0; $ids !== []; $round++) {
            if ($round === self::ROUNDS) {
                throw new RuntimeException('The search documents of '.count($ids).' message(s) could not be brought up to date.');
            }
            $texts = $this->texts($ids);
            $gone = array_values(array_filter($ids, static fn (string $id): bool => ($texts[$id] ?? null) === null));
            if ($gone !== []) {
                // Without asking which are there: one can still be on its way into the index, before this task.
                $this->done($this->search->messages()->deleteDocuments($gone));
            }
            $kept = array_values(array_diff($ids, $gone));
            $there = $kept === [] ? [] : $this->there($kept);
            if ($there !== []) {
                // The text only: the document stays under its ticket, with that ticket's assignee and department.
                $this->done($this->search->messages()->updateDocuments(array_map(
                    static fn (string $id): array => ['id' => $id, 'body' => $texts[$id]], $there,
                ), 'id'));
            }
            foreach (array_diff($kept, $there) as $id) {
                $this->addUnderPresentTicket($id, (string) $texts[$id]);
            }
            $now = $this->texts($ids);
            $ids = array_values(array_filter($ids, static fn (string $id): bool => ($now[$id] ?? null) !== ($texts[$id] ?? null)));
        }
    }

    /**
     * Words that came by an edit, under a photo that had none. The document goes under the ticket that a new message
     * of this conversation would get: the open one, else the latest. If there is no ticket yet, the job of the
     * message's arrival is still to come and brings it.
     */
    private function addUnderPresentTicket(string $id, string $text): void
    {
        /** @var object{ticket_id: string, conversation_id: string, department_id: string|null, assignee_id: string|null}|null $row */
        $row = DB::table('messages')->where('messages.id', $id)
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->join('ticket_list_items', 'ticket_list_items.conversation_id', '=', 'messages.conversation_id')
            ->orderByRaw('(ticket_list_items.ticket_id = conversations.open_ticket_id) DESC NULLS LAST')
            ->orderByDesc('ticket_list_items.ticket_created_at')->orderByDesc('ticket_list_items.ticket_id')
            ->first(['ticket_list_items.ticket_id', 'ticket_list_items.conversation_id', 'ticket_list_items.department_id', 'ticket_list_items.assignee_id']);
        if ($row !== null) {
            $this->done($this->search->messages()->addDocuments([['id' => $id, 'body' => $text] + (array) $row], 'id'));
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function there(array $ids): array
    {
        try {
            /** @var list<array{id: string}> $documents */
            $documents = $this->search->messages()
                ->getDocuments((new DocumentsQuery)->setIds(array_values(array_filter($ids, static fn (string $id): bool => $id !== '')))->setFields(['id'])->setLimit(count($ids)))->getResults();
        } catch (Exception $e) {
            $cause = $e->getPrevious(); // the client hands its own error on inside another one
            if ($cause instanceof ApiException && $cause->errorCode === 'index_not_found') {
                return []; // this company has no message in the search yet
            }

            throw $e;
        }

        return array_column($documents, 'id');
    }

    /** @param  mixed  $task  what the client answers to a write: {taskUid} */
    private function done(mixed $task): void
    {
        /** @var array{taskUid: int} $task */
        /** @var array{status?: string, error?: array{code?: string}|null} $end */
        $end = $this->search->client()->waitForTask($task['taskUid']);
        // No index yet: nothing to take out.
        if (($end['status'] ?? null) !== 'succeeded' && ($end['error']['code'] ?? null) !== 'index_not_found') {
            throw new RuntimeException('The search server did not take the change of a message.');
        }
    }
}
