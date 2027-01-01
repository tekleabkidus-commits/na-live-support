<?php

declare(strict_types=1);

use App\Domain\Inbox\Search\SearchIndex;
use App\Domain\Inbox\Search\SearchProxy;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Merge\MergeTickets;
use App\Domain\Tickets\Split\SplitTicket;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meilisearch\Contracts\TasksQuery;

/**
 * Doc 07 AC-09 / SEC-02 / T-04, Doc 03 AC-03 — search follows the ticket's PRESENT assignee and department, for
 * ticket hits and for message hits, over the real search server.
 *
 * Two parts, each with its own tests: the answer is checked against the tickets table when it is read, and the
 * message documents are brought up to date when the ticket changes.
 */

/** @return array{0: string, 1: Ticket, 2: Conversation, 3: User} tenant id, a ticket, its conversation, a person who may do everything */
function presentScopeScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $all = ticketActor(['tickets.view', 'conversations.view', 'views.manage', 'tickets.assign', 'tickets.merge', 'tickets.split', 'tickets.department.change', 'tickets.status.change'], 'Fixture Search Admin');

    return [$tenant->identifier(), $ticket, $conversation, $all];
}

/** A customer message with this text, indexed under the ticket as it is now. */
function presentScopeMessage(string $tenantId, Conversation $conversation, Ticket $ticket, string $body): string
{
    $id = reopenCustomerMessage($tenantId, $conversation->identifier());
    DB::table('messages')->where('id', $id)->update(['body' => $body]);
    presentScopeIndex($ticket, $id);

    return $id;
}

function presentScopeIndex(Ticket $ticket, ?string $messageId = null): void
{
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    (new IndexSearchDocuments((string) $ticket->getAttribute('tenant_id'), $ticket->identifier(), $messageId))->handle(app(SearchIndex::class));
}

/** Runs the action, then gives every event it published to the list projector, as the relay does. */
function presentScopeRelay(Closure $action): mixed
{
    $before = DB::table('outbox')->pluck('id')->all();
    $result = $action();
    foreach (DB::table('outbox')->whereNotIn('id', $before)->orderBy('id')->get(['name', 'payload']) as $row) {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $row->payload, true, 64, JSON_THROW_ON_ERROR);
        runListProjector(inboxSeedEvent((string) $row->name, $payload));
    }

    return $result;
}

/** The ids of the message hits. @return list<string> */
function presentScopeFinds(User $viewer, string $word = 'quagga'): array
{
    $answer = app(SearchProxy::class)->search($word, $viewer);
    expect($answer['unavailable'])->toBeFalse('search did not answer, so an empty list proves nothing');

    /** @var list<string> */
    return array_column($answer['messages'], 'id');
}

function presentScopeDrop(string $tenantId): void
{
    bindTenant($tenantId);
    $search = app(SearchIndex::class);
    foreach ([$search->ticketsIndexName(), $search->messagesIndexName()] as $name) {
        try {
            $search->client()->waitForTask($search->client()->deleteIndex($name)['taskUid']);
        } catch (Throwable) {
            // nothing was indexed
        }
    }
}

