<?php

declare(strict_types=1);

use App\Domain\Kb\Feedback\FeedbackRefused;
use App\Domain\Kb\Feedback\FeedbackWriter;
use App\Domain\Sms\Broadcasts\BroadcastWriter;
use App\Domain\Telegram\Direct\CommandHandler;
use App\Domain\Tickets\Bulk\BulkOperation;
use App\Domain\Tickets\Followers\TicketFollowers;
use App\Jobs\Sms\BroadcastChunkJob;
use App\Jobs\Sms\SendSmsJob;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Jobs\Telegram\WindowReopenConsumer;
use App\Jobs\Tickets\TicketBulkJob;
use App\Models\Customer;
use App\Models\SmsTemplate;
use App\Models\TelegramBot;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use App\Support\Timers\DueSet;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Sms/PipelineSupport.php';
require_once __DIR__.'/../Kb/KbSceneHelpers.php';

/*
|--------------------------------------------------------------------------
| Doc 01 T-03 — PUBLISHING WITH NO SURROUNDING TRANSACTION
|--------------------------------------------------------------------------
| A queue worker and a web request have no transaction open. The rest of the suite runs inside
| the harness transaction, which hides a publish() that relies on one. Every case here commits
| its fixtures first, asserts transactionLevel() === 0 on both sides of the work, and runs jobs
| through their own middleware, as a worker does.
*/

/** Commit the fixtures, run the work with no transaction open, and clean up whatever happens. */
function withNoTransaction(callable $work): void
{
    $tenantId = app(TenantContext::class)->tenantId();
    try {
        commitFixtures();
        expect(DB::transactionLevel())->toBe(0, 'a transaction is open — this would not be a worker');
        $work();
        expect(DB::transactionLevel())->toBe(0, 'the work left a transaction open');
    } finally {
        cleanupTenants([$tenantId]);
        // A sweep reads 500 candidates at a time: 501 left behind would hide the next test's own.
        $timers = app(DueSet::class);
        foreach (['sms_queued_ttl', 'sms_hold_release'] as $kind) {
            foreach ($timers->due($kind, PHP_INT_MAX, 100_000) as $member) {
                if (DueSet::parseMember($member)[0] === $tenantId) {
                    $timers->cancel($kind, $member);
                }
            }
        }
    }
}

/** @return list<array<string, mixed>> */
function publishedPayloads(string $name): array
{
    return array_values(DB::table('outbox')->where('name', $name)->orderBy('id')->pluck('payload')
        ->map(static fn ($p): array => (array) json_decode((string) $p, true))->all());
}

/** The database refuses the FIRST insert into $table that carries $value, once. */
function refuseInsertOnce(string $table, string $value): void
{
    $refused = false;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$refused, $table, $value): void {
        if (! $refused && str_starts_with($sql, 'insert into "'.$table.'"') && in_array($value, $bindings, true)) {
            $refused = true;
            throw new RuntimeException($table.' unavailable (fixture)');
        }
    });
}

/** One delivery of a job whose class the fake queue records: through its own middleware, as a worker does. */
function deliver(TicketBulkJob|BroadcastChunkJob $job): void
{
    app(Pipeline::class)->send($job)->through($job->middleware())->then(static fn (object $j): mixed => app()->call([$j, 'handle']));
}

function auditRows(string $actionKey): int
{
    return DB::table('audit_log')->where('action_key', $actionKey)->count();
}

// ── RouteTelegramUpdate: telegram.bot_blocked / telegram.bot_unblocked ─────────────────────────

function chatMemberBot(): string
{
    activateTenant(createTenant());

    return TelegramBot::query()->create([
        'telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999), 'username' => 'fixture_member_bot',
        'display_name' => 'Fixture Member Bot', 'mode' => 'direct',
    ])->id;
}

