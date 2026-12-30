<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Pipeline\RouteExecutor;
use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Rg\RgLanding;
use App\Domain\Ai\Rg\RgOverride;
use App\Domain\Customers\Rg\RgFlagService;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\ResumeHandoff;
use App\Models\Conversation;
use App\Support\Tenancy\ResolutionSource;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 09 FR-13: the responsible-gaming override lands "regardless of all other state"
|--------------------------------------------------------------------------
|
| The flag, the operator's template and their events land first and on their own; the
| ticket is a second step. Each step is done once, however often it is asked: by the job's
| own retry, by the sweep, or by several processes in the same moment (C-09).
|
| The tests that need another database session (a real deadlock, processes at the same
| moment, the sweep as the scheduler runs it) commit their fixtures and clean up.
|
*/

/** @return array{tenant: string, customer: string, conversation: Conversation} an active company, one chat, a model that sees the risk */
function rgLandsScene(): array
{
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $tenantId = $tenant->identifier();
    Cache::flush();
    registerFakeChannel();
    $customerId = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customerId, 'tenant_id' => $tenantId, 'created_source' => 'telegram', 'language' => 'en']);

    return ['tenant' => $tenantId, 'customer' => $customerId, 'conversation' => anotherConversation($tenantId, 'rg-lands', $customerId)];
}

