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

it('leaves alone: a message under 60 seconds, one over 24 hours, a quarantined one, a chat whose ticket ended after the message (closed, or marked as spam), and a chat somebody already answered', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];

    $fresh = looseMessage($tenantId);
    $old = looseMessage($tenantId);
    $quarantined = looseMessage($tenantId, quarantined: true);

    // A person had the message: the ticket ended after it. (One that ended before it: ReturningCustomerTest.)
    $withTicket = looseMessage($tenantId);
    DB::table('tickets')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $withTicket['conversation']->identifier(),
        'customer_id' => $withTicket['customer'], 'number' => random_int(1, 2_000_000_000), 'status' => 'closed', 'priority' => 'normal', 'source' => 'agent',
    ]);

    // The same with a mark as spam.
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
    DB::connection('pgsql_platform')->update("UPDATE tickets SET closed_at = CASE WHEN status = 'closed' THEN now() - interval '1 minute' END, spam_marked_at = CASE WHEN status = 'spam' THEN now() - interval '1 minute' END WHERE tenant_id = ?", [$tenantId]);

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

it('the scheduler runs it every minute — but only after somebody switched it on, and a killed run blocks the next ones for 5 minutes, not a day', function (): void {
    $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->first(static fn ($event): bool => str_contains((string) $event->command, 'conversations:ticketless-sweep'));

    expect($event)->not->toBeNull('conversations:ticketless-sweep is not in routes/console.php')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);

    // Off after a deploy: the first run on a live system is a dry run, by hand.
    expect(config('ai.ticketless_sweep.scheduled'))->toBeFalse()
        ->and($event->filtersPass(app()))->toBeFalse('the sweep runs by itself before anybody looked at a dry run');

    config(['ai.ticketless_sweep.scheduled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| After the review: an answer is an answer, whoever gave it
|--------------------------------------------------------------------------
*/

/** An answer after the customer's message: `phone` = the account owner typing on the phone, `agent` = a reply from the inbox. */
function looseAnswer(string $tenantId, Conversation $conversation, string $from): void
{
    DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'kind' => 'text', 'body' => '[FIXTURE] we are looking at it'] + ($from === 'phone'
        ? ['direction' => 'in', 'author_type' => 'agent']
        : ['direction' => 'out', 'author_type' => 'agent', 'delivery_state' => 'sent', 'is_internal' => false]));
}

/** A classify decision that says "hand off" (or RG) and never got its ticket. */
function looseDecision(array $loose, string $action = 'handoff_path'): string
{
    $decisionId = (string) Str::uuid7();
    $writer = app(DecisionWriter::class);
    $writer->record(decisionFixture([
        'id' => $decisionId, 'conversationId' => $loose['conversation']->identifier(), 'customerId' => $loose['customer'],
        'messageId' => $loose['message'], 'language' => 'en', 'intent' => 'withdrawals', 'confidence' => 0.7, 'action' => $action,
        'responsePayload' => ['classification' => ['intent' => 'withdrawals', 'confidence' => 0.7, 'sentiment' => -1, 'urgency' => 3, 'spam' => 0.0, 'rg_risk' => $action === 'rg_override' ? 0.95 : 0.05]],
    ]));
    $writer->flushSync();

    return $decisionId;
}

it('the decision about a message is not taken for the decision about the next one', function (): void {
    $tenantId = looseCompany()['tenant'];
    switchAiOff();
    $first = looseMessage($tenantId);
    $decision = looseDecision($first, 'chatbot_turn'); // decided: nothing to hand over
    $next = (string) Str::uuid7();
    DB::table('messages')->insert(['id' => $next, 'tenant_id' => $tenantId, 'conversation_id' => $first['conversation']->identifier(), 'direction' => 'in', 'author_type' => 'customer',
        'author_id' => $first['customer'], 'kind' => 'text', 'body' => '[FIXTURE] and one more thing', 'language' => 'en', 'quarantined' => false]);
    DB::table('events')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'name' => 'message.received', 'payload' => json_encode([
        'tenant_id' => $tenantId, 'message_id' => $next, 'conversation_id' => $first['conversation']->identifier(), 'customer_id' => $first['customer'], 'kind' => 'text'])]);
    looseCommit([$first['message'] => 200, $next => 100]);

    try {
        DB::connection('pgsql_platform')->update("UPDATE ai_decisions SET created_at = created_at - interval '195 seconds' WHERE id = ?", [$decision]);
        bindTenant($tenantId);
        expect(runTicketlessSweep($tenantId))->toContain(': 1 message(s) sent')
            ->and(looseTickets($first['conversation']))->toHaveCount(1);
    } finally {
        looseDone($tenantId);
    }
});

