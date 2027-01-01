<?php

declare(strict_types=1);

use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Reopen\ReopenTicket;
use App\Domain\Tickets\Timers\TicketTimers;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Models\Ticket;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventPublisher;
use App\Support\Events\OutboxRelay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| ADR 0011 — the relay dispatches durable consumers; FS-02 — the catch-up drill
|--------------------------------------------------------------------------
|
| "FS-02's 'catches up from the backlog' is satisfied by queue durability plus
| re-drive, and must be proven by test: kill the consumer between persist and
| reopen, re-drive, assert the reopen lands exactly once." — ADR 0011, verbatim.
|
| The dispatch tests run the REAL relay on the platform connection against
| committed fixtures (the OutboxChaosTest pattern); the kill runs inside the
| consumer's own transaction, which is what a worker death mid-flight leaves
| behind once Postgres reaps the connection: a rolled-back attempt and a job the
| queue re-drives.
|
| The job is executed directly here, tenant bound, as the queue WORKER would run
| it — in production the relay process never executes consumers inline, so a test
| that ran the job inside the relay's platform closure would prove a path that
| does not exist.
|
*/

beforeEach(function (): void {
    Redis::connection('durable')->del(TicketTimers::ZSET);
});

test('ADR 0011: the dispatch map is a registry, and message.received maps to exactly its three deliberate consumers', function () {
    // S23 step 8: WindowReopenConsumer joined message.received DELIBERATELY
    // (Doc 05 FR-24 reopen). S07 step 2: ListProjectorConsumer joined
    // DELIBERATELY (Doc 07 T-01 — activity/snippet/unread recompute). This
    // guard catches SILENT additions — a deliberate one updates it, and the
    // exact-list assertion still fails a stray consumer.
    expect(ConsumerRegistry::consumersFor('message.received'))->toBe([
        TicketReopenConsumer::class,
        App\Jobs\Telegram\WindowReopenConsumer::class,
        App\Jobs\Inbox\ListProjectorConsumer::class,
        // S08 step 3: the Doc 08 rollup maintainer joins DELIBERATELY (FR-03;
        // contract fixtures doc08-events.json + doc08.json) — the pin moves
        // WITH the registry change, which is this guard doing its job.
        App\Jobs\Customers\RollupConsumer::class,
        // Doc 09 (S09 step 6): ClassifyInboundMessage joined DELIBERATELY —
        // the FR-10 step-6 subscriber; the pin moves WITH the registry
        // change, again (the routine line's fourth application).
        App\Jobs\Ai\ClassifyInboundMessage::class,
        // Doc 12 (S12 step 4): AutomationEventConsumer joined DELIBERATELY —
        // the FR-01 message.received trigger (ADR 0011; fixture doc12.json);
        // the pin moves WITH the registry change, the routine line again.
        App\Jobs\Automation\AutomationEventConsumer::class,
        // Doc 12 (S12 step 6): the SLA lifecycle consumer — EC-02's re-arm rides
        // customer messages; the pin moves WITH the registry change, again.
        App\Jobs\Sla\SlaLifecycleConsumer::class,
        // Doc 13 (S13 step 5): PreChat lands form answers that rode the message's envelope
        // (fixture doc13.json) — the pin moves WITH the registry change, the routine line.
        App\Jobs\Webchat\PreChatConsumer::class,
        // ADR 0082: the bot's own answers (commands, menu presses, form questions, scores).
        App\Jobs\Telegram\BotTurnConsumer::class,
        // Doc 15 (S15): ReportTouchConsumer joins DELIBERATELY and LAST (FR-04, ADR 0065; fixture doc15.json): it notes which
        // numbers are to be counted again, after every consumer a customer waits for.
        App\Jobs\Reports\ReportTouchConsumer::class,
    ])
        // S07/S08: ticket.created carries the projector + the Doc 08 rollup
        // maintainer — the "no silent growth" posture continues, new baseline pinned.
        // S08 step 8: CustomerSearchIndexer joins DELIBERATELY (T-04's scope
        // arrays refresh on assignment change; contract fixtures
        // doc08-events.json + doc08.json) — this guard fired on CI exactly as
        // designed, and the pin moves WITH the registry change, again.
        // S09 step 11: GenerateTicketSubject joined ticket.created (Doc 06 FR-03's generation half) — the pin moves WITH the registry, same commit.
        // S11 step 5: TicketCreatedRouter joined ticket.created DELIBERATELY (Doc 11 FR-07's created trigger,
        // durable per ADR 0011; contract fixture doc11.json) — the pin moves WITH the registry change, again.
        ->and(ConsumerRegistry::consumersFor('ticket.created'))->toBe([App\Jobs\Inbox\ListProjectorConsumer::class, App\Jobs\Customers\RollupConsumer::class, App\Jobs\Customers\CustomerSearchIndexer::class, App\Jobs\Ai\GenerateTicketSubject::class, App\Jobs\Routing\TicketCreatedRouter::class, App\Jobs\Automation\AutomationEventConsumer::class, App\Jobs\Sla\SlaLifecycleConsumer::class, App\Jobs\Webchat\PreChatConsumer::class, App\Jobs\Sms\Consumers\TicketCreatedSms::class, App\Jobs\Inbox\ConversationSignalConsumer::class, App\Jobs\Reports\ReportTouchConsumer::class], 'ticket.created must map to exactly the projector + rollups + search indexer + the Doc 09 subject generator + the Doc 11 created router + the Doc 12 automation and SLA consumers + the Doc 13 PreChat snapshot + the Doc 14 SMS consumer + the Doc 07 conversation signal + the Doc 15 report touch, last (S07 step 2 / S08 steps 3 and 8 / S09 step 11 / S11 step 5 / S12 steps 4+6 / S13 step 5 / S14 step 6 / S15 — CONSUMER AMENDMENT 1, the pin moves WITH the registry, the routine line)')
        ->and(ConsumerRegistry::consumersFor('tenant.provisioned'))->toBe([App\Jobs\Kb\KnowledgeBaseSeederConsumer::class, App\Jobs\Fields\CustomerFieldSeederConsumer::class], 'S12 batch D (P-FIELDS): the customer-field trio seeder joined DELIBERATELY; S10 step 8: the catalog\'s DECLARED Doc10/KnowledgeBaseSeeder consumer, implemented (A-45 as ruled) — nothing else grows silently');
});

