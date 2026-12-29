<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\DecisionLog\DecisionWriter;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Retrieval\KbIndexer;
use App\Domain\Ai\Rg\RgOverride;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Models\Conversation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| A customer message without a ticket (Doc 09 FR-07/FR-12, Doc 06 FR-11)
|--------------------------------------------------------------------------
|
| The first ticket of a conversation is made in ONE place: the job
| ClassifyInboundMessage on the queue "ai", which hands the conversation to a
| human (Doc 06's createFromHandoff). That job lives in the queue cache. When the
| cache loses its data, the customer's message is in the thread, no job is left,
| and nobody gets a ticket — with AI switched off, that is every such message.
|
| "The job was lost" below is: the message and its relayed event exist, and the
| job was never run. The sweep is the scheduler's own command, run as the
| scheduler runs it: fixtures committed, no tenant bound.
|
*/

const LOOSE_KB = '018f6b2e-0000-7000-8000-0000000000e7';

/** @return array{tenant: string, customer: string} an ACTIVE company with the fake channel */
function looseCompany(?bool $chatbotEnabled = null): array
{
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $tenantId = $tenant->identifier();
    Cache::flush();
    registerFakeChannel();

    if ($chatbotEnabled !== null) {
        $actor = (string) Str::uuid7();
        $configs = app(ConfigVersions::class);
        $configs->publish($configs->draft('thresholds', 'default', ['chatbot_enabled' => $chatbotEnabled, 'rg_min' => 0.8, 'handoff_below' => 0.3, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], $actor), $actor);
    }

    return ['tenant' => $tenantId, 'customer' => ''];
}

/**
 * A customer's message whose job was lost: the row and its relayed event, nothing else.
 *
 * @return array{conversation: Conversation, message: string, customer: string}
 */
function looseMessage(string $tenantId, string $body = '[FIXTURE] my deposit has not arrived', bool $quarantined = false): array
{
    $customerId = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customerId, 'tenant_id' => $tenantId, 'created_source' => 'telegram', 'language' => 'en']);
    $conversation = anotherConversation($tenantId, 'loose', $customerId);

    $messageId = (string) Str::uuid7();
    DB::table('messages')->insert([
        'id' => $messageId, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(),
        'direction' => 'in', 'author_type' => 'customer', 'author_id' => $customerId,
        'kind' => 'text', 'body' => $body, 'language' => 'en', 'quarantined' => $quarantined,
    ]);
    DB::table('events')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'name' => 'message.received',
        'payload' => json_encode(['tenant_id' => $tenantId, 'message_id' => $messageId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $customerId, 'kind' => 'text']),
    ]);

    return ['conversation' => $conversation, 'message' => $messageId, 'customer' => $customerId];
}

/**
 * Commit, then make the message as old as the test says — in the database, because the
 * sweep reads the database's clock (C-11) and the app role cannot write `created_at`.
 *
 * @param  array<string, int>  $ages  message id → its age in seconds
 */
function looseCommit(array $ages): void
{
    commitFixtures();
    $platform = DB::connection('pgsql_platform');

    foreach ($ages as $messageId => $seconds) {
        $platform->update('UPDATE messages SET created_at = created_at - make_interval(secs => ?) WHERE id = ?', [$seconds, $messageId]);
        $platform->update(
            'UPDATE conversations c SET last_customer_message_at = m.created_at FROM messages m WHERE m.id = ? AND c.id = m.conversation_id',
            [$messageId],
        );
    }
}

/** The sweep as the scheduler runs it. Returns what it printed. */
function runTicketlessSweep(string $tenantId, array $options = []): string
{
    $exit = asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep', $options));
    $output = Artisan::output();
    bindTenant($tenantId);
    expect($exit)->toBe(0, $output);

    return $output;
}

function looseDone(string $tenantId): void
{
    if (DB::connection('pgsql')->transactionLevel() > 0) {
        DB::connection('pgsql')->rollBack();
    }
    cleanupTenants([$tenantId]);
}

/** @return list<object> */
function looseTickets(Conversation $conversation): array
{
    return DB::table('tickets')->where('conversation_id', $conversation->identifier())->get()->all();
}

/** @return list<string> */
function looseOutbound(Conversation $conversation): array
{
    return DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->orderBy('id')->pluck('body')->all();
}