/** @return array<string, mixed> */
function chatMemberUpdate(int $updateId, string $status, int $chatId = 900001): array
{
    return ['update_id' => $updateId, 'my_chat_member' => ['chat' => ['id' => $chatId, 'type' => 'private'], 'new_chat_member' => ['status' => $status]]];
}

it('FR-15 on a worker: a block and an unblock each reach the outbox', function (string $status, string $event): void {
    $botId = chatMemberBot();

    withNoTransaction(function () use ($botId, $status, $event): void {
        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(71, $status));

        expect(publishedPayloads($event))->toEqual([[
            'tenant_id' => app(TenantContext::class)->tenantId(), 'bot_id' => $botId, 'external_chat_id' => '900001',
        ]]);
    });
})->with([['kicked', 'telegram.bot_blocked'], ['member', 'telegram.bot_unblocked']]);

it('C-09: the SAME block update delivered again adds nothing, also when the first event has left the outbox — a NEW update, or another bot\'s, is a new event', function (): void {
    $botId = chatMemberBot();
    $otherBot = TelegramBot::query()->create([
        'telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999), 'username' => 'fixture_other_bot',
        'display_name' => 'Fixture Other Bot', 'mode' => 'direct',
    ])->id;

    withNoTransaction(function () use ($botId, $otherBot): void {
        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(71, 'kicked'));
        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(71, 'kicked'));
        expect(publishedPayloads('telegram.bot_blocked'))->toHaveCount(1, 'a redelivery published a second event');

        // Relayed and pruned: only the events log remembers it now.
        $row = DB::table('outbox')->where('name', 'telegram.bot_blocked')->first();
        DB::table('events')->insert([
            'id' => $row->event_id, 'tenant_id' => $row->tenant_id, 'name' => $row->name,
            'schema_version' => $row->schema_version, 'payload' => $row->payload, 'causation_id' => $row->causation_id,
        ]);
        DB::connection('pgsql_platform')->table('outbox')->where('id', $row->id)->delete();
        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(71, 'kicked'));
        expect(publishedPayloads('telegram.bot_blocked'))->toHaveCount(0, 'a late redelivery published the event again');

        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(72, 'member'));
        RouteTelegramUpdate::dispatchSync($botId, chatMemberUpdate(73, 'kicked'));
        RouteTelegramUpdate::dispatchSync($otherBot, chatMemberUpdate(71, 'kicked'));
        expect(publishedPayloads('telegram.bot_unblocked'))->toHaveCount(1)
            ->and(array_column(publishedPayloads('telegram.bot_blocked'), 'bot_id'))->toBe([$botId, $otherBot]);
    });
});

// ── WindowReopenConsumer: telegram.window.reopened ────────────────────────────────────────────

/** @return array{conversation: string, assignee: string, event: string} an EXPIRED window and the customer message that reopens it */
function expiredWindowScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $tenantId = bindTenant($tenant);
    $assignee = User::factory()->create()->identifier();
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $assignee]);

    $conversationId = (string) Str::uuid7();
    DB::table('conversations')->insert([
        'id' => $conversationId, 'tenant_id' => $tenantId, 'channel' => 'telegram', 'channel_ref_id' => 'bot-w',
        'business_connection_id' => 'conn-w', 'external_chat_id' => 'chat-w', 'customer_id' => $conversation->customer_id,
        'state' => 'active', 'open_ticket_id' => $ticket->identifier(), 'reply_window_state' => 'expired',
    ]);
    $messageId = (string) Str::uuid7();
    DB::table('messages')->insert([
        'id' => $messageId, 'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'direction' => 'in',
        'author_type' => 'customer', 'author_id' => $conversation->customer_id, 'kind' => 'text', 'body' => 'still there?',
        'external_message_id' => 'ext-w',
    ]);

    return ['conversation' => $conversationId, 'assignee' => $assignee, 'event' => inboxSeedEvent('message.received', [
        'tenant_id' => $tenantId, 'conversation_id' => $conversationId, 'message_id' => $messageId,
    ])];
}