/** The model finds the risk in the next $messages messages, and has no answer for any further question. */
function rgLandsModel(int $messages = 1): FakeDriver
{
    $driver = new FakeDriver(new FixturesOnlyEgress);
    for ($i = 0; $i < $messages; $i++) {
        $driver->queue(new ProviderResponse((string) json_encode(['intent' => 'rg_risk', 'sentiment' => -2, 'urgency' => 3, 'spam' => 0, 'rg_risk' => 0.95]), 400, 50));
        $driver->queue(new ProviderResponse((string) json_encode(['rg_risk' => 0.95, 'evidence' => 'chasing losses']), 100, 20));
    }
    app(ProviderRegistry::class)->swap('fake-lands', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-lands', 'model' => 'm']], 'ai.default_routing.strong' => [['provider' => 'fake-lands', 'model' => 'm']]]);

    return $driver;
}

/** @return array{message: string, event: string} one customer message and its event */
function rgLandsMessage(array $s, string $body = '[FIXTURE] I cannot stop betting, I lost my rent money'): array
{
    [$message, $event] = [(string) Str::uuid7(), (string) Str::uuid7()];
    DB::table('messages')->insert(['id' => $message, 'tenant_id' => $s['tenant'], 'conversation_id' => $s['conversation']->identifier(), 'direction' => 'in', 'author_type' => 'customer', 'author_id' => $s['customer'], 'kind' => 'text', 'body' => $body, 'language' => 'en']);
    DB::table('events')->insert(['id' => $event, 'tenant_id' => $s['tenant'], 'name' => 'message.received', 'payload' => json_encode(['tenant_id' => $s['tenant'], 'message_id' => $message, 'conversation_id' => $s['conversation']->identifier(), 'customer_id' => $s['customer'], 'kind' => 'text'])]);

    return ['message' => $message, 'event' => $event];
}

/** The queue's tries of the classify job: again after an error, at most three. @return list<string> how each try ended */
function rgLandsJob(string $tenantId, string $eventId): array
{
    $ends = [];
    for ($try = 1; $try <= 3; $try++) {
        bindTenant($tenantId);
        try {
            (new ClassifyInboundMessage($eventId))->handle(app(InboundClassification::class));
            $ends[] = 'ok';

            break;
        } catch (Throwable $e) {
            $ends[] = class_basename($e);
        }
    }
    bindTenant($tenantId);

    return $ends;
}

/** A decided override that never started, as a killed worker leaves it. @return string the decision */
function rgLandsDecision(array $s, string $messageId): string
{
    $decisionId = (string) Str::uuid7();
    $writer = app(App\Domain\Ai\DecisionLog\DecisionWriter::class);
    $writer->record(decisionFixture([
        'id' => $decisionId, 'conversationId' => $s['conversation']->identifier(), 'customerId' => $s['customer'],
        'messageId' => $messageId, 'language' => 'en', 'intent' => 'rg_risk', 'confidence' => 0.9, 'action' => 'rg_override', 'rgRisk' => 0.95,
        'responsePayload' => ['classification' => ['intent' => 'rg_risk', 'confidence' => 0.9, 'sentiment' => -2, 'urgency' => 3, 'spam' => 0.0, 'rg_risk' => 0.95]],
    ]));
    $writer->flushSync();
    bindTenant($s['tenant']);

    return $decisionId;
}

function rgLandsExecute(array $s, string $decisionId, string $messageId): void
{
    app(RgOverride::class)->execute($decisionId, $s['conversation']->identifier(), $messageId, 'en', ['rg_risk' => 0.95, 'sentiment' => -2, 'urgency' => 3]);
}

/** @return array{flag: bool, sets: int, templates: int, flag_events: int, rg_events: int, rg_tickets: int, handoff_events: int} */
function rgLandsState(array $s): array
{
    $event = static fn (string $name): int => DB::table('outbox')->where('name', $name)->count();

    return [
        'flag' => (bool) DB::table('customers')->where('id', $s['customer'])->value('rg_flag'),
        'sets' => DB::table('rg_flag_history')->where('customer_id', $s['customer'])->where('action', 'set')->count(),
        'templates' => DB::table('messages')->where('conversation_id', $s['conversation']->identifier())->where('direction', 'out')->where('body', app(RgOverride::class)->templateFor('en'))->count(),
        'flag_events' => $event('customer.rg_flag.set'),
        'rg_events' => $event('ai.rg.flagged'),
        'rg_tickets' => DB::table('tickets')->where('conversation_id', $s['conversation']->identifier())->where('idempotency_key', 'like', 'rg:%')->count(),
        'handoff_events' => $event('ai.handoff.created'),
    ];
}

const RG_LANDS_ALL_ONCE = ['flag' => true, 'sets' => 1, 'templates' => 1, 'flag_events' => 1, 'rg_events' => 1, 'rg_tickets' => 1, 'handoff_events' => 1];
const RG_LANDS_NO_TICKET = ['flag' => true, 'sets' => 1, 'templates' => 1, 'flag_events' => 1, 'rg_events' => 1, 'rg_tickets' => 0, 'handoff_events' => 0];

/** The next statement that starts with $sql fails $times times, with an error that is no accident of the moment. */
function rgLandsBreak(string $sql, int $times = 1): void
{
    DB::connection('pgsql')->beforeExecuting(function (string $query) use ($sql, &$times): void {
        if ($times > 0 && str_starts_with($query, $sql)) {
            $times--;
            throw new RuntimeException('[FIXTURE] the worker stopped here');
        }
    });
}

/** @return ArrayObject<int, array{message: string, context: array<string, mixed>}> every error line from here on */
function rgLandsErrors(): ArrayObject
{
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static function (MessageLogged $log) use ($lines): void {
        if ($log->level === 'error') {
            $lines[] = ['message' => $log->message, 'context' => $log->context];
        }
    });

    return $lines;
}

function rgLandsPacket(array $s): string
{
    return (string) DB::table('ticket_handoff_packets')->whereIn('ticket_id', DB::table('tickets')->where('conversation_id', $s['conversation']->identifier())->select('id'))->value('payload');
}

/** How many messages the sweep would take now, asked for this company directly. */
function rgLandsWouldSend(string $tenantId): int
{
    bindTenant($tenantId);

    return app(TicketlessSweep::class)->sweep(50, dryRun: true);
}

/** Another ticket of the chat ends, as its door leaves the rows. */
function rgLandsEnd(array $s, string $ticketId, string $status = 'closed'): void
{
    DB::table('tickets')->where('id', $ticketId)->update(['status' => $status]);
    DB::table('conversations')->where('id', $s['conversation']->identifier())->update(['open_ticket_id' => null]);
}

