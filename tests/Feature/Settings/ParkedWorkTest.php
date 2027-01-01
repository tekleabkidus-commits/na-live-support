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
        ->and(waitingEvents('telegram.bot_blocked'))->toBe([], 'nothing ran while it was off');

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
        ->and(waitingEvents('telegram.bot_unblocked'))->toBe([]);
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

/** The queue `telegram-in` as it is: first in, first out, and what a job sends goes to its end. */
function parkedQueue(TelegramBot $bot): void
{
    for ($round = 0; $round < 5; $round++) {
        $jobs = [...Queue::pushed(RouteTelegramUpdate::class), ...Queue::pushed(App\Jobs\Conversations\NormalizeInbound::class)];
        Queue::fake();
        foreach ($jobs as $job) {
            bindTenant(App\Models\Tenant::query()->findOrFail($bot->getAttribute('tenant_id')));
            app()->call([$job, 'handle']);
        }
    }
    bindTenant(App\Models\Tenant::query()->findOrFail($bot->getAttribute('tenant_id')));
}

it('EC-06: a message and its deletion meet, whichever of the two is here first', function (?string $off, array $content): void {
    [, $user] = settingsScene();
    $bot = TelegramBot::query()->create(['telegram_bot_id' => 8144038606, 'username' => 'fixture_order_bot', 'display_name' => 'Fixture Bot', 'mode' => 'hybrid', 'status' => 'active']);
    foreach (['conn-1' => 700, 'conn-2' => 701] as $connection => $account) {
        DB::table('telegram_business_connections')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $bot->tenant_id, 'bot_id' => $bot->id, 'connection_id' => $connection, 'account_user_id' => $account, 'account_name' => 'Fixture Support', 'user_chat_id' => $account, 'state' => 'active', 'can_reply' => true]);
    }
    $chat = ['id' => 900, 'type' => 'private', 'first_name' => 'Hanna'];
    $message = static fn (int $update, int $id, string $connection): array => ['update_id' => $update, 'business_message' => ['message_id' => $id, 'business_connection_id' => $connection, 'date' => time(), 'from' => ['id' => 900, 'is_bot' => false, 'first_name' => 'Hanna'], 'chat' => $chat] + $content];
    Queue::fake();
    if ($off !== null) {
        app(ModuleSwitches::class)->flip($off, false, $user->identifier());
    }
    RouteTelegramUpdate::dispatch($bot->id, $message(1, 11, 'conn-1'));
    RouteTelegramUpdate::dispatch($bot->id, $message(2, 11, 'conn-2')); // the same number on another account is another message
    RouteTelegramUpdate::dispatch($bot->id, ['update_id' => 3, 'deleted_business_messages' => ['business_connection_id' => 'conn-1', 'chat' => $chat, 'message_ids' => [11]]]);
    parkedQueue($bot);
    if ($off !== null) {
        expect(App\Models\Message::query()->count())->toBe(0);
        app(ModuleSwitches::class)->flip($off, true, $user->identifier());
        app()->call([new ReleaseParkedWork($off), 'handle']);
        parkedQueue($bot);
    }
    $deleted = App\Models\Message::query()->get()->mapWithKeys(static fn (App\Models\Message $m): array => [$m->channel_meta['connection_id'] => $m->getAttribute('deleted_at') !== null])->all();
    expect($deleted)->toEqualCanonicalizing(['conn-1' => true, 'conn-2' => false])->and($deleted['conn-1'])->toBeTrue()
        ->and(DB::table('message_revisions')->where('revision_kind', 'delete')->count())->toBe(1)
        ->and(DB::table('early_message_deletions')->count())->toBe(0);
})->with([
    'close together, everything on' => [null, ['text' => 'my PIN is 4711']],
    'Telegram was off' => ['telegram.enabled', ['text' => 'my PIN is 4711']],
    'only voice messages were off' => ['voice.enabled', ['voice' => ['file_id' => 'x', 'file_unique_id' => 'y', 'duration' => 3, 'mime_type' => 'audio/ogg']]],
]);

it('L07: a changed caption of a voice message waits behind it', function (): void {
    [, $user] = settingsScene();
    $bot = parkedBot();
    app(ModuleSwitches::class)->flip('voice.enabled', false, $user->identifier());
    RouteTelegramUpdate::dispatchSync($bot, ['update_id' => 95, 'edited_message' => ['message_id' => 1, 'date' => time(), 'edit_date' => time(), 'caption' => 'new', 'chat' => ['id' => 5, 'type' => 'private'], 'from' => ['id' => 5, 'is_bot' => false, 'first_name' => 'Abebe'], 'voice' => ['file_id' => 'x', 'file_unique_id' => 'y', 'duration' => 3]]]);
    expect(app(ParkedWork::class)->counts())->toBe(['voice.enabled' => 1]);
});

it('asks its question from an index, removes what was handed out long ago, and cannot remove what waits', function (): void {
    settingsScene();
    $parked = app(ParkedWork::class);
    foreach (['a', 'b', 'c'] as $which) {
        $parked->park('sla.enabled', KbSearchIndexer::class, (string) Str::uuid7(), ['which' => $which]);
    }
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = implode("\n", array_column(array_map(static fn (object $r): array => (array) $r, DB::select("EXPLAIN SELECT 1 FROM parked_module_work WHERE feature_key = 'sla.enabled' AND released_at IS NULL LIMIT 1")), 'QUERY PLAN'));
    expect($plan)->toContain('parked_module_work_unreleased');

    [$old, $fresh] = DB::table('parked_module_work')->orderBy('id')->limit(2)->pluck('id')->all();
    DB::table('parked_module_work')->whereIn('id', [$old, $fresh])->update(['released_at' => DB::raw('clock_timestamp()'), 'handed_out_at' => DB::raw('clock_timestamp()')]);
    DB::table('parked_module_work')->where('id', $old)->update(['handed_out_at' => DB::raw("clock_timestamp() - interval '31 days'")]);
    expect($parked->forgetHandedOut())->toBe(1)->and(DB::table('parked_module_work')->delete())->toBe(1, 'the one that was handed out today')
        ->and($parked->counts())->toBe(['sla.enabled' => 1], 'no code and no mistake removes what waits');
});