it('leaves a message alone that the account owner answered from the phone, or an agent from the inbox — no ticket, no robot message', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];

    // No decision yet (the first job was lost), answered from the phone.
    $phone = looseMessage($tenantId);
    looseAnswer($tenantId, $phone['conversation'], 'phone');

    // A handoff was decided and stopped before its ticket; then somebody answered.
    $decidedPhone = looseMessage($tenantId);
    looseDecision($decidedPhone);
    looseAnswer($tenantId, $decidedPhone['conversation'], 'phone');
    $decidedAgent = looseMessage($tenantId);
    looseDecision($decidedAgent);
    looseAnswer($tenantId, $decidedAgent['conversation'], 'agent');

    bindTenant($tenantId);
    switchAiOff();
    looseCommit([$phone['message'] => 300, $decidedPhone['message'] => 300, $decidedAgent['message'] => 300]);

    try {
        $output = runTicketlessSweep($tenantId);

        foreach (['phone' => $phone, 'decided, phone' => $decidedPhone, 'decided, agent' => $decidedAgent] as $case => $loose) {
            expect(looseTickets($loose['conversation']))->toBe([], $case.': a ticket was opened after somebody had answered. '.$output)
                ->and(DB::table('messages')->where('conversation_id', $loose['conversation']->identifier())->where('author_type', 'ai')->count())->toBe(0, $case.': the customer got a robot message after the answer');
        }
    } finally {
        looseDone($tenantId);
    }
});

it('N-11: a decided RESPONSIBLE-GAMBLING handoff still gets its RG ticket after somebody answered', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $loose = looseMessage($tenantId, '[FIXTURE] I cannot stop betting, I lost my rent money');
    $decisionId = looseDecision($loose, 'rg_override');
    looseAnswer($tenantId, $loose['conversation'], 'phone');
    bindTenant($tenantId);
    switchAiOff();
    looseCommit([$loose['message'] => 300]);

    try {
        runTicketlessSweep($tenantId);

        $tickets = looseTickets($loose['conversation']);
        expect($tickets)->toHaveCount(1, 'an answer took a flagged player out of the RG queue')
            ->and($tickets[0]->idempotency_key)->toBe('rg:'.$decisionId);
    } finally {
        looseDone($tenantId);
    }
});