test('ADR 0011: relaying a mapped event queues the consumer once — event id, tenant and correlation stamped — and a relay re-run re-dispatches nothing', function () {
    [$tenant, $conversation] = ticketFixture('open');
    $tenantId = $tenant->identifier();

    // A real publish, exactly as InboundPersister does it: in the business
    // transaction, through the outbox.
    $messageId = reopenCustomerMessage($tenantId, $conversation->identifier());
    $eventId = DB::transaction(fn (): string => app(EventPublisher::class)->publish('message.received', [
        'tenant_id' => $tenantId,
        'message_id' => $messageId,
        'conversation_id' => $conversation->identifier(),
        'customer_id' => $conversation->customer_id,
        'kind' => 'text',
    ]));

    $row = DB::table('outbox')->where('event_id', $eventId)->first();
    commitFixtures();

    try {
        Queue::fake();

        $relayed = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());
        expect($relayed)->toBeGreaterThan(0);

        Queue::assertPushed(TicketReopenConsumer::class, function (TicketReopenConsumer $job) use ($eventId, $tenantId, $row): bool {
            return $job->eventId === $eventId
                && $job->tenantId === $tenantId
                && $job->correlationId === $row->correlation_id   // C-14 survives the relay hop
                && $job->queue === 'automation';
        });
        Queue::assertPushed(TicketReopenConsumer::class, 1);

        // "a relay restart re-dispatches nothing already relayed" (ADR 0011).
        $second = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());
        expect($second)->toBe(0);
        Queue::assertPushed(TicketReopenConsumer::class, 1);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

test('FS-02 drill: kill the consumer between persist and reopen; re-drive lands the reopen EXACTLY once; a third delivery changes nothing', function () {
    [$tenant] = ticketFixture('open');
    $tenantId = $tenant->identifier();

    // A closed-within-window ticket and the customer's follow-up, all app-side —
    // the drill is about the CONSUMER's crash recovery, not the relay's.
    $conv = anotherConversation($tenantId, 'drill');
    $ticket = machineClosedTicket($conv);
    $messageId = reopenCustomerMessage($tenantId, $conv->identifier());
    $eventId = reopenSeedEvent($conv, $messageId);

    $reopenedEvents = fn (): int => DB::table('outbox')->where('name', 'ticket.reopened')->count();

    // ── Attempt 1: THE KILL — mid-transaction, after the status UPDATE ran and
    // before it committed. Everything the attempt persisted must vanish with it.
    $armed = true;
    DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$armed): void {
        if ($armed && str_contains($query->sql, 'update "tickets"') && str_contains($query->sql, '"status"')) {
            throw new RuntimeException('drill: worker died between persist and reopen');
        }
    });

    try {
        runReopenConsumer($eventId);
        $this->fail('the kill hook did not fire — the drill proved nothing');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('drill: worker died');
    } finally {
        $armed = false;
    }

    $ticket->refresh();
    expect($ticket->status())->toBe(TicketStatus::Closed, 'the killed attempt must leave NO trace')
        ->and($ticket->reopened_count)->toBe(0)
        ->and($reopenedEvents())->toBe(0, 'an event survived a rolled-back attempt — outbox atomicity is broken');

    // ── Attempt 2: THE RE-DRIVE. Same job, same event id, world untouched.
    runReopenConsumer($eventId);

    $ticket->refresh();
    expect($ticket->status())->toBe(TicketStatus::Open, 'the re-driven consumer must complete the reopen')
        ->and($ticket->reopened_count)->toBe(1, 'EXACTLY once')
        ->and($reopenedEvents())->toBe(1, 'EXACTLY one ticket.reopened');

    // ── Attempt 3: DUPLICATE DELIVERY (C-09's at-least-once, arriving late).
    runReopenConsumer($eventId);

    $ticket->refresh();
    expect($ticket->reopened_count)->toBe(1, 'a duplicate delivery re-reopened')
        ->and($reopenedEvents())->toBe(1)
        ->and(Ticket::query()->where('conversation_id', $conv->identifier())->count())->toBe(1, 'a duplicate delivery minted a ticket');
});