it('shows nothing of a ticket that went to someone else, also before the indexer has worked', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $first = inboxScopedActor('Own', 'Fixture Search Own');
    $second = inboxScopedActor('Own', 'Fixture Search Own');

    try {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $first->identifier(), 'subject' => 'quagga payout']);
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga still missing');
        expect(presentScopeFinds($first))->toBe([$message]);

        // Only the ticket row changes: the search server still holds the old owner.
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $second->identifier()]);

        // The whole answer, not only the lists: no count, no snippet, no marker of a hit that is not shown.
        $answer = $this->actingAs($first, 'staff')->getJson('https://localhost/inbox/search?q=quagga')->assertOk()->json();
        expect($answer)->toBe(['v' => 1, 'unavailable' => false, 'tickets' => [], 'messages' => [], 'customers' => []]);
        asTenant($tenantId, function () use ($all, $second, $message, $ticket): void {
            expect(presentScopeFinds($all))->toBe([$message])
                // The filter in the search server still counts too: it does not know the second person yet.
                ->and(presentScopeFinds($second))->toBe([]);
            presentScopeIndex($ticket);
            expect(presentScopeFinds($second))->toBe([$message]);
        });
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('gives the new assignee the older messages, and an unassigned ticket to no one with scope Own', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $first = inboxScopedActor('Own', 'Fixture Search Own');
    $second = inboxScopedActor('Own', 'Fixture Search Own');
    $assign = fn (User $to) => presentScopeRelay(fn () => app(AssignTicket::class)->assign($ticket->refresh(), $to, $all));

    try {
        $assign($first);
        $messages = [presentScopeMessage($tenantId, $conversation, $ticket, 'quagga one'), presentScopeMessage($tenantId, $conversation, $ticket, 'quagga two')];
        expect(presentScopeFinds($first))->toEqualCanonicalizing($messages);

        $assign($second);
        expect(presentScopeFinds($second))->toEqualCanonicalizing($messages)
            ->and(presentScopeFinds($first))->toBe([]);

        // Once more changes nothing (C-09), and "no assignee" is a change like any other.
        presentScopeIndex($ticket);
        expect(presentScopeFinds($second))->toEqualCanonicalizing($messages);
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => null]);
        presentScopeIndex($ticket);
        expect(presentScopeFinds($second))->toBe([])
            ->and(presentScopeStored($messages))->toBe([null, null])
            ->and(presentScopeFinds($all))->toEqualCanonicalizing($messages);
        $assign($first);
        expect(presentScopeFinds($first))->toEqualCanonicalizing($messages);
    } finally {
        presentScopeDrop($tenantId);
    }
});

/** The assignee the message index holds for these documents. @param list<string> $ids @return list<string|null> */
function presentScopeStored(array $ids): array
{
    $index = app(SearchIndex::class)->client()->index(app(SearchIndex::class)->messagesIndexName());

    return array_map(static fn (string $id): ?string => $index->getDocument($id)['assignee_id'], $ids);
}