it('both jobs look again under the lock: an answer that came between the sweep and the job stops them, a ticket stops the hand-over', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    switchAiOff();

    // The sweep saw "no answer"; the answer comes; then the job runs.
    $first = looseMessage($tenantId);
    $eventId = DB::table('events')->where('name', 'message.received')->where('payload->message_id', $first['message'])->value('id');
    looseAnswer($tenantId, $first['conversation'], 'phone');
    $job = new ClassifyInboundMessage($eventId);
    $job->onlyIfStillWaiting = true;
    $job->handle(app(InboundClassification::class));
    bindTenant($tenantId);

    expect(looseTickets($first['conversation']))->toBe([])
        ->and(DB::table('ai_decisions')->where('message_id', $first['message'])->count())->toBe(0);

    $decided = looseMessage($tenantId);
    $decisionId = looseDecision($decided);
    bindTenant($tenantId);
    looseAnswer($tenantId, $decided['conversation'], 'agent');
    app()->call([new App\Jobs\Ai\ResumeHandoff($decisionId), 'handle']);
    bindTenant($tenantId);

    expect(looseTickets($decided['conversation']))->toBe([]);

    // A ticket came in between: ResumeHandoff makes no second one.
    $ticketed = looseMessage($tenantId);
    $ticketedDecision = looseDecision($ticketed);
    bindTenant($tenantId);
    DB::table('tickets')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $ticketed['conversation']->identifier(),
        'customer_id' => $ticketed['customer'], 'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent',
    ]);
    app()->call([new App\Jobs\Ai\ResumeHandoff($ticketedDecision), 'handle']);
    bindTenant($tenantId);

    expect(looseTickets($ticketed['conversation']))->toHaveCount(1);

    // The door as the relay uses it (no flag) is as before: it does not ask about answers.
    $normal = looseMessage($tenantId);
    $normalEvent = DB::table('events')->where('name', 'message.received')->where('payload->message_id', $normal['message'])->value('id');
    looseAnswer($tenantId, $normal['conversation'], 'phone');
    (new ClassifyInboundMessage($normalEvent))->handle(app(InboundClassification::class));
    bindTenant($tenantId);

    expect(DB::table('ai_decisions')->where('message_id', $normal['message'])->count())->toBeGreaterThan(0);
});

it('a job that finds the message busy does nothing and comes back in 10 seconds (both jobs)', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    switchAiOff();
    $loose = looseMessage($tenantId);
    $eventId = DB::table('events')->where('name', 'message.received')->where('payload->message_id', $loose['message'])->value('id');
    $decided = looseMessage($tenantId);
    $decisionId = looseDecision($decided);
    bindTenant($tenantId);
    // Old enough that the burst wait (3 seconds after the customer's last message) is over.
    looseCommit([$loose['message'] => 300, $decided['message'] => 300]);
    bindTenant($tenantId);

    $other = DB::connection('pgsql_platform');
    foreach ([$loose['message'], $decided['message']] as $messageId) {
        $other->select('SELECT pg_advisory_lock(?, hashtext(?))', [0x636C6679, $messageId]);
    }

    try {
        $classify = (new ClassifyInboundMessage($eventId))->withFakeQueueInteractions();
        $classify->handle(app(InboundClassification::class));
        bindTenant($tenantId);
        $classify->assertReleased(10);

        $resume = (new App\Jobs\Ai\ResumeHandoff($decisionId))->withFakeQueueInteractions();
        app()->call([$resume, 'handle']);
        bindTenant($tenantId);
        $resume->assertReleased(10);

        expect(looseTickets($loose['conversation']))->toBe([])
            ->and(looseTickets($decided['conversation']))->toBe([], 'the handoff ran while another worker held the message');
    } finally {
        foreach ([$loose['message'], $decided['message']] as $messageId) {
            $other->select('SELECT pg_advisory_unlock(?, hashtext(?))', [0x636C6679, $messageId]);
        }
        looseDone($tenantId);
    }
});

it('leaves alone: a blocked customer, a blocked chat, a removed message', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $blockedCustomer = looseMessage($tenantId);
    $blockedChat = looseMessage($tenantId);
    $removed = looseMessage($tenantId);
    switchAiOff();
    looseCommit([$blockedCustomer['message'] => 300, $blockedChat['message'] => 300, $removed['message'] => 300]);
    $platform = DB::connection('pgsql_platform');
    $platform->update('UPDATE customers SET blocked = true WHERE id = ?', [$blockedCustomer['customer']]);
    $platform->update("UPDATE conversations SET state = 'blocked' WHERE id = ?", [$blockedChat['conversation']->identifier()]);
    $platform->update('UPDATE messages SET deleted_at = now() WHERE id = ?', [$removed['message']]);

    try {
        $output = runTicketlessSweep($tenantId);

        expect($output)->toContain('0 message(s)')
            ->and(DB::table('tickets')->count())->toBe(0)
            ->and(DB::table('ai_decisions')->count())->toBe(0);
    } finally {
        looseDone($tenantId);
    }
});

