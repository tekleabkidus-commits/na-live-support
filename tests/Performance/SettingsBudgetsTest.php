<?php

declare(strict_types=1);

use App\Domain\Branding\Checks\LookChecks;
use App\Domain\Branding\ThemeStore;
use App\Domain\Branding\ThemeTokens;
use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Domain\Notifications\Choices;
use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextManager;
use App\Domain\Translations\TextOverrides;
use App\Jobs\Kb\KbSearchIndexer;
use App\Jobs\Modules\ReleaseParkedWork;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Branding/BrandingSupport.php';

/*
| Doc 16 §5 and §12, measured on the machine the tests run on. The load test of Document 19 (L2,
| its data sizes) has the last word; what is asserted here is that nothing grew out of its size.
*/

it('PERF-01, PERF-03, NFR-03: the look and a switch cost an open page next to nothing', function (): void {
    [, $user] = brandScene();
    settingsPage($user, '/general')->assertOk();
    [$themes, $tokens, $gate] = [app(ThemeStore::class), app(ThemeTokens::class), app(ModuleGate::class)];

    expect(strlen($tokens->css($themes->live()['payload'])))->toBeLessThanOrEqual(4096);
    $look = measure(static fn () => $themes->live());
    reportBudget('live look, from its copy', 0.5, $look);
    assertBudget('live look, from its copy', $look, 0.5);

    $switch = measure(static fn () => $gate->on('sms.enabled'));
    reportBudget('is a module on', 0.2, $switch);
    assertBudget('is a module on', $switch, 0.2);
});

it('PERF-02: who wants a notice is known within a millisecond', function (): void {
    [, $user] = settingsScene();
    $choices = app(Choices::class);
    $family = App\Domain\Notifications\Families::of('notify.inbox.assignment');
    $answer = measure(static fn () => $choices->now($user->identifier(), $family));
    reportBudget('choices of one person', 1.0, $answer);
    assertBudget('choices of one person', $answer, 1.0);
});

it('PERF-04: a company with two thousand texts of its own pays less than 0.1 ms for each text it shows', function (): void {
    [, $user] = settingsScene();
    $own = [];
    foreach (array_slice(array_keys(app(ShippedTexts::class)->in('en')), 0, 2000) as $key) {
        $own[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $GLOBALS['__settings_tenant']->identifier(), 'key' => $key, 'language_code' => 'en', 'value' => 'Words of the company', 'updated_by' => $user->identifier()];
    }
    $shipped = measure(static fn () => __('settings.screen.title'));
    foreach (array_chunk($own, 500) as $some) {
        DB::table('translation_overrides')->insert($some);
    }
    app(TextOverrides::class)->put('settings.screen.title', 'en', 'Words of the company again', $user->identifier());
    $merged = measure(static fn () => __('settings.screen.title'));
    $more = ['p50' => max(0.0, $merged['p50'] - $shipped['p50']), 'p99' => max(0.0, $merged['p99'] - $shipped['p99']), 'max' => $merged['max']];
    reportBudget('own wording, on top of a text', 0.1, $more);
    assertBudget('own wording, on top of a text', $more, 0.1);
});

it('NFR-02, NFR-04: the pages open and the texts are searched within their time', function (): void {
    [, $user] = settingsScene();
    foreach (['/general', '/security', '/flags', '/notifications', '/texts'] as $path) {
        $page = measure(static fn () => settingsPage($user, $path)->assertOk(), 20);
        reportBudget('page '.$path, 500.0, $page);
        assertBudget('page '.$path, $page, 500.0);
    }
    $texts = app(TextManager::class);
    $search = measure(static fn () => $texts->page('am', ['state' => 'all', 'namespace' => null, 'class' => null, 'q' => 'customer']), 40);
    reportBudget('search all texts', 100.0, $search);
    assertBudget('search all texts', $search, 100.0);
});

it('NFR-01: a look is drawn and checked, every email in every language, well inside its minute', function (): void {
    brandScene();
    $payload = ['company_name' => 'Selam Bet'] + app(ThemeStore::class)->live()['payload'];
    $checks = measure(static fn () => app(LookChecks::class)->of($payload), 10);
    reportBudget('all checks of a look', 2000.0, $checks);
    assertBudget('all checks of a look', $checks, 2000.0);
});

it('EC-06: ten thousand pieces of work wait while a module is off, and every one is handed out once, oldest first', function (): void {
    [$tenant, $user] = settingsScene();
    $switches = app(ModuleSwitches::class);
    $switches->flip('kb.enabled', false, $user->identifier(), confirmed: ['ai_chatbot.enabled', 'ai_copilot.enabled']);
    $events = [];
    foreach (range(1, 20) as $part) {
        $rows = [];
        foreach (range(1, 500) as $n) {
            $events[] = $event = (string) Str::uuid7();
            $rows[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'feature_key' => 'kb.enabled', 'work_class' => KbSearchIndexer::class, 'event_id' => $event];
        }
        DB::table('parked_module_work')->insert($rows);
    }
    $board = measure(static fn () => app(ParkedWork::class)->counts(), 20);
    reportBudget('count of what waits, on the card', 50.0, $board);
    assertBudget('count of what waits, on the card', $board, 50.0);

    Queue::fake();
    $switches->flip('kb.enabled', true, $user->identifier(), confirmed: ['ai_chatbot.enabled', 'ai_copilot.enabled']);
    $started = hrtime(true);
    for ($round = 0; $round < 60 && app(ParkedWork::class)->anyWaiting('kb.enabled'); $round++) {
        (new ReleaseParkedWork('kb.enabled'))->handle(app(ParkedWork::class), $switches);
    }
    fwrite(STDERR, sprintf("  [dev-hardware-indicative] 10,000 pieces handed out in %.1f s\n", (hrtime(true) - $started) / 1e9));
    $order = Queue::pushed(KbSearchIndexer::class)->map(static fn (KbSearchIndexer $job): string => $job->eventId)->all();
    expect($order)->toBe($events)->and(app(ParkedWork::class)->counts())->toBe([]);
});