it('follows a department move, for a department member on each side and for a team', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $here = departmentFixture('Fixture Payments');
    $there = departmentFixture('Fixture Checks');
    [$inHere, $inThere] = [inboxScopedActor('Dept', 'Fixture Search Dept'), inboxScopedActor('Dept', 'Fixture Search Dept')];
    $team = inboxScopedActor('Team', 'Fixture Search Team');
    foreach ([[$inHere, $here], [$inThere, $there]] as [$person, $department]) {
        DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $person->identifier(), 'department_id' => $department, 'kind' => 'direct']);
    }
    // The team works the queue of the second department.
    $teamId = (string) Str::uuid7();
    DB::table('teams')->insert(['id' => $teamId, 'tenant_id' => $tenantId, 'name' => 'Fixture Night']);
    DB::table('queue_teams')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'team_id' => $teamId, 'queue_id' => DB::table('departments')->where('id', $there)->value('default_queue_id')]);
    DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'team_id' => $teamId, 'user_id' => $team->identifier()]);

    try {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['department_id' => $here]);
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga still missing');
        expect([presentScopeFinds($inHere), presentScopeFinds($inThere), presentScopeFinds($team)])->toBe([[$message], [], []]);

        presentScopeRelay(fn () => app(TransferTicket::class)->transfer($ticket->refresh(), $there, $all));
        expect([presentScopeFinds($inHere), presentScopeFinds($inThere), presentScopeFinds($team)])->toBe([[], [$message], [$message]]);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('drops a hit without a ticket, and one whose ticket is gone, for everyone', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');

    try {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier()]);
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga still missing');
        $index = app(SearchIndex::class)->ensureMessages();
        $common = ['conversation_id' => $conversation->identifier(), 'body' => 'quagga stray', 'assignee_id' => $own->identifier(), 'department_id' => null];
        app(SearchIndex::class)->client()->waitForTask($index->addDocuments([
            ['id' => (string) Str::uuid7()] + $common,
            ['id' => (string) Str::uuid7(), 'ticket_id' => null] + $common,
            ['id' => (string) Str::uuid7(), 'ticket_id' => (string) Str::uuid7()] + $common,
        ])['taskUid']);

        expect(count($index->rawSearch('quagga')['hits']))->toBe(4) // they are really there
            ->and(presentScopeFinds($own))->toBe([$message])
            ->and(presentScopeFinds($all))->toBe([$message]);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('says "unavailable" when the tickets cannot be asked, never an unchecked hit', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');

    try {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier()]);
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga still missing');
        expect(presentScopeFinds($own))->toBe([$message]);

        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'from "tickets"')) {
                throw new RuntimeException('fixture: the tickets cannot be read');
            }
        });
        expect(app(SearchProxy::class)->search('quagga', $own))
            ->toBe(['unavailable' => true, 'tickets' => [], 'messages' => [], 'customers' => []]);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('follows the tickets through a split and a merge', function (): void {
    [$tenantId, $origin, $conversation, $all] = presentScopeScene();
    $first = inboxScopedActor('Own', 'Fixture Search Own');
    $second = inboxScopedActor('Own', 'Fixture Search Own');
    $assign = fn (Ticket $ticket, User $to) => presentScopeRelay(fn () => app(AssignTicket::class)->assign($ticket->refresh(), $to, $all));

    try {
        $assign($origin, $first);
        $message = presentScopeMessage($tenantId, $conversation, $origin->refresh(), 'quagga in the split part');
        /** @var Ticket $part */
        $part = presentScopeRelay(fn () => app(SplitTicket::class)->split($origin->refresh(), [$message], $all, subject: 'Fixture part'));
        $assign($part, $second);
        // A split message stays in the index under the ticket it came with.
        expect(presentScopeFinds($first))->toBe([$message])
            ->and(presentScopeFinds($second))->toBe([]);

        // The first person holds no ticket of this conversation any more.
        $assign($origin, $all);
        expect(presentScopeFinds($first))->toBe([]);

        // A merged ticket keeps its own assignee, and that person can still open it: search says the same.
        $assign($origin, $first);
        $other = anotherConversation($tenantId, 'merge', $origin->customer_id);
        [$target] = inboxTicketRow($tenantId, $other, 'open', ['assignee_id' => $second->identifier()]);
        presentScopeRelay(fn () => app(MergeTickets::class)->merge([$origin->refresh()], $target, $all));
        expect(presentScopeFinds($first))->toBe([$message])
            ->and(presentScopeFinds($second))->toBe([])
            ->and(DB::table('tickets')->where('id', $origin->identifier())->value('assignee_id'))->toBe($first->identifier());
        $this->actingAs($first, 'staff')->getJson('https://localhost/inbox/thread/'.$conversation->identifier())->assertOk();
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('brings an index with the earlier fields up to date, for every ticket, with one command', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier()]);
    [$other] = inboxTicketRow($tenantId, anotherConversation($tenantId, 'two'), 'open', ['assignee_id' => $own->identifier()]);
    foreach ([$ticket, $other] as $each) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($each->identifier());
    }

    try {
        $search = app(SearchIndex::class);
        $client = $search->client();
        $client->waitForTask($client->createIndex($search->messagesIndexName(), ['primaryKey' => 'id'])['taskUid']);
        $index = $client->index($search->messagesIndexName());
        $client->waitForTask($index->updateSettings(['filterableAttributes' => ['assignee_id', 'department_id'], 'searchableAttributes' => ['body']])['taskUid']);
        $documents = array_map(static fn (Ticket $of): array => [
            'id' => (string) Str::uuid7(), 'ticket_id' => $of->identifier(), 'conversation_id' => $of->conversation_id,
            'body' => 'quagga from before', 'assignee_id' => null, 'department_id' => null,
        ], [$ticket, $other]);
        $client->waitForTask($index->addDocuments($documents)['taskUid']);
        expect(presentScopeFinds($own))->toBe([]);

        expect(Artisan::call('inbox:search-refresh', ['--tenant' => $tenantId]))->toBe(0)
            ->and(Artisan::output())->toContain('2 ticket(s)');
        bindTenant($tenantId);
        expect(presentScopeFinds($own))->toEqualCanonicalizing(array_column($documents, 'id'))
            ->and($index->getDocument($documents[0]['id'])['body'])->toBe('quagga from before');
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('hands a new message to the search server before it waits for new index settings', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        $search = app(SearchIndex::class);
        $client = $search->client();
        $name = $search->messagesIndexName();
        $client->waitForTask($client->createIndex($name, ['primaryKey' => 'id'])['taskUid']);
        $client->waitForTask($client->index($name)->updateSettings(['filterableAttributes' => ['assignee_id', 'department_id'], 'searchableAttributes' => ['body']])['taskUid']);
        $before = $client->getTasks((new TasksQuery)->setIndexUids([$name])->setLimit(1))->getResults()[0]['uid'];

        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga');

        // The server works through its tasks one after another. The setting reads a large index again in full, so a
        // message that is handed over behind it, or only after the wait, cannot be found until then.
        $tasks = array_filter($client->getTasks((new TasksQuery)->setIndexUids([$name])->setLimit(50))->getResults(), static fn (array $task): bool => $task['uid'] > $before);
        expect(array_column(array_reverse($tasks), 'type'))->toBe(['documentAdditionOrUpdate', 'settingsUpdate'])
            ->and($client->index($name)->getFilterableAttributes())->toBe(['assignee_id', 'department_id', 'ticket_id'])
            ->and($client->index($name)->getDocument($message)['body'])->toBe('quagga');
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('brings a ticket with more messages than one step holds up to date', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier()]);

    try {
        $search = app(SearchIndex::class);
        $index = $search->ensureMessages();
        $search->client()->waitForTask($index->addDocuments(array_map(static fn (): array => [
            'id' => (string) Str::uuid7(), 'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(),
            'body' => 'quagga', 'assignee_id' => null, 'department_id' => null,
        ], range(1, 1001)))['taskUid']);

        presentScopeIndex($ticket);
        $mine = (new Meilisearch\Contracts\DocumentsQuery)->setFilter(["assignee_id = '{$own->identifier()}'"])->setLimit(1);
        expect($index->getDocuments($mine)->getTotal())->toBe(1001);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('stops with an error when the documents of a ticket cannot be brought up to date, and the next ticket goes on', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier()]);
    [$next] = inboxTicketRow($tenantId, anotherConversation($tenantId, 'next'), 'open', ['assignee_id' => $own->identifier()]);

    try {
        // An index keyed on another field refuses every update, so a batch changes nothing.
        $search = app(SearchIndex::class);
        $client = $search->client();
        $client->waitForTask($client->createIndex($search->messagesIndexName(), ['primaryKey' => 'key'])['taskUid']);
        $client->waitForTask($search->ensureMessages()->addDocuments([[
            'key' => 'k1', 'id' => (string) Str::uuid7(), 'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(),
            'body' => 'quagga private words', 'assignee_id' => null, 'department_id' => null,
        ]])['taskUid']);

        $log = storage_path('logs/search-present-scope-'.Str::random(8).'.log');
        config()->set('logging.channels.fixture_search', ['driver' => 'single', 'path' => $log, 'tap' => config('logging.channels.single.tap', [])]);
        config()->set('logging.default', 'fixture_search');

        expect(fn () => presentScopeIndex($ticket))->toThrow(RuntimeException::class, $ticket->identifier());
        presentScopeIndex($next);

        $tickets = $client->index($search->ticketsIndexName());
        expect($tickets->getDocument($ticket->identifier())['assignee_id'])->toBe($own->identifier()) // written before the messages
            ->and($tickets->getDocument($next->identifier())['assignee_id'])->toBe($own->identifier());
        $lines = (string) file_get_contents($log);
        expect($lines)->toContain($ticket->identifier())->toContain($tenantId)->toContain('trace_id')
            ->not->toContain('quagga')->not->toContain($next->identifier());
    } finally {
        @unlink($log ?? '');
        presentScopeDrop($tenantId);
    }
});