it('FR-24 on a worker: the window opens AND the event names the assignee, once, also after a redelivery', function (): void {
    $s = expiredWindowScene();

    withNoTransaction(function () use ($s): void {
        WindowReopenConsumer::dispatchSync($s['event']);
        WindowReopenConsumer::dispatchSync($s['event']);

        expect(DB::table('conversations')->where('id', $s['conversation'])->value('reply_window_state'))->toBe('open');
        $reopened = publishedPayloads('telegram.window.reopened');
        expect($reopened)->toHaveCount(1)
            ->and($reopened[0]['assignee_id'])->toBe($s['assignee'])
            ->and($reopened[0]['conversation_id'])->toBe($s['conversation']);
    });
});

it('T-03: when the reopened event cannot be saved the window stays expired, so the retry still reopens it and still tells the assignee', function (): void {
    $s = expiredWindowScene();

    withNoTransaction(function () use ($s): void {
        refuseInsertOnce('outbox', 'telegram.window.reopened');
        expect(fn () => WindowReopenConsumer::dispatchSync($s['event']))->toThrow(RuntimeException::class, 'outbox unavailable');
        expect(DB::table('conversations')->where('id', $s['conversation'])->value('reply_window_state'))->toBe('expired', 'the window reopened without its event');

        WindowReopenConsumer::dispatchSync($s['event']);
        expect(DB::table('conversations')->where('id', $s['conversation'])->value('reply_window_state'))->toBe('open')
            ->and(publishedPayloads('telegram.window.reopened'))->toHaveCount(1);
    });
});

// ── TicketBulkJob: ticket.bulk_completed + its audit entry ────────────────────────────────────

/** @return array{job: string, open: string} two tickets that may close around one that may not */
function bulkCloseScene(): array
{
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $tenantId = bindTenant($tenant);
    $actor = ticketActor(['tickets.close', 'tickets.view'], 'Fixture Worker Bulk Role');
    $open = machineClosedTicket(anotherConversation($tenantId, 'b'), 'open');
    $ids = [
        machineClosedTicket(anotherConversation($tenantId, 'a'), 'resolved')->identifier(),
        $open->identifier(),
        machineClosedTicket(anotherConversation($tenantId, 'c'), 'resolved')->identifier(),
    ];
    Queue::fake([TicketBulkJob::class]);

    return ['job' => app(BulkOperation::class)->submit($actor, 'close', $ids), 'open' => $open->identifier()];
}

it('FR-25/SEC-03 on a worker: the batch finishes with ONE event and ONE audit entry, also after a redelivery', function (): void {
    $s = bulkCloseScene();

    withNoTransaction(function () use ($s): void {
        deliver(new TicketBulkJob($s['job']));
        deliver(new TicketBulkJob($s['job']));

        expect(DB::table('ticket_bulk_jobs')->where('id', $s['job'])->value('status'))->toBe('completed');
        $completed = publishedPayloads('ticket.bulk_completed');
        expect($completed)->toHaveCount(1)
            ->and($completed[0]['ok'])->toBe(2)
            ->and($completed[0]['failed'])->toEqual([['ticket_id' => $s['open'], 'reason' => 'illegal_transition']]);
        expect(DB::table('audit_log')->where('action_key', 'ticket.bulk_completed')->where('entity_id', $s['job'])->count())->toBe(1);
    });
});