it('AI off: a customer message whose job was lost gets its ticket from the sweep — exactly one, also when the sweep runs twice (C-09)', function (): void {
    $company = looseCompany();
    $loose = looseMessage($company['tenant']);
    switchAiOff();
    looseCommit([$loose['message'] => 300]);

    try {
        bindTenant($company['tenant']);
        expect(looseTickets($loose['conversation']))->toBe([], 'the fixture already has a ticket — the test would prove nothing');

        runTicketlessSweep($company['tenant']);

        $tickets = looseTickets($loose['conversation']);
        expect($tickets)->toHaveCount(1, 'the customer wrote five minutes ago, the job is gone, and the sweep made no ticket')
            ->and($tickets[0]->source)->toBe('ai_handoff');
        $outbound = looseOutbound($loose['conversation']);
        $decisions = DB::table('ai_decisions')->where('conversation_id', $loose['conversation']->identifier())->count();

        // Twice: the same door finds the message decided and the chat has its ticket.
        Cache::flush();
        runTicketlessSweep($company['tenant']);

        expect(looseTickets($loose['conversation']))->toHaveCount(1)
            ->and(looseOutbound($loose['conversation']))->toBe($outbound, 'the second run wrote to the customer again')
            ->and(DB::table('ai_decisions')->where('conversation_id', $loose['conversation']->identifier())->count())->toBe($decisions);
    } finally {
        looseDone($company['tenant']);
    }
});

it('AI on and the chatbot may answer here: the sweep sends the message through the same door, the AI answers, and NO ticket is made (Doc 09 FR-07)', function (): void {
    $company = looseCompany(chatbotEnabled: true);
    $loose = looseMessage($company['tenant'], '[FIXTURE] how long does a telebirr deposit take?');

    $vector = array_fill(0, 1024, 0.0);
    $vector[1] = 1.0;
    app(KbIndexer::class)->index(LOOSE_KB, 0, 'en', 'Deposits with telebirr settle within 30 minutes.', fixtureVector: $vector);
    $driver = new FakeDriver(new FixturesOnlyEgress);
    $driver->queue(new ProviderResponse((string) json_encode(['intent' => 'deposits', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => 0.05, 'confidence' => 0.8]), 400, 50));
    $driver->queue(new ProviderResponse('', 0, 0, [], [$vector]));
    $driver->queue(new ProviderResponse((string) json_encode(['action' => 'answer', 'text' => 'Deposits with telebirr settle within 30 minutes.', 'citations' => [LOOSE_KB]]), 500, 60));
    app(ProviderRegistry::class)->swap('fake-loose', $driver);
    config([
        'ai.default_routing.fast' => [['provider' => 'fake-loose', 'model' => 'm']],
        'ai.default_routing.strong' => [['provider' => 'fake-loose', 'model' => 'm']],
        'ai.default_routing.embeddings' => [['provider' => 'fake-loose', 'model' => 'e']],
    ]);
    looseCommit([$loose['message'] => 300]);

    try {
        runTicketlessSweep($company['tenant']);

        $outbound = looseOutbound($loose['conversation']);
        expect($outbound)->toHaveCount(1, 'the door did not answer')
            ->and($outbound[0])->toContain('settle within 30 minutes')
            ->and(looseTickets($loose['conversation']))->toBe([], 'the sweep made a ticket for a chat the AI is allowed to answer');

        // Twice: answered is answered. No second answer, still no ticket.
        Cache::flush();
        runTicketlessSweep($company['tenant']);

        expect(looseOutbound($loose['conversation']))->toBe($outbound)
            ->and(looseTickets($loose['conversation']))->toBe([]);
    } finally {
        looseDone($company['tenant']);
    }
});