/*
|--------------------------------------------------------------------------
| Doc 04 BR-03 / FR-11 — a deleted message and one that was held back are not found
|--------------------------------------------------------------------------
*/

function presentScopeHolds(string $messageId): bool
{
    try {
        app(SearchIndex::class)->messages()->getDocument($messageId);

        return true;
    } catch (Meilisearch\Exceptions\ApiException $e) {
        expect($e->errorCode)->toBe('document_not_found');

        return false;
    }
}

it('takes a deleted message out of the search, also when its ticket is resolved, and does not put it back', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();

    try {
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga by mistake');
        $other = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga stays');
        DB::table('tickets')->where('id', $ticket->identifier())->update(['status' => 'resolved']);
        DB::table('conversations')->where('id', $conversation->identifier())->update(['open_ticket_id' => null]);
        expect(presentScopeFinds($all))->toEqualCanonicalizing([$message, $other]);

        presentScopeRelay(fn () => app(App\Domain\Conversations\Revisions\MessageEditing::class)->customerDeleted(App\Models\Message::query()->findOrFail($message)));
        expect(presentScopeHolds($message))->toBeFalse()
            ->and(presentScopeFinds($all))->toBe([$other]);

        // The job of its arrival comes late, or a second time after it gave the text away once: gone (C-09).
        app(SearchIndex::class)->client()->waitForTask(app(SearchIndex::class)->messages()->addDocuments([['id' => $message, 'body' => 'quagga by mistake']])['taskUid']);
        presentScopeIndex($ticket, $message);
        expect(presentScopeHolds($message))->toBeFalse()
            ->and(presentScopeHolds($other))->toBeTrue();
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('finds an edited message by its present text only, under the ticket it came with', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $own = inboxScopedActor('Own', 'Fixture Search Own');
    $edit = fn (string $id, string $words) => presentScopeRelay(fn () => app(App\Domain\Conversations\Revisions\MessageEditing::class)->customerEdited(App\Models\Message::query()->findOrFail($id), $words));

    try {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $own->identifier(), 'status' => 'closed']);
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga typed wrong');
        // Another ticket of the same conversation is the open one now, and it is somebody else's.
        DB::table('conversations')->where('id', $conversation->identifier())->update(['open_ticket_id' => null]);
        inboxTicketRow($tenantId, $conversation->refresh(), 'open', ['assignee_id' => $all->identifier()]);

        $edit($message, 'okapi as meant');
        expect(presentScopeFinds($own))->toBe([])
            ->and(presentScopeFinds($own, 'okapi'))->toBe([$message])
            ->and(app(SearchIndex::class)->messages()->getDocument($message))->toMatchArray([
                'ticket_id' => $ticket->identifier(), 'assignee_id' => $own->identifier(), 'body' => 'okapi as meant',
            ]);

        // The edit of a held-back message shows nothing.
        $held = reopenCustomerMessage($tenantId, $conversation->identifier());
        DB::table('messages')->where('id', $held)->update(['quarantined' => true]);
        $edit($held, 'okapi held back');
        expect(presentScopeHolds($held))->toBeFalse();
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('finds the words that are written under a photo later, also after they were taken away once', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $edit = fn (string $id, ?string $words) => presentScopeRelay(fn () => app(App\Domain\Conversations\Revisions\MessageEditing::class)->customerEdited(App\Models\Message::query()->findOrFail($id), $words));

    try {
        presentScopeIndex($ticket);
        [$closed] = inboxTicketRow($tenantId, $conversation, 'closed');
        presentScopeIndex($closed);
        $photo = reopenCustomerMessage($tenantId, $conversation->identifier());
        DB::table('messages')->where('id', $photo)->update(['kind' => 'photo', 'body' => null]);
        presentScopeIndex($ticket, $photo);
        expect(presentScopeHolds($photo))->toBeFalse();

        $edit($photo, 'quagga receipt');
        expect(presentScopeFinds($all))->toBe([$photo])
            ->and(app(SearchIndex::class)->messages()->getDocument($photo)['ticket_id'])->toBe($ticket->identifier()); // the open one
        $edit($photo, null);
        expect(presentScopeFinds($all))->toBe([])->and(presentScopeHolds($photo))->toBeFalse();
        $edit($photo, 'quagga receipt again');
        expect(presentScopeFinds($all))->toBe([$photo]);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('never shows the earlier text of an edited message, also when the search server still has it', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();

    try {
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga 1234');
        DB::table('messages')->where('id', $message)->update(['body' => 'please forget it', 'edited_at' => DB::raw('now()')]);

        expect(presentScopeHolds($message))->toBeTrue()
            ->and(presentScopeFinds($all))->toBe([]);
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('takes a deleted message out although its document is still waiting at the search server', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        presentScopeMessage($tenantId, $conversation, $ticket, 'quagga stays');
        $message = reopenCustomerMessage($tenantId, $conversation->identifier());
        DB::table('messages')->where('id', $message)->update(['deleted_at' => DB::raw('now()')]);
        // Many documents first, so that this one is not there yet when the deletion is worked off.
        $client = app(SearchIndex::class)->client();
        $index = app(SearchIndex::class)->messages();
        foreach (range(1, 3) as $round) {
            $index->addDocuments(array_map(static fn (): array => ['id' => (string) Str::uuid7(), 'body' => Str::random(400)], range(1, 1500)));
        }
        $late = $index->addDocuments([['id' => $message, 'body' => 'quagga gone']])['taskUid'];
        app(App\Domain\Inbox\Search\MessageDocuments::class)->follow([$message]);
        $client->waitForTask($late, 30_000);

        expect(presentScopeHolds($message))->toBeFalse();
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('leaves the present text behind when a message is edited while the indexer hands the earlier text over', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        presentScopeIndex($ticket);
        $message = reopenCustomerMessage($tenantId, $conversation->identifier());
        $read = 0;
        DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$read, $message): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "messages"') && $read++ < 3) {
                DB::table('messages')->where('id', $message)->update(['edited_at' => DB::raw('now()'), 'body' => 'okapi '.$read]);
            }
        });
        (new IndexSearchDocuments($tenantId, $ticket->identifier(), $message))->handle(app(SearchIndex::class));

        expect(app(SearchIndex::class)->messages()->getDocument($message)['body'])->toBe('okapi 3');
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('takes a message out again that is deleted while the indexer hands it over', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        presentScopeIndex($ticket);
        $message = reopenCustomerMessage($tenantId, $conversation->identifier());
        // The deletion lands right after the indexer has read the text; its own job is over before this one goes on.
        $read = 0;
        DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$read, $message): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from "messages"') && $read++ === 0) {
                DB::table('messages')->where('id', $message)->update(['deleted_at' => DB::raw('now()')]);
            }
        });
        (new IndexSearchDocuments($tenantId, $ticket->identifier(), $message))->handle(app(SearchIndex::class));

        expect($read)->toBeGreaterThan(0)
            ->and(presentScopeHolds($message))->toBeFalse();
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('gives no document to an internal note and to a held-back message, and takes one away that is there (N-04)', function (array $as): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        presentScopeMessage($tenantId, $conversation, $ticket, 'quagga stays');
        $message = reopenCustomerMessage($tenantId, $conversation->identifier());
        DB::table('messages')->where('id', $message)->update($as);
        presentScopeIndex($ticket, $message);
        expect(presentScopeHolds($message))->toBeFalse();

        $documents = app(App\Domain\Inbox\Search\MessageDocuments::class);
        app(SearchIndex::class)->client()->waitForTask(app(SearchIndex::class)->messages()->addDocuments([['id' => $message, 'body' => 'quagga from before']])['taskUid']);
        $documents->follow([$message]);
        expect(presentScopeHolds($message))->toBeFalse();
    } finally {
        presentScopeDrop($tenantId);
    }
})->with(['a note' => [['kind' => 'note', 'is_internal' => true, 'author_type' => 'agent']], 'held back' => [['quarantined' => true]]]);