function rgLandsAge(string $messageId, int $seconds = 300): void
{
    $platform = DB::connection('pgsql_platform');
    $platform->update('UPDATE messages SET created_at = created_at - make_interval(secs => ?) WHERE id = ?', [$seconds, $messageId]);
    $platform->update('UPDATE conversations c SET last_customer_message_at = (SELECT max(created_at) FROM messages x WHERE x.conversation_id = c.id AND x.direction = \'in\') FROM messages m WHERE m.id = ? AND c.id = m.conversation_id', [$messageId]);
}

/** One pass of the sweep, as the scheduler runs it. */
function rgLandsSweep(string $tenantId): void
{
    Cache::flush();
    expect(asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep')))->toBe(0, Artisan::output());
    bindTenant($tenantId);
}

function rgLandsClean(string $tenantId): void
{
    if (DB::connection('pgsql')->transactionLevel() > 0) {
        DB::connection('pgsql')->rollBack();
    }
    cleanupTenants([$tenantId]);
}

/**
 * Run each closure in a process of its own, with its own database session.
 *
 * @param  list<Closure(string): void>  $children  each gets a folder to leave notes in
 */
function rgLandsProcesses(string $tenantId, array $children, ?Closure $parent = null): void
{
    foreach (['pgsql', 'pgsql_migrator', 'pgsql_platform'] as $connection) {
        DB::purge($connection);   // no child shares a socket with the parent
    }
    $dir = sys_get_temp_dir().'/rg-lands-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $pids = [];
    try {
        foreach ($children as $i => $child) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::purge('pgsql');
                    bindTenant($tenantId, ResolutionSource::Console);
                    $child($dir);
                } catch (Throwable $e) {
                    file_put_contents("{$dir}/error-{$i}", $e::class.': '.$e->getMessage());
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        DB::purge('pgsql');
        bindTenant($tenantId, ResolutionSource::Console);
        if ($parent !== null) {
            $parent($dir);
        }
    } finally {
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        $errors = array_map('file_get_contents', glob("{$dir}/error-*") ?: []);
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
    }
    expect($errors)->toBe([]);
}

function rgLandsUntil(Closure $true, string $what): void
{
    for ($i = 0; $i < 400; $i++) {
        if ($true()) {
            return;
        }
        usleep(25_000);
    }

    throw new RuntimeException("waited 10 seconds for: {$what}");
}

// ── The flag and the template do not depend on a ticket ─────────────────────────

it('FR-13: the flag, the template and their events land also when the chat has an open ticket', function (string $status): void {
    $s = rgLandsScene();
    rgLandsModel();
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], $status);
    $before = (array) DB::table('tickets')->where('id', $open->identifier())->first();
    $errors = rgLandsErrors();
    ['event' => $event] = rgLandsMessage($s);

    expect(rgLandsJob($s['tenant'], $event))->toBe(['ok'])
        ->and(rgLandsState($s))->toBe(RG_LANDS_NO_TICKET)
        // One open ticket per chat (Doc 06 FR-10): none was added, and this one is as it was.
        ->and((array) DB::table('tickets')->where('id', $open->identifier())->first())->toBe($before)
        ->and(DB::table('tickets')->where('conversation_id', $s['conversation']->identifier())->count())->toBe(1);

    // It is written down, with no word of the customer in it.
    expect($errors)->toHaveCount(1)
        ->and($errors[0]['message'])->toBe('ai.handoff.not_carried_out')
        ->and(array_keys($errors[0]['context']))->toBe(['decision_id', 'cause'])
        ->and($errors[0]['context']['cause'])->toBe('open_ticket_exists');
})->with(['new', 'open', 'pending_customer', 'pending_internal', 'escalated']);

it('an operator text with an open variable: the customer gets the platform\'s own approved text, not nothing', function (): void {
    $s = rgLandsScene();
    rgLandsModel();
    $actor = (string) Str::uuid7();
    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('guardrails', 'default', ['rg_template' => ['en' => '[FIXTURE] Dear {{customer.name}}, we are here for you.']], $actor), $actor);
    $errors = rgLandsErrors();
    ['event' => $event] = rgLandsMessage($s);

    expect(rgLandsJob($s['tenant'], $event))->toBe(['ok'])
        ->and(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE)
        ->and(DB::table('messages')->where('conversation_id', $s['conversation']->identifier())->where('direction', 'out')->pluck('body')->all())->toBe([__('ai.rg.template', [], 'en')])
        ->and($errors[0]['message'])->toBe('ai.rg.template_has_variables')
        ->and(rgLandsPacket($s))->toContain('The responsible-gaming template was sent to the customer');
});