it('a message that rests does not use up the limit, a refused job leaves no rest, and somebody is told how many were sent', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $older = looseMessage($tenantId);
    $newer = looseMessage($tenantId);
    switchAiOff();
    looseCommit([$older['message'] => 900, $newer['message'] => 300]);

    try {
        // The queue refuses: nothing is noted, so the very next run sends.
        $refusing = new class(app()) extends Illuminate\Support\Testing\Fakes\QueueFake
        {
            public bool $refuses = true;

            public function push($job, $data = '', $queue = null)
            {
                if ($this->refuses) {
                    throw new RuntimeException('fixture: the queue cache is away');
                }

                return parent::push($job, $data, $queue);
            }
        };
        Illuminate\Support\Facades\Queue::swap($refusing);

        expect(runTicketlessSweep($tenantId, ['--limit' => 1]))->toContain('0 message(s)');

        $refusing->refuses = false;
        $logs = &capturedLogsRef();
        runTicketlessSweep($tenantId, ['--limit' => 1]);

        $eventOf = static fn (array $loose): string => (string) DB::table('events')->where('name', 'message.received')->where('payload->message_id', $loose['message'])->value('id');
        $queued = static fn (): array => array_values($refusing->pushed(ClassifyInboundMessage::class)->map(static fn (object $job): string => $job->eventId)->all());

        expect($queued())->toBe([$eventOf($older)], 'the job the queue refused left a rest behind, or the oldest was not first');
        $told = array_values(array_filter($logs, static fn (array $record): bool => ($record['context']['metric'] ?? null) === 'conversations.ticketless_swept'));
        expect($told)->toHaveCount(1)
            ->and($told[0]['context']['count'])->toBe(1);

        // The older one rests now (its job is in the queue). It must not hide the newer one.
        runTicketlessSweep($tenantId, ['--limit' => 1]);

        expect($queued())->toBe([$eventOf($older), $eventOf($newer)], 'a resting message used up the limit');
    } finally {
        looseDone($tenantId);
    }
});

it('a message that never gets its ticket is tried with a growing rest, and at most 6 times a day', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $loose = looseMessage($tenantId);
    switchAiOff();
    looseCommit([$loose['message'] => 300]);

    try {
        Illuminate\Support\Facades\Queue::fake();
        $logs = &capturedLogsRef();
        $restKey = sprintf('t:%s:ticketless-sweep:rest:%s', $tenantId, $loose['message']);
        $store = Cache::getStore();
        $restSeconds = static fn (): int => (int) $store->connection()->ttl($store->getPrefix().$restKey);

        runTicketlessSweep($tenantId);
        expect($restSeconds())->toBeGreaterThan(500)->toBeLessThanOrEqual(600);

        // "The rest is over" five more times: the rest doubles each time.
        Cache::forget($restKey);
        runTicketlessSweep($tenantId);
        expect($restSeconds())->toBeGreaterThan(1100)->toBeLessThanOrEqual(1200);

        for ($i = 0; $i < 6; $i++) {
            Cache::forget($restKey);
            runTicketlessSweep($tenantId);
        }

        Illuminate\Support\Facades\Queue::assertPushed(ClassifyInboundMessage::class, 6);
        $gaveUp = array_filter($logs, static fn (array $record): bool => str_contains($record['message'], 'a person must look'));
        expect($gaveUp)->toHaveCount(1);
    } finally {
        looseDone($tenantId);
    }
});

