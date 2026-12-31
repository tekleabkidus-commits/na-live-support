<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\ProjectorStatus;
use App\Domain\Inbox\Status\AgentStatus;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Doc 07 FS-01 / BR-01 — the "Live updates delayed" banner tells the truth
| also when the time of the last update is not known (a new company, or a fast
| cache that lost it), for everybody who looks at the list, Online or not.
| Ages are DRIVEN (stored values, stamps written by the database) — never a
| sleep. The page shows the banner when stale > 30 AND pending.
|--------------------------------------------------------------------------
*/

/** @return array{0: string, 1: User, 2: App\Models\Conversation, 3: Ticket} */
function updatesWaitingScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    DB::table('outbox')->update(['relayed_at' => DB::raw('clock_timestamp()')]); // the scene's own events are not the subject

    return [$tenant->identifier(), inboxScopedActor('All', 'Updates Waiting'), $conversation, $ticket];
}

function waitingInOutbox(string $tenantId, int $seconds): void
{
    DB::statement(
        "INSERT INTO outbox (id, tenant_id, event_id, name, schema_version, payload, occurred_at)
         VALUES (?, ?, ?, 'ticket.status_changed', 1, '{}', clock_timestamp() - make_interval(secs => ?))",
        [(string) Str::uuid7(), $tenantId, (string) Str::uuid7(), $seconds],
    );
}

/**
 * An event the relay already passed on, so many seconds ago. Only the platform connection may
 * choose the age of an event, and it sees only what is committed: see committedUpdates().
 */
function relayedEvent(string $tenantId, string $name, int $seconds, ?string $ticketId): string
{
    $id = (string) Str::uuid7();
    asPlatformWorker(static fn () => DB::connection('pgsql_platform')->insert(
        'INSERT INTO events (id, tenant_id, name, schema_version, payload, occurred_at)
         VALUES (?, ?, ?, 1, ?, clock_timestamp() - make_interval(secs => ?))',
        [$id, $tenantId, $name, json_encode(array_filter(['tenant_id' => $tenantId, 'ticket_id' => $ticketId]), JSON_THROW_ON_ERROR), $seconds],
    ));
    bindTenant($tenantId);

    return $id;
}

/** @param callable(string, User, Ticket): void $work a scene that other connections can see */
function committedUpdates(callable $work): void
{
    [$tenantId, $actor, , $ticket] = updatesWaitingScene();
    bindTenant($tenantId);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    commitFixtures();
    try {
        $work($tenantId, $actor, $ticket);
    } finally {
        asPlatformWorker(static fn () => cleanupTenants([$tenantId]));
    }
}

function listRowAged(string $ticketId, int $seconds): void
{
    DB::table('ticket_list_items')->where('ticket_id', $ticketId)->update(['updated_at' => DB::raw("clock_timestamp() - interval '{$seconds} seconds'")]);
}

/** The two questions a page asks: Online people send the heartbeat, everybody else only reads. */
function askUpdates(User $actor, string $door): TestResponse
{
    $as = test()->actingAs($actor, 'staff');

    return ($door === 'heartbeat' ? $as->postJson('https://localhost/inbox/status/heartbeat') : $as->getJson('https://localhost/inbox/status'))->assertOk();
}

/** What the page makes of the answer (Workspace.vue: staleBannerVisible). */
function bannerShows(TestResponse $answer): bool
{
    return is_int($answer->json('projector_stale_seconds')) && $answer->json('projector_stale_seconds') > ProjectorStatus::STALE_AFTER_SECONDS && $answer->json('projector_pending') === true;
}

function forgetBeat(string $tenantId): void
{
    bindTenant($tenantId);
    Redis::connection('volatile')->command('del', [app(ProjectorStatus::class)->key()]);
}

function beatAged(string $tenantId, int $seconds): void
{
    bindTenant($tenantId);
    Redis::connection('volatile')->command('set', [app(ProjectorStatus::class)->key(), (string) (time() - $seconds)]);
}

dataset('questions', ['the heartbeat (Online)' => 'heartbeat', 'the status question (Away, read only)' => 'status']);