it('FR-13: a send door that refuses does not take the flag back, and the specialist reads that nothing was sent', function (): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);
    DB::table('conversations')->where('id', $s['conversation']->identifier())->update(['state' => 'blocked']);
    $errors = rgLandsErrors();

    rgLandsExecute($s, $decision, $message);

    expect(rgLandsState($s))->toEqual(['templates' => 0] + RG_LANDS_ALL_ONCE)
        ->and($errors)->toHaveCount(1)
        ->and($errors[0])->toBe(['message' => 'ai.handoff.template_refused', 'context' => ['decision_id' => $decision, 'cause' => 'conversation_blocked']])
        ->and(rgLandsPacket($s))->toContain('could NOT be sent')->not->toContain('The responsible-gaming template was sent to the customer');
});

it('the specialist also reads it when the text was sent and finally not delivered', function (): void {
    $s = rgLandsScene();
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], 'open');
    ['message' => $message] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);
    rgLandsExecute($s, $decision, $message);
    DB::table('messages')->where('conversation_id', $s['conversation']->identifier())->where('direction', 'out')->update(['delivery_state' => 'failed_final']);
    rgLandsEnd($s, $open->identifier());

    rgLandsExecute($s, $decision, $message);

    expect(rgLandsState($s)['rg_tickets'])->toBe(1)
        ->and(rgLandsPacket($s))->toContain('could NOT be sent');
});

it('ai.rg.flagged names the decision and the history row that belong together', function (): void {
    $s = rgLandsScene();
    rgLandsModel();
    ['event' => $event, 'message' => $message] = rgLandsMessage($s);
    rgLandsJob($s['tenant'], $event);

    $history = DB::table('rg_flag_history')->where('customer_id', $s['customer'])->sole();
    $payload = json_decode((string) DB::table('outbox')->where('name', 'ai.rg.flagged')->value('payload'), true);
    expect($payload['history_id'])->toBe($history->id)
        ->and($payload['decision_id'])->toBe(json_decode((string) $history->excerpt_ref, true)['decision_id'])
        ->and($payload['decision_id'])->toBe(DB::table('ai_decisions')->where('message_id', $message)->where('action', 'rg_override')->value('id'));
});

it('a second sign of risk while the first one\'s ticket is open: a flag entry and a template of its own, no second ticket and no error', function (): void {
    $s = rgLandsScene();
    rgLandsModel(2);
    $errors = rgLandsErrors();
    rgLandsJob($s['tenant'], rgLandsMessage($s)['event']);

    expect(rgLandsJob($s['tenant'], rgLandsMessage($s)['event']))->toBe(['ok'])
        ->and(rgLandsState($s))->toBe(['flag' => true, 'sets' => 2, 'templates' => 2, 'flag_events' => 2, 'rg_events' => 2, 'rg_tickets' => 1, 'handoff_events' => 1])
        ->and($errors)->toHaveCount(0);
});

// ── A try that stopped is finished by the job's own retry ───────────────────────

it('the job\'s retry finishes what a stopped try left, each part once', function (string $stoppedAt, array $after): void {
    $s = rgLandsScene();
    $driver = rgLandsModel();
    ['event' => $event] = rgLandsMessage($s);
    commitFixtures();
    bindTenant($s['tenant']);

    try {
        rgLandsBreak($stoppedAt);
        // The queue only tries again when the job says that it failed.
        expect(static fn () => (new ClassifyInboundMessage($event))->handle(app(InboundClassification::class)))->toThrow(RuntimeException::class, '[FIXTURE] the worker stopped here');
        bindTenant($s['tenant']);
        expect(rgLandsState($s))->toBe($after, 'the state after the stopped try');

        expect(rgLandsJob($s['tenant'], $event))->toBe(['ok'])
            ->and(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE)
            // The stored decision is carried out; nobody asks the model again (N-10).
            ->and($driver->seen)->toHaveCount(2);

        // The queue may deliver it once more (C-09).
        rgLandsJob($s['tenant'], $event);
        expect(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE);
    } finally {
        rgLandsClean($s['tenant']);
    }
})->with([
    'before the flag' => ['INSERT INTO rg_flag_history', ['flag' => false, 'sets' => 0, 'templates' => 0, 'flag_events' => 0, 'rg_events' => 0, 'rg_tickets' => 0, 'handoff_events' => 0]],
    'between the flag and the ticket' => ['insert into "tickets"', RG_LANDS_NO_TICKET],
]);

