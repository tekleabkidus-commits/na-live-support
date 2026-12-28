<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Automation\Rules\RuleWriter;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Inbound\BatchTailHint;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Automation\ActionChainJob;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Providers\TelegramServiceProvider;
use App\Support\Events\ConsumerRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-11 / BR-03 + Doc 09 §4.2 — the owner's phone never wakes the robot
|--------------------------------------------------------------------------
|
| A message the account owner types on the phone is stored as direction=in,
| author_type=agent. It is a STAFF reply. Doc 09's pipeline is "per inbound
| CUSTOMER message", Doc 06 has no ticket source for it, Doc 12's trigger is
| "message.received (customer)" and its next_response clock "re-arms on each
| customer message". On the first live day the platform checked only the
| direction: the customer got a robot greeting because the owner wrote.
|
| Every message here enters by the real webhook door, and EVERY registered
| consumer of every event it causes then runs, in the registry's order — so a
| new consumer that forgets the author fails here too. "AI off" is the pilot's
| real state: the production provider behind the production egress guard.
*/

const OWNER_ID = 900000100;
const PLAYER_ID = 900000200;

/** @return array{key: string, secret: string, bot: TelegramBot, driver: FakeDriver|null} */
function ownerPhoneLine(string $ai): array
{
    config(['telegram.api_base' => 'http://mock-telegram:8081', 'telegram.webhook_base' => 'https://dev.fixture.example']);
    foreach ([
        App\Domain\Telegram\Api\TelegramBotApi::class,
        App\Domain\Telegram\Api\TelegramApi::class,
        AdapterRegistry::class,
        App\Domain\Conversations\Inbound\InboundAuthorResolvers::class,
        App\Domain\Conversations\Media\SourceUrlResolvers::class,
    ] as $singleton) {
        app()->forgetInstance($singleton);
    }
    (new TelegramServiceProvider(app()))->boot();
    Http::delete('http://mock-telegram:8081/_recorded');
    Cache::flush();
    Queue::fake([ConfirmBatchTail::class, ActionChainJob::class]);

    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $result = app(BotProvisioner::class)->register('8144038606:FAKECREDoooooooooooooooooooooooooo', 'business');
    $secret = collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->where('method', 'setWebhook')->last()['params']['secret_token'];
    DB::table('telegram_business_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'bot_id' => $result['bot']->id,
        'connection_id' => 'fixture-conn-owner', 'account_user_id' => OWNER_ID, 'account_name' => 'Fixture Account',
        'user_chat_id' => OWNER_ID, 'state' => 'active', 'can_reply' => true,
    ]);

    return ['key' => Str::afterLast($result['webhook_url'], '/'), 'secret' => $secret, 'bot' => $result['bot'], 'driver' => $ai === 'on' ? aiSwitchedOn() : switchAiOff()];
}

/** A working AI whose chatbot answers by itself: one classification, one search, one closing answer. */
function aiSwitchedOn(): FakeDriver
{
    $actor = (string) Str::uuid7();
    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('thresholds', 'default', ['chatbot_enabled' => true, 'rg_min' => 0.8, 'handoff_below' => 0.3, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], $actor), $actor);

    $driver = new FakeDriver(new FixturesOnlyEgress);
    $driver->queue(new ProviderResponse((string) json_encode(['intent' => 'other', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => 0.05, 'confidence' => 0.8]), 10, 10));
    $driver->queue(new ProviderResponse('', 0, 0, [], [array_fill(0, 1024, 0.5)]));
    $driver->queue(new ProviderResponse((string) json_encode(['action' => 'resolve', 'closing_text' => 'Glad to help. Have a nice day.']), 10, 10));
    app(ProviderRegistry::class)->swap('fake-owner', $driver);
    config([
        'ai.default_routing.fast' => [['provider' => 'fake-owner', 'model' => 'm']],
        'ai.default_routing.strong' => [['provider' => 'fake-owner', 'model' => 'm']],
        'ai.default_routing.embeddings' => [['provider' => 'fake-owner', 'model' => 'e']],
    ]);

    return $driver;
}

/** One message in the private chat, by the owner or by the player, through the webhook door. */
function phoneMessage(array $ctx, int $from, int $messageId, string $text): Message
{
    test()->postJson('/api/webhooks/telegram/'.$ctx['key'], [
        'update_id' => 950000000 + $messageId,
        'business_message' => [
            'message_id' => $messageId, 'date' => 1754700000, 'text' => $text,
            'business_connection_id' => 'fixture-conn-owner',
            'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Fixture'],
            'chat' => ['id' => PLAYER_ID, 'type' => 'private', 'first_name' => 'Fixture'],
        ],
    ], ['X-Telegram-Bot-Api-Secret-Token' => $ctx['secret']])->assertStatus(202);
    bindTenant($ctx['bot']->tenant_id);

    return Message::query()->where('external_message_id', (string) $messageId)->sole();
}