it('"is this message still waiting?" — the question both jobs ask — says no for every reason on its own', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $ticket = static fn (array $loose): bool => DB::table('tickets')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $loose['conversation']->identifier(),
        'customer_id' => $loose['customer'], 'number' => random_int(1, 2_000_000_000), 'status' => 'closed', 'priority' => 'normal', 'source' => 'agent',
    ]);
    $waits = static fn (array $loose, bool $rg = false): bool => App\Domain\Ai\Pipeline\TicketlessSweep::stillWaits($loose['message'], $rg);

    $plain = looseMessage($tenantId);
    $ticketed = looseMessage($tenantId);
    $ticket($ticketed);
    $byPhone = looseMessage($tenantId);
    looseAnswer($tenantId, $byPhone['conversation'], 'phone');
    $byAgent = looseMessage($tenantId);
    looseAnswer($tenantId, $byAgent['conversation'], 'agent');
    $noted = looseMessage($tenantId);
    DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $noted['conversation']->identifier(), 'direction' => 'in', 'author_type' => 'agent', 'kind' => 'note', 'body' => '[FIXTURE] a note', 'is_internal' => true]);
    $quarantined = looseMessage($tenantId, quarantined: true);
    $blockedCustomer = looseMessage($tenantId);
    DB::table('customers')->where('id', $blockedCustomer['customer'])->update(['blocked' => true]);
    $blockedChat = looseMessage($tenantId);
    DB::table('conversations')->where('id', $blockedChat['conversation']->identifier())->update(['state' => 'blocked']);
    $removed = looseMessage($tenantId);
    DB::table('messages')->where('id', $removed['message'])->update(['deleted_at' => DB::raw('now()')]);

    expect($waits($plain))->toBeTrue()
        ->and($waits($noted))->toBeTrue('an internal note is not an answer to the customer')
        ->and($waits($ticketed))->toBeFalse('the chat has a ticket')
        ->and($waits($ticketed, true))->toBeTrue('FR-13 holds regardless of a ticket: RgOverride itself asks what is missing (RG)')
        ->and($waits($byPhone))->toBeFalse('the account owner answered from the phone')
        ->and($waits($byAgent))->toBeFalse('an agent answered')
        ->and($waits($byPhone, true))->toBeTrue('N-11: an answer does not stop a decided RG handoff')
        ->and($waits($quarantined))->toBeFalse('the message is quarantined')
        ->and($waits($blockedCustomer))->toBeFalse('the customer is blocked')
        ->and($waits($blockedChat))->toBeFalse('the chat is blocked')
        ->and($waits($removed))->toBeFalse('the message was removed');
});

it('an answer from BEFORE the customer wrote again is not an answer to the new message — the customer is helped', function (): void {
    $company = looseCompany();
    $tenantId = $company['tenant'];
    $phone = looseMessage($tenantId);
    looseAnswer($tenantId, $phone['conversation'], 'phone');
    $agent = looseMessage($tenantId);
    looseAnswer($tenantId, $agent['conversation'], 'agent');
    switchAiOff();
    looseCommit([$phone['message'] => 300, $agent['message'] => 300]);

    // The answers are OLDER than the customer's message: ten minutes ago, the message five.
    DB::connection('pgsql_platform')->update(
        "UPDATE messages SET created_at = created_at - interval '600 seconds' WHERE conversation_id IN (?, ?) AND author_type = 'agent'",
        [$phone['conversation']->identifier(), $agent['conversation']->identifier()],
    );

    try {
        expect(App\Domain\Ai\Pipeline\TicketlessSweep::stillWaits($phone['message']))->toBeTrue()
            ->and(App\Domain\Ai\Pipeline\TicketlessSweep::stillWaits($agent['message']))->toBeTrue();

        $output = runTicketlessSweep($tenantId);

        expect(looseTickets($phone['conversation']))->toHaveCount(1, 'an old answer hid a new customer message. '.$output)
            ->and(looseTickets($agent['conversation']))->toHaveCount(1);
    } finally {
        looseDone($tenantId);
    }
});