it('leaves alone: a message under 60 seconds, one over 24 hours, a quarantined one, a chat that has a ticket (closed, or marked as spam), and a chat somebody already answered', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];

    $fresh = looseMessage($tenantId);
    $old = looseMessage($tenantId);
    $quarantined = looseMessage($tenantId, quarantined: true);

    // Any ticket at all: reopening is TicketReopenConsumer's door (BR-05), not this one.
    $withTicket = looseMessage($tenantId);
    DB::table('tickets')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $withTicket['conversation']->identifier(),
        'customer_id' => $withTicket['customer'], 'number' => random_int(1, 2_000_000_000), 'status' => 'closed', 'priority' => 'normal', 'source' => 'agent',
    ]);

    // Also a ticket marked as spam whose mark can still be undone: TicketReopenConsumer
    // makes nothing there on purpose (Doc 06 EC-09/FR-10), and neither does the sweep.
    $spam = looseMessage($tenantId);
    DB::table('tickets')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $spam['conversation']->identifier(),
        'customer_id' => $spam['customer'], 'number' => random_int(1, 2_000_000_000), 'status' => 'spam', 'priority' => 'normal', 'source' => 'agent',
    ]);

    // Answered: the AI's decision rows are written by a job of their own, which can be
    // lost too. A reply after the message is the proof that the door was already used.
    $answered = looseMessage($tenantId);
    DB::table('messages')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $answered['conversation']->identifier(),
        'direction' => 'out', 'author_type' => 'ai', 'kind' => 'text', 'body' => '[FIXTURE] the answer', 'delivery_state' => 'sent', 'is_internal' => false,
    ]);

    switchAiOff();
    looseCommit([
        $fresh['message'] => 20, $old['message'] => 25 * 3600, $quarantined['message'] => 300, $withTicket['message'] => 300, $spam['message'] => 300, $answered['message'] => 300,
    ]);

    try {
        $output = runTicketlessSweep($tenantId);

        expect(DB::table('tickets')->where('source', 'ai_handoff')->count())->toBe(0, $output)
            ->and(DB::table('ai_decisions')->count())->toBe(0)
            ->and(DB::table('tickets')->where('conversation_id', $spam['conversation']->identifier())->count())->toBe(1, 'a chat with a spam ticket got a second ticket')
            ->and(looseOutbound($fresh['conversation']))->toBe([]);
    } finally {
        looseDone($tenantId);
    }
});

it('--dry-run only counts per company, and --limit takes the oldest first', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $older = looseMessage($tenantId);
    $newer = looseMessage($tenantId);
    switchAiOff();
    looseCommit([$older['message'] => 900, $newer['message'] => 300]);

    try {
        $output = runTicketlessSweep($tenantId, ['--dry-run' => true]);

        expect($output)->toContain($tenantId)
            ->and($output)->toMatch('/'.preg_quote($tenantId, '/').'\D+2\b/')
            ->and(DB::table('tickets')->count())->toBe(0, 'a dry run made a ticket')
            ->and(DB::table('ai_decisions')->count())->toBe(0, 'a dry run used the door');

        runTicketlessSweep($tenantId, ['--limit' => 1]);

        expect(looseTickets($older['conversation']))->toHaveCount(1, 'the oldest message was not the first one taken')
            ->and(looseTickets($newer['conversation']))->toBe([]);

        Cache::flush();
        runTicketlessSweep($tenantId, ['--limit' => 1]);

        expect(looseTickets($newer['conversation']))->toHaveCount(1);
    } finally {
        looseDone($tenantId);
    }
});

it('a handoff that was decided and then crashed is run again through its own door — one ticket, with the decision\'s own key', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $loose = looseMessage($tenantId);

    // What the crash leaves: the classify decision says "hand off", and there is no ticket.
    // The job's retry then finds "already decided" and stops.
    $decisionId = (string) Str::uuid7();
    $writer = app(DecisionWriter::class);
    $writer->record(decisionFixture([
        'id' => $decisionId, 'conversationId' => $loose['conversation']->identifier(), 'customerId' => $loose['customer'],
        'messageId' => $loose['message'], 'language' => 'en', 'intent' => 'withdrawals', 'confidence' => 0.7, 'action' => 'handoff_path',
        'responsePayload' => ['classification' => ['intent' => 'withdrawals', 'confidence' => 0.7, 'sentiment' => -1, 'urgency' => 3, 'spam' => 0.0, 'rg_risk' => 0.05]],
    ]));
    $writer->flushSync();
    bindTenant($tenantId);
    switchAiOff();
    looseCommit([$loose['message'] => 300]);

    try {
        runTicketlessSweep($tenantId);

        $tickets = looseTickets($loose['conversation']);
        expect($tickets)->toHaveCount(1, 'the crashed handoff was not run again')
            ->and($tickets[0]->idempotency_key)->toBe('handoff:'.$decisionId)
            // The stored classification rode along: urgency 3 → high.
            ->and($tickets[0]->priority)->toBe('high')
            // No second classification: the decision that was made is the one that is carried out.
            ->and(DB::table('ai_decisions')->where('message_id', $loose['message'])->where('task', 'classify_message')->count())->toBe(1);
        $outbound = looseOutbound($loose['conversation']);
        expect($outbound)->toHaveCount(1);

        Cache::flush();
        runTicketlessSweep($tenantId);

        expect(looseTickets($loose['conversation']))->toHaveCount(1)
            ->and(looseOutbound($loose['conversation']))->toBe($outbound);
    } finally {
        looseDone($tenantId);
    }
});