it('the decision is stored before the override starts, also when no queue worker is alive to store it', function (): void {
    $s = rgLandsScene();
    rgLandsModel();
    ['event' => $event, 'message' => $message] = rgLandsMessage($s);
    commitFixtures();
    bindTenant($s['tenant']);
    config(['queue.connections.nobody' => ['driver' => 'null'], 'queue.default' => 'nobody']);
    rgLandsBreak('INSERT INTO rg_flag_history');

    try {
        expect(static fn () => (new ClassifyInboundMessage($event))->handle(app(InboundClassification::class)))->toThrow(RuntimeException::class);
        bindTenant($s['tenant']);
        expect(DB::table('ai_decisions')->where('message_id', $message)->pluck('action')->all())->toBe(['rg_override']);
    } finally {
        rgLandsClean($s['tenant']);
    }
});

it('a flag a person has cleared is not set again by the same decision, and makes no ticket; a new message may set it', function (): void {
    $s = rgLandsScene();
    rgLandsModel(2);
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], 'open');
    ['event' => $event, 'message' => $message] = rgLandsMessage($s);
    rgLandsJob($s['tenant'], $event);
    $reviewer = ticketActor(['customers.rg_flag.set']);
    app(RgFlagService::class)->clear($s['customer'], '[FIXTURE] spoke to the customer, no risk', $reviewer->identifier());
    rgLandsEnd($s, $open->identifier());

    $decision = (string) DB::table('ai_decisions')->where('message_id', $message)->where('action', 'rg_override')->value('id');
    (new ResumeHandoff($decision))->handle(app(RouteExecutor::class));
    rgLandsJob($s['tenant'], $event);
    expect(rgLandsState($s))->toEqual(['flag' => false] + RG_LANDS_NO_TICKET);

    rgLandsJob($s['tenant'], rgLandsMessage($s)['event']);
    expect(rgLandsState($s))->toBe(['flag' => true, 'sets' => 2, 'templates' => 2, 'flag_events' => 2, 'rg_events' => 2, 'rg_tickets' => 1, 'handoff_events' => 1]);
});

// ── The sweep asks about the decision, not about the chat ───────────────────────

it('the sweep finishes a decided override, also with an old closed ticket, a newer message, or when the customer removed the message', function (string $case): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    rgLandsDecision($s, $message);
    if ($case === 'an old closed ticket') {
        inboxTicketRow($s['tenant'], $s['conversation'], 'closed');
    }
    if ($case === 'a newer message') {
        rgLandsMessage($s, '[FIXTURE] hello');
    }
    if ($case === 'the customer removed the message') {
        DB::table('messages')->where('id', $message)->update(['deleted_at' => DB::raw('now()')]);
    }
    commitFixtures();
    rgLandsAge($message);   // the newer message stays seconds old: the customer is still writing

    try {
        expect(rgLandsWouldSend($s['tenant']))->toBe(1);
        rgLandsSweep($s['tenant']);
        expect(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE)
            ->and(rgLandsWouldSend($s['tenant']))->toBe(0, 'a finished override is looked for again');

        rgLandsSweep($s['tenant']);
        expect(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE);
    } finally {
        rgLandsClean($s['tenant']);
    }
})->with(['nothing else', 'an old closed ticket', 'a newer message', 'the customer removed the message']);

