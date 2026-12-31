<?php

declare(strict_types=1);

use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Jobs\Kb\KbSearchIndexer;
use App\Jobs\Modules\ReleaseParkedWork;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Models\TelegramBot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-12, EC-06, BR-04, AC-03 and B6-S13 L07: what arrives for a module that is off waits
| whole and runs in the order it came when the module is on again; nothing is thrown away.
*/

function parkedBot(): string
{
    return TelegramBot::query()->create([
        'telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999), 'username' => 'fixture_parked_bot',
        'display_name' => 'Fixture Parked Bot', 'mode' => 'direct',
    ])->id;
}

/** @return array<string, mixed> */
function parkedUpdate(int $id, string $status = 'kicked'): array
{
    return ['update_id' => $id, 'my_chat_member' => ['chat' => ['id' => 900001, 'type' => 'private'], 'new_chat_member' => ['status' => $status]]];
}

it('EC-06: Telegram off keeps every update once and whole, and hands them out oldest first', function (): void {
    [, $user] = settingsScene();
    $bot = parkedBot();
    app(ModuleSwitches::class)->flip('telegram.enabled', false, $user->identifier());

    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(71));
    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(72, 'member'));
    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(71)); // delivered again
    expect(app(ParkedWork::class)->counts())->toBe(['telegram.enabled' => 2])
        ->and(outboxPayloads('telegram.bot_blocked'))->toBe([], 'nothing ran while it was off');

    Queue::fake();
    app(ModuleSwitches::class)->flip('telegram.enabled', true, $user->identifier());
    (new ReleaseParkedWork('telegram.enabled'))->handle(app(ParkedWork::class), app(ModuleSwitches::class));
    $order = [];
    Queue::assertPushed(RouteTelegramUpdate::class, function (RouteTelegramUpdate $job) use (&$order): bool {
        $order[] = (fn (): mixed => $this->update['update_id'])->call($job);

        return true;
    });
    expect($order)->toBe([71, 72])
        ->and(app(ParkedWork::class)->counts())->toBe([])
        // C-13: what a customer wrote is not kept a second time once it has been handed out.
        ->and(DB::table('parked_module_work')->pluck('reference')->all())->toBe(['{}', '{}']);
});

it('EC-06: a second update does not overtake one that still waits, although the module is on again', function (): void {
    [, $user] = settingsScene();
    $bot = parkedBot();
    app(ModuleSwitches::class)->flip('telegram.enabled', false, $user->identifier());
    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(81));

    // The release job is held back, as if its worker were busy.
    Queue::fake([ReleaseParkedWork::class]);
    app(ModuleSwitches::class)->flip('telegram.enabled', true, $user->identifier());
    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(82, 'member'));
    expect(app(ParkedWork::class)->counts())->toBe(['telegram.enabled' => 2])
        ->and(outboxPayloads('telegram.bot_unblocked'))->toBe([]);
    Queue::assertPushed(ReleaseParkedWork::class, 2);
});

it('EC-06: a durable consumer waits by its event, and the event is run once when the module is back', function (): void {
    [, $user] = settingsScene();
    app(ModuleSwitches::class)->flip('kb.enabled', false, $user->identifier(), confirmed: ['ai_chatbot.enabled', 'ai_copilot.enabled']);
    $event = (string) Str::uuid7();
    KbSearchIndexer::dispatchSync($event);
    KbSearchIndexer::dispatchSync($event);
    expect(app(ParkedWork::class)->counts())->toBe(['kb.enabled' => 1]);

    Queue::fake();
    app(ModuleSwitches::class)->flip('kb.enabled', true, $user->identifier(), confirmed: ['ai_chatbot.enabled', 'ai_copilot.enabled']);
    $release = static fn () => (new ReleaseParkedWork('kb.enabled'))->handle(app(ParkedWork::class), app(ModuleSwitches::class));
    $release();
    $release();
    Queue::assertPushed(KbSearchIndexer::class, 1);
});

it('a release stops when somebody turns the module off again, and the minute sweep finds what was left', function (): void {
    [, $user] = settingsScene();
    app(ParkedWork::class)->park('sla.enabled', KbSearchIndexer::class, (string) Str::uuid7());
    app(ModuleSwitches::class)->flip('sla.enabled', false, $user->identifier());
    (new ReleaseParkedWork('sla.enabled'))->handle(app(ParkedWork::class), app(ModuleSwitches::class));
    expect(app(ParkedWork::class)->counts())->toBe(['sla.enabled' => 1]);

    Queue::fake(); // the job of the flip itself is lost
    app(ModuleSwitches::class)->flip('sla.enabled', true, $user->identifier());
    Queue::fake();
    try {
        expect(runScheduledCommand('modules:release-parked'))->toBe(0);
        Queue::assertPushed(ReleaseParkedWork::class, static fn (ReleaseParkedWork $job): bool => $job->featureKey === 'sla.enabled');
    } finally {
        cleanupTenants([$GLOBALS['__settings_tenant']->identifier()]);
    }
});

it('L07: with voice off only a message with a voice waits; every other message goes on', function (): void {
    [, $user] = settingsScene();
    $bot = parkedBot();
    app(ModuleSwitches::class)->flip('voice.enabled', false, $user->identifier());

    RouteTelegramUpdate::dispatchSync($bot, parkedUpdate(91));
    expect(app(ParkedWork::class)->counts())->toBe([]);
    RouteTelegramUpdate::dispatchSync($bot, ['update_id' => 92, 'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => 5, 'type' => 'private'], 'from' => ['id' => 5, 'is_bot' => false, 'first_name' => 'Abebe'], 'voice' => ['file_id' => 'x', 'file_unique_id' => 'y', 'duration' => 3]]]);
    expect(app(ParkedWork::class)->counts())->toBe(['voice.enabled' => 1]);
});