it('shows no deleted and no held-back message, also when the search server still has it', function (string $column, string $value): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();

    try {
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga hidden');
        $other = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga stays');
        DB::table('messages')->where('id', $message)->update([$column => DB::raw($value)]);

        expect(presentScopeHolds($message))->toBeTrue()
            ->and(presentScopeFinds($all))->toBe([$other]);
    } finally {
        presentScopeDrop($tenantId);
    }
})->with(['deleted' => ['deleted_at', 'now()'], 'held back' => ['quarantined', 'true']]);

it('brings the messages edited or deleted earlier up to date with one command, which can run again', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();

    try {
        $messages = [presentScopeMessage($tenantId, $conversation, $ticket, 'quagga one'), presentScopeMessage($tenantId, $conversation, $ticket, 'quagga two')];
        $kept = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga stays');
        $edited = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga before');
        DB::table('messages')->whereIn('id', $messages)->update(['deleted_at' => DB::raw('now()')]);
        DB::table('messages')->where('id', $edited)->update(['edited_at' => DB::raw('now()'), 'body' => 'okapi after']);
        expect(array_map(presentScopeHolds(...), [...$messages, $kept]))->toBe([true, true, true]);
        // The list's line of text was written before the edit, too; the ticket keeps its place.
        $line = static fn (): array => (array) DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->first(['snippet', 'last_activity_at']);
        $old = $line();
        expect($old['snippet'])->toBe('quagga before');

        foreach ([1, 2] as $run) {
            expect(Artisan::call('inbox:search-refresh', ['--tenant' => $tenantId] + ($run === 1 ? ['--messages' => true] : [])))->toBe(0)
                ->and(Artisan::output())->toContain('3 edited or deleted message(s) queued, 1 ticket line(s) read again');
            bindTenant($tenantId);
            expect(array_map(presentScopeHolds(...), [...$messages, $kept]))->toBe([false, false, true])
                ->and(app(SearchIndex::class)->messages()->getDocument($edited)['body'])->toBe('okapi after')
                ->and($line())->toBe(['snippet' => 'okapi after', 'last_activity_at' => $old['last_activity_at']]);
        }
    } finally {
        presentScopeDrop($tenantId);
    }
});