it('the sweep lands the flag of a chat with an open ticket at once, then waits without using up its tries, and hands over when that ticket has ended', function (): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    rgLandsDecision($s, $message);
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], 'open');
    commitFixtures();
    rgLandsAge($message);
    $rest = sprintf('t:%s:ticketless-sweep:rest:%s', $s['tenant'], $message);
    // As the scheduler runs it: the memory of earlier passes stays, only the rest is over.
    $pass = static function () use ($s, $rest): void {
        Cache::forget($rest);
        asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep'));
        bindTenant($s['tenant']);
    };

    try {
        for ($i = 0; $i < TicketlessSweep::MAX_SENDS_PER_MESSAGE + 2; $i++) {
            $pass();
            expect(rgLandsState($s))->toBe(RG_LANDS_NO_TICKET);
        }

        rgLandsEnd($s, $open->identifier());
        $pass();
        expect(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE);
    } finally {
        rgLandsClean($s['tenant']);
    }
});

it('the sweep takes an RG override and an ordinary lost message in one pass, each with a limit of its own', function (): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    rgLandsDecision($s, $message);
    $other = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $other, 'tenant_id' => $s['tenant'], 'created_source' => 'telegram', 'language' => 'en']);
    $ordinary = ['tenant' => $s['tenant'], 'customer' => $other, 'conversation' => anotherConversation($s['tenant'], 'rg-lands-ordinary', $other)];
    ['message' => $lost] = rgLandsMessage($ordinary, '[FIXTURE] my deposit has not arrived');
    bindTenant($s['tenant']);
    switchAiOff();
    commitFixtures();
    rgLandsAge($message);
    rgLandsAge($lost);

    try {
        expect(asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep', ['--limit' => 1])))->toBe(0);
        bindTenant($s['tenant']);
        expect(rgLandsState($s)['rg_tickets'])->toBe(1)
            ->and(DB::table('tickets')->where('conversation_id', $ordinary['conversation']->identifier())->count())->toBe(1);
    } finally {
        rgLandsClean($s['tenant']);
    }
});

it('the sweep does not take an override of a blocked chat, or one older than a day', function (string $case): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    rgLandsDecision($s, $message);
    commitFixtures();
    rgLandsAge($message);

    try {
        expect(rgLandsWouldSend($s['tenant']))->toBe(1);
        if ($case === 'blocked') {
            DB::table('conversations')->where('id', $s['conversation']->identifier())->update(['state' => 'blocked']);
        } else {
            rgLandsAge($message, 90_000);
            DB::connection('pgsql_platform')->update('UPDATE conversations SET last_customer_message_at = now() WHERE id = ?', [$s['conversation']->identifier()]);
        }
        expect(rgLandsWouldSend($s['tenant']))->toBe(0);
    } finally {
        rgLandsClean($s['tenant']);
    }
})->with(['blocked', 'older than a day']);

// ── What counts as "the ticket is there" ────────────────────────────────────────

it('another ticket of the chat stands for this decision only when the RG team had it open at that moment', function (string $case, bool $settled): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    $row = static function (string $status, array $with = []) use ($s): string {
        return inboxTicketRow($s['tenant'], $s['conversation'], $status, $with)[0]->identifier();
    };
    $rg = ['idempotency_key' => 'rg:'.Str::uuid7()];
    // The question is asked after the flag step, so the customer carries the flag.
    app(RgFlagService::class)->set($s['customer'], '[FIXTURE] flagged', 'staff', ticketActor(['customers.rg_flag.set'])->identifier());

    $decision = null;
    match ($case) {
        'an RG ticket that ended before the decision' => rgLandsEnd($s, $row('open', $rg)),
        'an RG ticket that ended after the message, before the decision' => (static function () use ($s, $row, $rg, $message): void {
            $ticket = $row('open', $rg);
            commitFixtures();
            rgLandsAge($message);
            rgLandsEnd($s, $ticket);
        })(),
        default => null,
    };
    commitFixtures();
    bindTenant($s['tenant']);

    try {
        $decision = rgLandsDecision($s, $message);
        match ($case) {
            'an RG ticket that ended after the decision' => rgLandsEnd($s, $row('open', $rg)),
            'an open RG ticket' => $row('open', $rg),
            'an open ticket in the RG queue' => (static function () use ($row): void {
                departmentFixture('Fixture RG', isRg: true);
                $row('open', ['queue_id' => DB::table('queues')->where('is_rg', true)->value('id')]);
            })(),
            'an open ordinary ticket' => $row('open'),
            'its own ticket, marked as spam' => $row('spam', ['idempotency_key' => 'rg:'.$decision]),
            default => null,
        };

        expect(app(RgLanding::class)->of($decision, $s['conversation']->identifier())['ticket'])->toBe($settled);
    } finally {
        rgLandsClean($s['tenant']);
    }
})->with([
    ['an RG ticket that ended before the decision', false],
    ['an RG ticket that ended after the message, before the decision', false],
    ['an RG ticket that ended after the decision', true],
    ['an open RG ticket', true],
    ['an open ticket in the RG queue', true],
    ['an open ordinary ticket', false],
    ['its own ticket, marked as spam', true],
]);