it('N-10/N-11: a crashed RESPONSIBLE-GAMBLING handoff goes the same fixed way — the operator template byte for byte, no generated word, the RG ticket', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $loose = looseMessage($tenantId, '[FIXTURE] I cannot stop betting, I lost my rent money');

    $decisionId = (string) Str::uuid7();
    $writer = app(DecisionWriter::class);
    $writer->record(decisionFixture([
        'id' => $decisionId, 'conversationId' => $loose['conversation']->identifier(), 'customerId' => $loose['customer'],
        'messageId' => $loose['message'], 'language' => 'en', 'intent' => 'rg_risk', 'confidence' => 0.9, 'action' => 'rg_override', 'rgRisk' => 0.95,
        'responsePayload' => ['classification' => ['intent' => 'rg_risk', 'confidence' => 0.9, 'sentiment' => -2, 'urgency' => 3, 'spam' => 0.0, 'rg_risk' => 0.95]],
    ]));
    $writer->flushSync();
    bindTenant($tenantId);

    // AI is ON here, and every call to it would be seen: the driver has nothing queued.
    $driver = new FakeDriver(new FixturesOnlyEgress);
    app(ProviderRegistry::class)->swap('fake-loose-rg', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-loose-rg', 'model' => 'm']], 'ai.default_routing.strong' => [['provider' => 'fake-loose-rg', 'model' => 'm']]]);
    $template = app(RgOverride::class)->templateFor('en');
    looseCommit([$loose['message'] => 300]);

    try {
        runTicketlessSweep($tenantId);

        $tickets = looseTickets($loose['conversation']);
        expect($tickets)->toHaveCount(1, 'the crashed RG handoff was not run again')
            ->and($tickets[0]->idempotency_key)->toBe('rg:'.$decisionId)
            ->and($tickets[0]->priority)->toBe('urgent')
            // N-10: the template, and nothing a model wrote.
            ->and(looseOutbound($loose['conversation']))->toBe([$template])
            ->and($driver->seen)->toBe([], 'the RG path asked the AI for something (N-10)')
            // N-11: the flag and the RG routing reasons — the same fixed path as the first time.
            ->and((bool) DB::table('customers')->where('id', $loose['customer'])->value('rg_flag'))->toBeTrue();
        $packet = json_decode((string) DB::table('ticket_handoff_packets')->where('ticket_id', $tickets[0]->id)->value('payload'), true);
        expect(json_encode($packet))->toContain('rg_queue');

        Cache::flush();
        runTicketlessSweep($tenantId);

        expect(looseTickets($loose['conversation']))->toHaveCount(1)
            ->and(looseOutbound($loose['conversation']))->toBe([$template])
            ->and(DB::table('rg_flag_history')->where('customer_id', $loose['customer'])->where('action', 'set')->count())->toBe(1);
    } finally {
        looseDone($tenantId);
    }
});

it('two copies of the door never run for one message at the same moment: the second one waits', function (): void {
    $company = looseCompany();
    $loose = looseMessage($company['tenant']);
    switchAiOff();
    $eventId = DB::table('events')->where('name', 'message.received')->where('payload->message_id', $loose['message'])->value('id');

    // Another worker is inside the door for this message (another database session).
    $other = DB::connection('pgsql_platform');
    $other->select('SELECT pg_advisory_lock(?, hashtext(?))', [0x636C6679, $loose['message']]);

    try {
        (new ClassifyInboundMessage($eventId))->handle(app(InboundClassification::class));
        bindTenant($company['tenant']);

        expect(DB::table('ai_decisions')->where('message_id', $loose['message'])->count())->toBe(0, 'a second copy ran while the first one was at work')
            ->and(looseTickets($loose['conversation']))->toBe([]);
    } finally {
        $other->select('SELECT pg_advisory_unlock(?, hashtext(?))', [0x636C6679, $loose['message']]);
    }

    (new ClassifyInboundMessage($eventId))->handle(app(InboundClassification::class));
    bindTenant($company['tenant']);

    expect(looseTickets($loose['conversation']))->toHaveCount(1);
});

it('the scheduler runs it every minute', function (): void {
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(static fn ($event): bool => str_contains((string) $event->command, 'conversations:ticketless-sweep'));

    expect($event)->not->toBeNull('conversations:ticketless-sweep is not in routes/console.php')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
