<?php

declare(strict_types=1);

use App\Domain\Ai\Pipeline\ChatbotEnablement;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Jobs\OutboxConsumer;
use App\Models\Conversation;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Adapters\FakeChannelAdapter;

require_once __DIR__.'/SettingsSupport.php';

/* Doc 16 FR-12, AC-07, AC-10, H-22: what really happens behind a hold and behind a module that is off. The same hold for SMS: Sms/HoldAllSendsTest. */

/** @return array{0: Conversation, 1: FakeChannelAdapter} one chat of this channel that can be answered */
function heldChat(string $channel): array
{
    $adapter = new FakeChannelAdapter(new Capabilities(maxText: 4096, mediaTypes: ['photo'], supportsTyping: false, supportsEdit: false, supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none()));
    $registry = new AdapterRegistry;
    $registry->register($channel, $adapter, 'webchat-in', 'webchat-out');
    app()->instance(AdapterRegistry::class, $registry);
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@held_'.Str::random(5), 'is_shell' => true, 'created_source' => 'staff']);

    return [app(ConversationRepository::class)->findOrCreateForInbound($channel, 'bot-1', 'held-'.Str::random(6), $customer->identifier()), $adapter];
}

it('"Hold all sends" keeps every reply in its order, and lets them go in that order afterwards', function (): void {
    [$tenant, $user] = settingsScene();
    [$chat, $adapter] = heldChat('fakechan');
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => true, 'reason' => 'Wrong text'])->assertOk();
    foreach (['first', 'second'] as $text) {
        app(ComposeOutbound::class)->compose($chat, 'agent', null, 'text', $text);
        bindTenant($tenant);
    }
    expect(app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')))->toBe(0)
        ->and(DB::table('messages')->pluck('delivery_state')->unique()->all())->toBe(['queued'])->and($adapter->sent)->toBe([]);
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => false])->assertOk();
    bindTenant($tenant);
    for ($i = 1; $i <= 4; $i++) {
        app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')->addMinutes($i));
    }
    expect(DB::table('messages')->orderBy('created_at')->pluck('delivery_state', 'body')->all())->toBe(['first' => 'sent', 'second' => 'sent']);
});

it('a channel that is off: what was written before waits in its lane, and nothing new is taken', function (): void {
    [$tenant, $user] = settingsScene(['tickets.view', 'tickets.reply', 'conversations.view', 'features.toggle']);
    [$chat] = heldChat('telegram');
    app(ComposeOutbound::class)->compose($chat, 'agent', null, 'text', 'before');
    bindTenant($tenant);
    DB::table('messages')->update(['delivery_state' => 'queued']);
    app(ModuleSwitches::class)->flip('telegram.enabled', false, $user->identifier());
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')->addMinute());
    expect(DB::table('messages')->value('delivery_state'))->toBe('queued');

    // FR-12: the door of the composer says so, and the text stays with the person who wrote it.
    [$tenant, , $open, , $agent] = copilotScene();
    DB::table('conversations')->where('id', $open->identifier())->update(['channel' => 'telegram']);
    app(ModuleSwitches::class)->flip('telegram.enabled', false, $agent->identifier());
    $answer = test()->actingAs($agent, 'staff')->postJson('https://localhost/inbox/thread/'.$open->identifier().'/reply', ['body' => 'after'])->assertStatus(403);
    bindTenant($tenant);
    expect($answer->json('code'))->toBe('feature_disabled')->and(DB::table('messages')->where('body', 'after')->exists())->toBeFalse();
});

it('the chatbot says nothing while its module is off, whatever its own switches say', function (): void {
    [, $user] = settingsScene();
    $asks = app(ChatbotEnablement::class);
    app(App\Domain\Ai\Config\ConfigVersions::class);
    app(ModuleSwitches::class)->flip('ai_chatbot.enabled', false, $user->identifier(), confirmed: ['ai_copilot.enabled'] === app(ModuleSwitches::class)->plan('ai_chatbot.enabled', false)->also ? ['ai_copilot.enabled'] : []);
    expect($asks->enabledFor('chatbot', 'telegram', null))->toBeFalse();
});

it('every consumer that a module keeps waiting really waits while the module is off', function (string $module, array $consumers, bool $waits): void {
    [, $user] = settingsScene();
    $switches = app(ModuleSwitches::class);
    $switches->flip($module, $waits, $user->identifier(), confirmed: $switches->plan($module, $waits)->also, typed: 'CLOSE ALL');
    foreach ($consumers as $at => $consumer) {
        $consumer::dispatchSync((string) Str::uuid7());
        expect(app(ParkedWork::class)->counts()[$module] ?? 0)->toBe($at + 1, "{$consumer} ran although {$module} says to wait");
    }
})->with(static function (): iterable {
    /** @var list<array{key: string, kind?: string, parks?: list<class-string>}> $modules */
    $modules = require dirname(__DIR__, 3).'/registries/features.php';
    foreach ($modules as $module) {
        // A Telegram update is no event of ours: ParkedWorkTest.
        $consumers = array_values(array_filter($module['parks'] ?? [], static fn (string $class): bool => is_subclass_of($class, OutboxConsumer::class)));
        if ($consumers !== []) {
            yield $module['key'] => [$module['key'], $consumers, ($module['kind'] ?? null) === 'stop'];
        }
    }
});