it('a chat that still names a merged-away profile gets its RG ticket: the flag sits on the profile that lives', function (): void {
    $s = rgLandsScene();
    $survivor = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $survivor, 'tenant_id' => $s['tenant'], 'created_source' => 'telegram', 'language' => 'en']);
    DB::table('customers')->where('id', $s['customer'])->update(['merged_into_id' => $survivor]);
    ['message' => $message] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);

    rgLandsExecute($s, $decision, $message);

    expect((bool) DB::table('customers')->where('id', $survivor)->value('rg_flag'))->toBeTrue()
        ->and(rgLandsState($s)['rg_tickets'])->toBe(1);
});

it('after an unlink the person whose chat it is now decides: their flag asks for the ticket, the other profile\'s does not', function (string $cleared, int $tickets): void {
    $s = rgLandsScene();
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], 'open');
    ['message' => $message] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);
    rgLandsExecute($s, $decision, $message);
    // What UnlinkIdentity leaves: the chat belongs to a new profile, and the flag was carried over.
    $new = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $new, 'tenant_id' => $s['tenant'], 'created_source' => 'telegram', 'language' => 'en']);
    DB::table('conversations')->where('id', $s['conversation']->identifier())->update(['customer_id' => $new]);
    $staff = ticketActor(['customers.rg_flag.set'])->identifier();
    $flags = app(RgFlagService::class);
    $flags->set($new, '[FIXTURE] carried', 'staff', $staff);
    $flags->clear($cleared === 'the old profile' ? $s['customer'] : $new, '[FIXTURE] not this person', $staff);
    rgLandsEnd($s, $open->identifier());

    rgLandsExecute($s, $decision, $message);

    expect(rgLandsState($s)['rg_tickets'])->toBe($tickets);
})->with([['the old profile', 1], ['the chat\'s profile', 0]]);

it('a chat whose ticket slot names a ticket that has ended is not left waiting in silence', function (): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    rgLandsDecision($s, $message);
    [$open] = inboxTicketRow($s['tenant'], $s['conversation'], 'open');
    commitFixtures();
    rgLandsAge($message);

    try {
        rgLandsSweep($s['tenant']);
        expect(rgLandsWouldSend($s['tenant']))->toBe(0);
        DB::table('tickets')->where('id', $open->identifier())->update(['status' => 'closed']);
        expect(rgLandsWouldSend($s['tenant']))->toBe(1);
    } finally {
        rgLandsClean($s['tenant']);
    }
});

// ── With real second database sessions ──────────────────────────────────────────