it('T-03: when the bulk event or its audit entry cannot be saved the batch is NOT marked completed, and the retry writes both once without redoing any ticket', function (string $table): void {
    $s = bulkCloseScene();

    withNoTransaction(function () use ($s, $table): void {
        refuseInsertOnce($table, 'ticket.bulk_completed');
        expect(fn () => deliver(new TicketBulkJob($s['job'])))->toThrow(RuntimeException::class, $table.' unavailable');
        expect(DB::table('ticket_bulk_jobs')->where('id', $s['job'])->value('status'))->toBe('running', 'the batch was completed without its event and audit entry')
            ->and(publishedPayloads('ticket.bulk_completed'))->toHaveCount(0)
            ->and(auditRows('ticket.bulk_completed'))->toBe(0);
        $closes = count(publishedPayloads('ticket.closed'));

        deliver(new TicketBulkJob($s['job']));
        expect(DB::table('ticket_bulk_jobs')->where('id', $s['job'])->value('status'))->toBe('completed');
        $completed = publishedPayloads('ticket.bulk_completed');
        expect($completed)->toHaveCount(1)->and($completed[0]['ok'])->toBe(2)->and($completed[0]['failed'])->toHaveCount(1)
            ->and(auditRows('ticket.bulk_completed'))->toBe(1)
            ->and(count(publishedPayloads('ticket.closed')))->toBe($closes);
    });
})->with(['outbox', 'audit_log']);

// ── BroadcastChunkJob: sms.broadcast.progress ─────────────────────────────────────────────────

/** A launched broadcast to the scene customer + $extra others; its sends and chunks are recorded, never run. */
function launchedBroadcast(int $extra): string
{
    $scene = smsPipeScene(['sms.send', 'tickets.view', 'sms.templates.view', 'sms.gateways.manage']);
    $tenantId = $scene['tenant']->identifier();
    $customers = $identities = [];
    for ($i = 0; $i < $extra; $i++) {
        $id = (string) Str::uuid7();
        $customers[] = ['id' => $id, 'tenant_id' => $tenantId, 'display_name' => 'Fixture Audience '.$i, 'username' => '@fixture_chunk_'.$i, 'is_shell' => true, 'created_source' => 'staff'];
        $identities[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'customer_id' => $id, 'channel' => 'sms', 'external_user_id' => 'chunk-'.$i, 'type' => 'phone', 'value' => sprintf('+25190000%04d', 2000 + $i), 'source' => 'staff'];
    }
    foreach (array_chunk($customers, 250) as $rows) {
        DB::table('customers')->insert($rows);
    }
    foreach (array_chunk($identities, 250) as $rows) {
        DB::table('customer_identities')->insert($rows);
    }

    Queue::fake([SendSmsJob::class, BroadcastChunkJob::class]);
    $template = SmsTemplate::query()->where('event', 'service_announcement')->where('language', 'en')->firstOrFail();
    $broadcast = app(BroadcastWriter::class)->create('Fixture worker broadcast', $template->identifier(), [], $scene['user']);
    app(BroadcastWriter::class)->launch($broadcast, $scene['user'], null);

    return $broadcast->identifier();
}

/** One delivery of a chunk. Its follow-up is recorded by the fake queue, so a test can redeliver any chunk. */
function workChunk(string $broadcastId, ?string $after = null): void
{
    deliver(new BroadcastChunkJob($broadcastId, $after));
}

it('T-07 on a worker: a one-chunk broadcast reports progress, completes, and leaves "sending" — once, also after a redelivery', function (): void {
    $broadcastId = launchedBroadcast(3);

    withNoTransaction(function () use ($broadcastId): void {
        workChunk($broadcastId);
        workChunk($broadcastId);

        expect(DB::table('sms_broadcasts')->where('id', $broadcastId)->value('state'))->toBe('done')
            ->and(DB::table('sms_messages')->where('broadcast_id', $broadcastId)->count())->toBe(4)
            ->and(publishedPayloads('sms.broadcast.progress'))->toHaveCount(1)
            ->and(publishedPayloads('sms.broadcast.completed'))->toHaveCount(1);
    });
});