/**
 * The relay and the workers: every registered consumer of every event not handled yet.
 * With AI off the egress guard is on for the AI consumers only: the others also write to
 * the search server, and the guard accepts nothing but the rented https one.
 */
function deliverEvents(array $ctx, string $only = '%'): void
{
    while (($row = DB::table('outbox')->where('name', 'like', $only)->whereNotIn('event_id', DB::table('events')->select('id'))->orderBy('id')->first()) !== null) {
        DB::table('events')->insert([
            'id' => $row->event_id, 'tenant_id' => $row->tenant_id, 'name' => $row->name,
            'schema_version' => $row->schema_version, 'payload' => $row->payload,
        ]);
        foreach (ConsumerRegistry::consumersFor($row->name) as $consumer) {
            if ($ctx['driver'] === null) {
                config(['egress.mode' => str_starts_with($consumer, 'App\\Jobs\\Ai\\') ? 'app' : 'proxy']);
            }
            app()->call([new $consumer($row->event_id), 'handle']);
            bindTenant($ctx['bot']->tenant_id);
        }
    }
}

/** Two seconds later: the waiting debounce jobs run, oldest first. */
function twoSecondsLater(): void
{
    foreach (Queue::pushed(ConfirmBatchTail::class) as $job) {
        $job->handle(app(BatchTailHint::class));
    }
}

function automaticMessages(Conversation $conversation): array
{
    return DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->orderBy('id')->get(['author_type', 'body'])->all();
}

dataset('AI', ['AI off' => ['off'], 'AI on' => ['on']]);

it('the owner writes first, with no ticket: no automatic answer, no classification, no ticket — the message is only kept in the thread', function (string $ai): void {
    $ctx = ownerPhoneLine($ai);

    $message = phoneMessage($ctx, OWNER_ID, 71001, '[FIXTURE] hello, this is the owner');
    $conversation = Conversation::query()->findOrFail($message->conversation_id);
    expect($message->author_type)->toBe('agent')->and($message->direction)->toBe('in');
    twoSecondsLater();
    deliverEvents($ctx);

    expect(automaticMessages($conversation))->toBe([], 'the person got an automatic answer because the OWNER wrote')
        ->and(DB::table('ai_decisions')->count())->toBe(0, 'the owner was classified like a customer')
        ->and(DB::table('tickets')->count())->toBe(0, 'the message of the owner opened a ticket')
        ->and($ctx['driver']?->seen ?? [])->toBe([], 'the owner\'s words were sent to the AI provider');
})->with('AI');

it('the customer writes and the owner answers from the phone: the customer\'s message is still handled once, and the owner\'s words are never part of it', function (string $ai): void {
    $ctx = ownerPhoneLine($ai);

    $question = phoneMessage($ctx, PLAYER_ID, 71002, '[FIXTURE] my deposit has not arrived');
    $answer = phoneMessage($ctx, OWNER_ID, 71003, '[FIXTURE] I am looking at it');
    $conversation = Conversation::query()->findOrFail($question->conversation_id);
    expect($answer->conversation_id)->toBe($question->conversation_id)->and($answer->author_type)->toBe('agent');

    // The owner was faster than the debounce: that message must not take the customer's place.
    twoSecondsLater();
    expect(app(BatchTailHint::class)->tailFor($conversation->identifier()))->toBe($question->identifier(), 'the owner\'s message hides the customer\'s waiting message');
    deliverEvents($ctx);

    $classified = DB::table('ai_decisions')->where('task', 'classify_message')->get(['message_id', 'request_payload']);
    expect($classified)->toHaveCount(1)
        ->and($classified[0]->message_id)->toBe($question->identifier());
    if ($ai === 'on') {
        expect(json_decode((string) $classified[0]->request_payload, true)['burst'])->toBe('[FIXTURE] my deposit has not arrived');
    }

    $sent = array_values(array_filter(automaticMessages($conversation), static fn (object $m): bool => $m->author_type === 'ai')); // a star-rating question may follow
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toContain((string) __('ai.disclosure.sentence', [], 'en')) // N-08 stays
        ->and(DB::table('tickets')->count())->toBe($ai === 'off' ? 1 : 0);
})->with('AI');

it('the owner writes and then the customer answers: the customer\'s message is handled as usual, whatever the owner wrote before it', function (string $ai): void {
    $ctx = ownerPhoneLine($ai);

    phoneMessage($ctx, OWNER_ID, 71004, '[FIXTURE] did you receive your bonus?');
    twoSecondsLater();
    deliverEvents($ctx);
    $answer = phoneMessage($ctx, PLAYER_ID, 71005, '[FIXTURE] no, nothing came');
    $conversation = Conversation::query()->findOrFail($answer->conversation_id);
    // Before the two seconds are over — where the live relay usually is.
    deliverEvents($ctx);

    $classified = DB::table('ai_decisions')->where('task', 'classify_message')->get(['message_id', 'request_payload']);
    expect($classified)->toHaveCount(1, 'the customer\'s answer was lost, or the owner was classified too')
        ->and($classified[0]->message_id)->toBe($answer->identifier());
    if ($ai === 'on') {
        expect(json_decode((string) $classified[0]->request_payload, true)['burst'])->toBe('[FIXTURE] no, nothing came');
    }

    $sent = array_values(array_filter(automaticMessages($conversation), static fn (object $m): bool => $m->author_type === 'ai')); // a star-rating question may follow
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toContain((string) __('ai.disclosure.sentence', [], 'en'))
        ->and(DB::table('tickets')->count())->toBe($ai === 'off' ? 1 : 0);
})->with('AI');