it('FS-01: the time of the last update is not known and one waits — the answer says so, with the age of the OLDEST one', function (string $door): void {
    [$tenantId, $actor] = updatesWaitingScene();
    waitingInOutbox($tenantId, 45);
    waitingInOutbox($tenantId, 40);

    forgetBeat($tenantId);
    $answer = askUpdates($actor, $door);

    expect(bannerShows($answer))->toBeTrue('an update waits since 45 s and nobody is told that the list is old')
        ->and($answer->json('projector_stale_seconds'))->toBeGreaterThanOrEqual(45)->toBeLessThan(75);
})->with('questions');

it('FS-01: the fast cache forgets the time DURING the outage — the banner stays; when updates are handled again it goes', function (string $door): void {
    [$tenantId, $actor, , $ticket] = updatesWaitingScene();
    beatAged($tenantId, 50);
    waitingInOutbox($tenantId, 45);
    expect(bannerShows(askUpdates($actor, $door)))->toBeTrue();

    forgetBeat($tenantId);
    expect(bannerShows(askUpdates($actor, $door)))->toBeTrue('the banner went away although the update still waits');

    // Handled again: the real consumer runs and gives its sign of life.
    bindTenant($tenantId);
    runListProjector(inboxSeedEvent('ticket.status_changed', ['tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier()]));
    expect(bannerShows(askUpdates($actor, $door)))->toBeFalse('the banner stayed after the updates were handled');
})->with('questions');

it('FS-01: no time known, and nothing is late — no banner: nothing waits, or it waits only a moment, or only another company\'s waits', function (string $door): void {
    $other = createTenant()->identifier();
    waitingInOutbox($other, 300);
    [$tenantId, $actor] = updatesWaitingScene();
    forgetBeat($tenantId);
    $quiet = askUpdates($actor, $door);
    expect(array_intersect_key((array) $quiet->json(), ['projector_stale_seconds' => 1, 'projector_pending' => 1]))
        ->toBe(['projector_stale_seconds' => null, 'projector_pending' => false], 'nothing waits here (another company\'s update does), and the page was told something else');

    bindTenant($tenantId);
    waitingInOutbox($tenantId, 5);
    expect(bannerShows(askUpdates($actor, $door)))->toBeFalse('an update that waits a moment made the banner flicker');
})->with('questions');

it('FS-01: a known time and a quiet system — no banner; a known time and an update that waits — the banner', function (string $door): void {
    [$tenantId, $actor] = updatesWaitingScene();
    beatAged($tenantId, 300);
    expect(bannerShows(askUpdates($actor, $door)))->toBeFalse('a quiet system was called late');

    bindTenant($tenantId);
    waitingInOutbox($tenantId, 45);
    $late = askUpdates($actor, $door);
    expect(bannerShows($late))->toBeTrue()->and($late->json('projector_stale_seconds'))->toBeGreaterThanOrEqual(300);
})->with('questions');

it('FS-01: with a known time, only what the list worker GETS can be missing from a list — every other kind of event raises no banner', function (): void {
    committedUpdates(function (string $tenantId): void {
        beatAged($tenantId, 300);
        $wrong = [];
        foreach (ConsumerRegistry::map() + ['ticket.routed' => []] as $kind => $consumers) {
            $event = relayedEvent($tenantId, $kind, 45, null); // one kind at a time
            if (app(ProjectorStatus::class)->answer()['pending'] !== in_array(ListProjectorConsumer::class, $consumers, true)) {
                $wrong[] = $kind;
            }
            asPlatformWorker(static fn () => DB::connection('pgsql_platform')->table('events')->where('id', $event)->delete());
            bindTenant($tenantId);
        }

        expect($wrong)->toBe([], 'the banner and the registry do not agree about these kinds');
    });
});

it('FS-01: after a quiet time the first event is not late yet — the banner waits 30 s for it, as for every other', function (string $door): void {
    committedUpdates(function (string $tenantId, User $actor, Ticket $ticket) use ($door): void {
        beatAged($tenantId, 300);
        relayedEvent($tenantId, 'ticket.assigned', 3, $ticket->identifier());
        expect(bannerShows(askUpdates($actor, $door)))->toBeFalse('an event of 3 s ago was called late');

        bindTenant($tenantId);
        relayedEvent($tenantId, 'ticket.assigned', 45, $ticket->identifier());
        expect(bannerShows(askUpdates($actor, $door)))->toBeTrue();
    });
})->with('questions');

it('FS-01: an event is stored in whole seconds, so it can look a moment NEWER than its own handling — that is not late', function (): void {
    committedUpdates(function (string $tenantId, User $actor, Ticket $ticket): void {
        // Published at x.6 (stored: the next full second), handled at x.9.
        relayedEvent($tenantId, 'ticket.status_changed', 100, $ticket->identifier());
        $stored = asPlatformWorker(static fn (): int => (int) DB::connection('pgsql_platform')->table('events')->where('tenant_id', $tenantId)->selectRaw('ceil(extract(epoch FROM occurred_at))::bigint AS s')->value('s'));
        asPlatformWorker(static fn () => DB::connection('pgsql_platform')->table('events')->where('tenant_id', $tenantId)->update(['occurred_at' => DB::raw("to_timestamp({$stored})")]));
        bindTenant($tenantId);

        Redis::connection('volatile')->command('set', [app(ProjectorStatus::class)->key(), (string) ($stored - 1)]);
        expect(bannerShows(askUpdates($actor, 'heartbeat')))->toBeFalse('with a known time: a handled event was called late');

        forgetBeat($tenantId);
        DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->update(['updated_at' => DB::raw("to_timestamp({$stored} - 0.1)")]);
        expect(bannerShows(askUpdates($actor, 'heartbeat')))->toBeFalse('without a time: a handled event was called late');
    });
});

it('FS-01 "projector down": the relay works, the list worker stands still and no time is known — a ticket event newer than the ticket\'s list row still counts as waiting', function (string $door): void {
    committedUpdates(function (string $tenantId, User $actor, Ticket $ticket) use ($door): void {
        listRowAged($ticket->identifier(), 600);
        $event = relayedEvent($tenantId, 'ticket.status_changed', 45, $ticket->identifier());

        forgetBeat($tenantId);
        $late = askUpdates($actor, $door);
        expect(bannerShows($late))->toBeTrue('the list worker stands still and nobody is told')
            ->and($late->json('projector_stale_seconds'))->toBeGreaterThanOrEqual(45)->toBeLessThan(75);

        // The worker did its job, and the cache forgets again: the list row itself says that nothing is late.
        bindTenant($tenantId);
        runListProjector($event);
        forgetBeat($tenantId);
        expect(bannerShows(askUpdates($actor, $door)))->toBeFalse('a handled event was called waiting');
    });
})->with('questions');

it('FS-01: a new ticket whose list row was not made yet counts as waiting too', function (): void {
    committedUpdates(function (string $tenantId, User $actor): void {
        bindTenant($tenantId);
        [$new] = inboxTicketRow($tenantId, anotherConversation($tenantId, 'no-row-yet'), 'open');
        relayedEvent($tenantId, 'ticket.created', 45, $new->identifier());

        forgetBeat($tenantId);
        expect(bannerShows(askUpdates($actor, 'heartbeat')))->toBeTrue('a new ticket is missing from the list and nobody is told');
    });
});

it('FS-01: no time known and nothing is late — a list row that is old or missing for a GOOD reason raises no banner', function (string $kind, string $case): void {
    committedUpdates(function (string $tenantId, User $actor, Ticket $ticket) use ($kind, $case): void {
        $named = match ($case) {
            'a ticket that does not exist' => (string) Str::uuid7(),
            'names no ticket' => null,
            default => $ticket->identifier(),
        };
        if (in_array($case, ['spam', 'closed'], true)) { // the worker made its row also for these
            DB::table('tickets')->where('id', $ticket->identifier())->update(['status' => $case]);
            $event = relayedEvent($tenantId, $kind, 45, $named);
            listRowAged($ticket->identifier(), 600);
            runListProjector($event);
        } else {
            listRowAged($ticket->identifier(), $case === 'too young' ? 600 : 900);
            relayedEvent($tenantId, $kind, $case === 'too young' ? 5 : 45, $named);
        }

        forgetBeat($tenantId);
        $answer = askUpdates($actor, 'heartbeat');
        expect(bannerShows($answer))->toBeFalse("{$case}: a false \"Live updates delayed\"")
            ->and($answer->json('projector_stale_seconds'))->toBeNull();
    });
})->with([
    'a ticket marked as spam, handled' => ['ticket.spam_marked', 'spam'],
    'a closed ticket, handled' => ['ticket.closed', 'closed'],
    'a merge names two tickets, not one' => ['ticket.merged', 'names no ticket'],
    'an event without a ticket' => ['kb.variant.submitted', 'names no ticket'],
    'a ticket that is not there (erased)' => ['ticket.closed', 'a ticket that does not exist'],
    'a failed reply: this kind does not always stamp the row' => ['message.failed', 'names the ticket'],
    'a kind the list worker never gets' => ['ticket.routed', 'names the ticket'],
    'an event that is only a moment old' => ['ticket.status_changed', 'too young'],
]);

it('FS-01: every kind that counts by the list row really stamps it — a new kind that does not is found here', function (): void {
    [$tenantId, $actor, , $ticket] = updatesWaitingScene();
    bindTenant($tenantId);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $kinds = ProjectorStatus::stampingEvents();
    expect($kinds)->toContain('ticket.created', 'ticket.status_changed', 'ticket.assigned')->not->toContain('ticket.merged')->not->toContain('ticket.split')->not->toContain('ticket.routed');

    foreach ($kinds as $kind) {
        $payload = array_fill_keys(EventCatalog::definition($kind)['payload'], null);
        foreach ($payload as $key => $nothing) {
            $payload[$key] = str_ends_with($key, '_id') ? $actor->identifier() : 'fixture';
        }
        listRowAged($ticket->identifier(), 600);
        runListProjector(inboxSeedEvent($kind, ['tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(), 'conversation_id' => $ticket->conversation_id] + $payload));
        expect(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->whereRaw("updated_at > clock_timestamp() - interval '60 seconds'")->exists())
            ->toBeTrue("{$kind} is counted by the list row but does not stamp it");
    }
});

it('FR-28: the Away person\'s question carries the answer and changes NOTHING — no sign of life, still Away, no event', function (): void {
    [$tenantId, $actor] = updatesWaitingScene();
    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/status', ['status' => 'away'])->assertOk();
    bindTenant($tenantId);
    waitingInOutbox($tenantId, 45);
    forgetBeat($tenantId);
    $row = (array) DB::table('agent_statuses')->where('user_id', $actor->identifier())->first();
    $events = DB::table('outbox')->where('name', 'agent.status_changed')->count();

    $answer = askUpdates($actor, 'status');

    bindTenant($tenantId);
    expect(bannerShows($answer))->toBeTrue()
        ->and($answer->json('status'))->toBe('away')
        ->and((int) Redis::connection('volatile')->exists("t:{$tenantId}:agent_heartbeat:{$actor->identifier()}"))->toBe(0, 'only looking at the list counted as being present')
        ->and((array) DB::table('agent_statuses')->where('user_id', $actor->identifier())->first())->toBe($row)
        ->and(DB::table('outbox')->where('name', 'agent.status_changed')->count())->toBe($events)
        ->and(app(AgentStatus::class)->current($actor->identifier())['status'])->toBe('away');
});

it('FS-01: the database is asked only when it must be — a fresh sign of life costs no query on outbox or events', function (string $door): void {
    [$tenantId, $actor] = updatesWaitingScene();
    waitingInOutbox($tenantId, 45);
    beatAged($tenantId, 3);
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        if (preg_match('/"(outbox|events)"/', $query->sql) === 1) {
            $asked[] = $query->sql;
        }
    });

    expect(bannerShows(askUpdates($actor, $door)))->toBeFalse()->and($asked)->toBe([]);
})->with('questions');