test('FS-02 end-to-end: relay dispatch → worker-style execution → the closed ticket is reopened, once', function () {
    [$tenant] = ticketFixture('open');
    $tenantId = $tenant->identifier();

    $conv = anotherConversation($tenantId, 'e2e');
    $ticket = machineClosedTicket($conv);
    $messageId = reopenCustomerMessage($tenantId, $conv->identifier());

    $eventId = DB::transaction(fn (): string => app(EventPublisher::class)->publish('message.received', [
        'tenant_id' => $tenantId,
        'message_id' => $messageId,
        'conversation_id' => $conv->identifier(),
        'customer_id' => $conv->customer_id,
        'kind' => 'text',
    ]));

    commitFixtures();

    try {
        Queue::fake();
        asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());

        /** @var TicketReopenConsumer $job */
        $job = Queue::pushed(TicketReopenConsumer::class)->first();
        expect($job)->not->toBeNull('the relay never dispatched the consumer');

        // Execute as the worker would: tenant bound (the job middleware's doing in
        // production), handler invoked with its real collaborators.
        asTenant($tenant, fn () => $job->handle(app(ReopenTicket::class), app(CreateTicket::class)));

        asTenant($tenant, function () use ($ticket, $conv): void {
            $ticket->refresh();
            expect($ticket->status())->toBe(TicketStatus::Open, 'the event did not reopen the ticket end-to-end')
                ->and($ticket->reopened_count)->toBe(1)
                ->and(Ticket::query()->where('conversation_id', $conv->identifier())->count())->toBe(1);
        });
    } finally {
        cleanupTenants([$tenantId]);
    }
});