it('T-07 on a worker: past 500 recipients the next chunk IS dispatched; a chunk delivered twice reports once and still hands over', function (): void {
    $broadcastId = launchedBroadcast(BroadcastChunkJob::CHUNK);   // + the scene customer = 501

    withNoTransaction(function () use ($broadcastId): void {
        $handovers = static fn (): array => Queue::pushed(BroadcastChunkJob::class, static fn (BroadcastChunkJob $j): bool => $j->afterCustomerId !== null)
            ->map(static fn (BroadcastChunkJob $j): ?string => $j->afterCustomerId)->values()->all();

        workChunk($broadcastId);
        expect($handovers())->toHaveCount(1, 'the second chunk was never dispatched')
            ->and(DB::table('sms_broadcasts')->where('id', $broadcastId)->value('state'))->toBe('sending')
            ->and(publishedPayloads('sms.broadcast.progress'))->toHaveCount(1);

        // The worker died before it could confirm the job: the same chunk arrives again.
        workChunk($broadcastId);
        expect(publishedPayloads('sms.broadcast.progress'))->toHaveCount(1, 'one chunk reported its progress twice')
            ->and(DB::table('sms_messages')->where('broadcast_id', $broadcastId)->count())->toBe(BroadcastChunkJob::CHUNK)
            ->and(array_unique($handovers()))->toHaveCount(1)
            ->and($handovers())->toHaveCount(2, 'a redelivered chunk must hand over again: the first push may never have happened');

        workChunk($broadcastId, $handovers()[0]);
        workChunk($broadcastId, $handovers()[0]);
        expect(DB::table('sms_broadcasts')->where('id', $broadcastId)->value('state'))->toBe('done')
            ->and(DB::table('sms_messages')->where('broadcast_id', $broadcastId)->count())->toBe(BroadcastChunkJob::CHUNK + 1)
            ->and(publishedPayloads('sms.broadcast.progress'))->toHaveCount(2)
            ->and(publishedPayloads('sms.broadcast.completed'))->toHaveCount(1);
    });
});

it('T-03: when a broadcast event cannot be saved nothing of the report stays, and the retry finishes the broadcast', function (string $event): void {
    $broadcastId = launchedBroadcast(1);
    // An opted-out recipient lands as `skipped`, which moves a counter.
    app(App\Domain\Sms\OptOut\OptOutRegistry::class)->addByStaff('+251900002000', 'fixture opt-out', User::query()->firstOrFail()->identifier());

    withNoTransaction(function () use ($broadcastId, $event): void {
        refuseInsertOnce('outbox', $event);
        expect(fn () => workChunk($broadcastId))->toThrow(RuntimeException::class, 'outbox unavailable');
        $row = DB::table('sms_broadcasts')->where('id', $broadcastId)->first(['state', 'skipped']);
        expect($row->state)->toBe('sending')
            ->and((int) $row->skipped)->toBe(0, 'the counters were saved without their event')
            ->and(publishedPayloads('sms.broadcast.progress'))->toHaveCount(0);

        workChunk($broadcastId);
        $row = DB::table('sms_broadcasts')->where('id', $broadcastId)->first(['state', 'skipped']);
        expect($row->state)->toBe('done')->and((int) $row->skipped)->toBe(1)
            ->and(publishedPayloads('sms.broadcast.progress'))->toHaveCount(1)
            ->and(publishedPayloads('sms.broadcast.completed'))->toHaveCount(1);
    });
})->with(['sms.broadcast.progress', 'sms.broadcast.completed']);

it('FR-17: a broadcast canceled while its last chunk is finishing stays canceled — it is never turned into "done"', function (): void {
    $broadcastId = launchedBroadcast(1);

    withNoTransaction(function () use ($broadcastId): void {
        // The cancel lands right after the last recipient, before the chunk writes its report.
        $canceled = false;
        DB::connection()->beforeExecuting(function () use (&$canceled, $broadcastId): void {
            $platform = DB::connection('pgsql_platform');
            if (! $canceled && $platform->table('sms_messages')->where('broadcast_id', $broadcastId)->count() === 2) {
                $canceled = true;
                $platform->table('sms_broadcasts')->where('id', $broadcastId)->update(['state' => 'canceled']);
            }
        });

        workChunk($broadcastId);
        expect($canceled)->toBeTrue()
            ->and(DB::table('sms_broadcasts')->where('id', $broadcastId)->value('state'))->toBe('canceled')
            ->and(publishedPayloads('sms.broadcast.completed'))->toHaveCount(0);
    });
});