it('a real deadlock with another session: the step runs again by itself and lands once', function (string $step): void {
    $s = rgLandsScene();
    ['message' => $message] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);
    if ($step === 'the ticket') {
        app(RgFlagService::class)->set($s['customer'], '[FIXTURE] landed', 'ai', null, ['message_id' => $message, 'conversation_id' => $s['conversation']->identifier(), 'decision_id' => $decision]);
        DB::transaction(static fn (): int => app(App\Support\Ids\TenantSequence::class)->next('ticket_number'));   // the counter row exists
    }
    commitFixtures();
    $tries = 0;

    try {
        // The other session holds the chat, waits until the override waits for it, and then asks
        // for the row the override holds: neither can go on, the database ends one of them.
        rgLandsProcesses($s['tenant'], [static function (string $dir) use ($s, $step): void {
            DB::connection('pgsql')->transaction(static function () use ($s, $step, $dir): void {
                DB::select('SELECT id FROM conversations WHERE id = ? FOR UPDATE', [$s['conversation']->identifier()]);
                touch("{$dir}/holds");
                rgLandsUntil(static fn (): bool => DB::selectOne('SELECT 1 AS w FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid)) LIMIT 1') !== null, 'the override to wait');
                $step === 'the flag'
                    ? DB::select('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$s['customer']])
                    : DB::select("SELECT 1 FROM tenant_sequences WHERE tenant_id = ? AND name = 'ticket_number' FOR UPDATE", [$s['tenant']]);
            });
        }], static function (string $dir) use ($s, $decision, $message, $step, &$tries): void {
            rgLandsUntil(static fn (): bool => file_exists("{$dir}/holds"), 'the other session');
            DB::connection('pgsql')->beforeExecuting(static function (string $query) use ($step, &$tries): void {
                $tries += (int) (preg_match($step === 'the flag' ? '/^\s*INSERT INTO rg_flag_history/i' : '/^\s*UPDATE tenant_sequences/i', $query) === 1);
            });
            rgLandsExecute($s, $decision, $message);
        });

        expect($tries)->toBeGreaterThan(1, 'there was no deadlock: this test proves nothing')
            ->and(rgLandsState($s))->toEqual($step === 'the flag' ? RG_LANDS_ALL_ONCE : ['templates' => 0, 'rg_events' => 0] + RG_LANDS_ALL_ONCE);
    } finally {
        DB::purge('pgsql');
        rgLandsClean($s['tenant']);
    }
})->with(['the flag', 'the ticket']);

it('five processes in the same moment: one flag, one template, one ticket, and no process reports a fault', function (string $who): void {
    $s = rgLandsScene();
    ['message' => $message, 'event' => $event] = rgLandsMessage($s);
    $decision = rgLandsDecision($s, $message);
    commitFixtures();
    rgLandsAge($message);
    $go = microtime(true) + 1.0;
    $acts = $who === 'at the override itself'
        ? array_fill(0, 5, static fn () => rgLandsExecute($s, $decision, $message))
        : [
            static fn () => (new ClassifyInboundMessage($event))->handle(app(InboundClassification::class)),
            static fn () => (new ClassifyInboundMessage($event))->handle(app(InboundClassification::class)),
            static fn () => app(TicketlessSweep::class)->sweep(50),
            static fn () => app(TicketlessSweep::class)->sweep(50),
            static fn () => (new ResumeHandoff($decision))->handle(app(RouteExecutor::class)),
        ];

    try {
        rgLandsProcesses($s['tenant'], array_map(static fn (Closure $act): Closure => static function (string $dir) use ($act, $go): void {
            $errors = rgLandsErrors();
            if (microtime(true) < $go) {
                time_sleep_until($go);
            }
            $act();
            if (count($errors) > 0) {
                file_put_contents($dir.'/error-log-'.getmypid(), json_encode($errors->getArrayCopy()));
            }
        }, $acts));

        expect(rgLandsState($s))->toBe(RG_LANDS_ALL_ONCE);
    } finally {
        DB::purge('pgsql');
        rgLandsClean($s['tenant']);
    }
})->with(['the job\'s retry, the sweep and the resumed handoff', 'at the override itself']);

it('after the last try an error line names the company, the decision and the kind of error, never a text', function (): void {
    $errors = rgLandsErrors();
    $tenantId = bindTenant(createTenant());
    $job = new ResumeHandoff('018f6b2e-0000-7000-8000-0000000000aa');
    app(App\Support\Tenancy\TenantContext::class)->clear();   // as the queue calls it
    $job->failed(new RuntimeException('[FIXTURE] I lost my rent money'));

    expect($errors)->toHaveCount(1)
        ->and($errors[0])->toBe(['message' => 'ai.handoff.not_carried_out', 'context' => ['tenant_id' => $tenantId, 'correlation_id' => $job->correlationId, 'decision_id' => '018f6b2e-0000-7000-8000-0000000000aa', 'cause' => RuntimeException::class]]);
});