it('the classify-only door (Doc 12) refuses an owner message as well', function (): void {
    $ctx = ownerPhoneLine('on');
    $message = phoneMessage($ctx, OWNER_ID, 71006, '[FIXTURE] hello');

    expect(app(InboundClassification::class)->classifyOnly($message->identifier()))->toBeNull()
        ->and(DB::table('ai_decisions')->count())->toBe(0);
});

it('Doc 06 FR-08/FR-10/EC-09: only a CUSTOMER message reopens a finished ticket or opens the next one', function (string $last, string $stampedEarlier): void {
    $ctx = ownerPhoneLine('off');
    $conversation = Conversation::query()->findOrFail(phoneMessage($ctx, OWNER_ID, 71007, '[FIXTURE] first')->conversation_id);
    $ticket = machineClosedTicket($conversation, match ($last) {
        'resolved' => 'resolved', // owner ruling 2026-12-28, over Doc 06 EC-08's staff reply
        'terminal spam' => 'open',
        default => 'closed',
    });
    if ($last === 'terminal spam') {
        app(TicketTransitionService::class)->transition($ticket, TicketStatus::Spam, TransitionContext::system('fixture spam'));
    }
    commitFixtures(); // only the platform role may move these stamps

    try {
        if ($stampedEarlier !== '') {
            DB::connection('pgsql_platform')->update($stampedEarlier, [$ticket->identifier()]);
        }
        $tickets = fn (): array => DB::table('tickets')->pluck('status', 'id')->all();
        $before = $tickets();

        phoneMessage($ctx, OWNER_ID, 71008, '[FIXTURE] by the way');
        deliverEvents($ctx, 'message.received');
        expect($tickets())->toBe($before, 'the owner\'s phone message reopened or opened a ticket')
            ->and(automaticMessages($conversation))->toBe([]);

        // The control: the customer's message still does.
        phoneMessage($ctx, PLAYER_ID, 71009, '[FIXTURE] it happened again');
        deliverEvents($ctx, 'message.received');
        expect(DB::table('tickets')->whereIn('status', ['new', 'open'])->count())->toBe(1);
    } finally {
        cleanupTenants([$ctx['bot']->tenant_id]);
    }
})->with([
    ['resolved', ''],
    ['closed within the window', ''],
    ['closed beyond the window', "UPDATE tickets SET closed_at = closed_at - interval '30 days' WHERE id = ?"],
    ['terminal spam', "UPDATE tickets SET spam_marked_at = spam_marked_at - interval '8 days' WHERE id = ?"],
]);

it('Doc 12 FR-01/FR-09: an owner message fires no "message received (customer)" rule and starts no "answer the customer" clock; a customer message does both', function (): void {
    $ctx = ownerPhoneLine('off');
    app(PolicyWriter::class)->create([
        'name' => 'Fixture policy', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 600, 'resolution_s' => 86400]],
    ], (string) Str::uuid7());
    phoneMessage($ctx, PLAYER_ID, 71010, '[FIXTURE] help please');
    deliverEvents($ctx); // AI off: a person takes over, so there is a ticket with its clocks
    expect(DB::table('sla_instance_stages')->pluck('stage')->sort()->values()->all())->toBe(['first_response', 'resolution']);

    $author = grantAllPermissions(ticketActor([]));
    $rules = app(RuleWriter::class);
    $rule = $rules->create(['name' => 'Fixture rule', 'trigger' => 'message.received', 'conditions' => ['all' => []], 'actions' => [['type' => 'add_tags', 'tags' => ['fixture']]], 'cooldown_seconds' => 0], $author);
    $rules->activate($rule['rule_id'], $rule['revision_id'], $author);
    $fired = fn (): int => DB::table('automation_rule_executions')->where('rule_id', $rule['rule_id'])->count();
    $clocks = fn (): int => DB::table('sla_instance_stages')->where('stage', 'next_response')->count();

    phoneMessage($ctx, OWNER_ID, 71011, '[FIXTURE] on it');
    deliverEvents($ctx);
    expect($fired())->toBe(0, 'an operator rule for customer messages ran because the owner wrote')
        ->and($clocks())->toBe(0, 'the owner\'s own reply started an "answer the customer" clock');

    phoneMessage($ctx, PLAYER_ID, 71012, '[FIXTURE] thank you');
    deliverEvents($ctx);
    expect($fired())->toBe(1)->and($clocks())->toBe(1);
});