// ── The three places found by reading ─────────────────────────────────────────────────────────

it('FR-18 on a web request: unfollowing removes the follower with ONE event and ONE audit entry; a second click adds nothing', function (): void {
    [$tenant, , $ticket] = ticketFixture('open');
    activateTenant($tenant);
    bindTenant($tenant);
    $user = grantAllPermissions(User::factory()->create());
    app(TicketFollowers::class)->follow($ticket, $user);
    runListProjector(relayOutboxRow('ticket.follower_added'));   // the page finds the ticket through its list row

    withNoTransaction(function () use ($tenant, $ticket, $user): void {
        foreach ([1, 2] as $click) {
            test()->actingAs($user, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/unfollow')->assertOk();
            bindTenant($tenant);
        }

        expect(app(TicketFollowers::class)->followerIds($ticket))->toBe([])
            ->and(publishedPayloads('ticket.follower_removed'))->toHaveCount(1)
            ->and(auditRows('ticket.follower_removed'))->toBe(1);
    });
});

it('T-03: when the unfollow event or audit entry cannot be saved the person still follows', function (string $table): void {
    [$tenant, , $ticket] = ticketFixture('open');
    activateTenant($tenant);
    bindTenant($tenant);
    $user = grantAllPermissions(User::factory()->create());
    app(TicketFollowers::class)->follow($ticket, $user);

    withNoTransaction(function () use ($ticket, $user, $table): void {
        refuseInsertOnce($table, 'ticket.follower_removed');
        expect(fn () => app(TicketFollowers::class)->unfollow($ticket, $user))->toThrow(RuntimeException::class, $table.' unavailable');
        expect(app(TicketFollowers::class)->followerIds($ticket))->toBe([$user->identifier()])
            ->and(publishedPayloads('ticket.follower_removed'))->toHaveCount(0)
            ->and(auditRows('ticket.follower_removed'))->toBe(0);
    });
})->with(['outbox', 'audit_log']);

it('A-48 on a web request: the first refused vote of the day is refused politely and raises ONE anomaly event', function (): void {
    $s = kbScene();
    $a = kbArticle($s, '[FIXTURE] Worker limits');
    test()->actingAs($s['admin'], 'staff')->postJson('https://localhost/admin/kb/variants/'.$a['variant_id'].'/publish')->assertOk();
    bindTenant($s['tenant']);
    app(SettingsRepository::class)->set('kb.feedback.rate_per_hour', 1, tenantSurface: false);

    withNoTransaction(function () use ($a): void {
        $vote = static fn () => app(FeedbackWriter::class)->customer($a['variant_id'], 'fixture-bomber', 1, null, 'widget');
        $vote();
        expect($vote)->toThrow(FeedbackRefused::class);
        expect($vote)->toThrow(FeedbackRefused::class);

        $anomalies = publishedPayloads('kb.feedback.anomaly');
        expect($anomalies)->toHaveCount(1)->and($anomalies[0]['variant_id'])->toBe($a['variant_id']);
    });
});

it('FR-25 /human outside a transaction: the hand-off request reaches the outbox once', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    bindTenant($tenant);

    withNoTransaction(function () use ($conversation): void {
        app(CommandHandler::class)->human($conversation->identifier(), 'chat-h');

        $requested = publishedPayloads('telegram.handoff_requested');
        expect($requested)->toHaveCount(1)->and($requested[0]['conversation_id'])->toBe($conversation->identifier());
    });
});