it('the command also takes the words of a held-back message out of the list', function (): void {
    [$tenantId, $ticket, $conversation] = presentScopeScene();
    $message = reopenCustomerMessage($tenantId, $conversation->identifier());
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    $line = static fn (): string => (string) DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('snippet');
    expect($line())->toBe('fixture customer follow-up');
    DB::table('messages')->where('id', $message)->update(['quarantined' => true]);

    expect(Artisan::call('inbox:search-refresh', ['--tenant' => $tenantId, '--messages' => true]))->toBe(0);
    bindTenant($tenantId);
    expect($line())->toBe('');
});

it('the command is content with a company that has no message index yet', function (): void {
    [$tenantId, , $conversation] = presentScopeScene();
    $message = reopenCustomerMessage($tenantId, $conversation->identifier());
    DB::table('messages')->where('id', $message)->update(['deleted_at' => DB::raw('now()')]);
    presentScopeDrop($tenantId);

    expect(Artisan::call('inbox:search-refresh', ['--tenant' => $tenantId]))->toBe(0)
        ->and(Artisan::output())->toContain('1 edited or deleted message(s) queued, 0 ticket line(s)');
});

it('Doc 04 FR-21/FR-22, BR-03: search finds the words a message has now, not those it had; a message that was taken back is not found', function (): void {
    [$tenantId, $ticket, $conversation, $all] = presentScopeScene();
    $editing = app(App\Domain\Conversations\Revisions\MessageEditing::class);

    try {
        $message = presentScopeMessage($tenantId, $conversation, $ticket, 'quagga still missing');
        expect(presentScopeFinds($all))->toBe([$message]);

        presentScopeRelay(fn () => $editing->customerEdited(App\Models\Message::query()->findOrFail($message), 'okapi still missing'));
        expect(presentScopeFinds($all))->toBe([])->and(presentScopeFinds($all, 'okapi'))->toBe([$message]);

        presentScopeRelay(fn () => $editing->customerDeleted(App\Models\Message::query()->findOrFail($message)));
        expect(presentScopeFinds($all, 'okapi'))->toBe([]);

        // An event of its arrival that comes late does not bring it back.
        presentScopeIndex($ticket, $message);
        expect(presentScopeFinds($all, 'okapi'))->toBe([]);
    } finally {
        presentScopeDrop($tenantId);
    }
});
