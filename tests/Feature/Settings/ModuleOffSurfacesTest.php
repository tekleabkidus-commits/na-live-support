<?php

declare(strict_types=1);

use App\Domain\Inbox\Views\SystemViewRail;
use App\Domain\Modules\ModuleCatalog;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Routing\Pipeline\BoostMatcher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-12 and the test plan's "off-behaviour matrix": what each module takes away while it is
| off. The doors are swept from the route list, so a door somebody adds next month is in the test.
*/

/** @return list<string> the modules, taken off with everything that needs them */
function modulesOff(User $by, string ...$modules): void
{
    foreach ($modules as $module) {
        app(ModuleSwitches::class)->flip($module, false, $by->identifier(), null, app(ModuleCatalog::class)->dependents($module), 'CLOSE ALL');
    }
}

it('every company door of a module that is off answers feature_disabled and names the module', function (string $module): void {
    $catalog = app(ModuleCatalog::class);
    [, $user] = settingsScene();
    modulesOff($user, $module);
    $asked = 0;
    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();
        // Without its patterns a module has no doors of its own (Voice), and a visitor's door needs a visitor (next test).
        if (! in_array($module, $catalog->modulesOfRoute($name), true) || ! in_array('auth:staff', $route->gatherMiddleware(), true)) {
            continue;
        }
        $uri = preg_replace('/\{[^}]+\}/', '01900000-0000-7000-8000-000000000000', $route->uri());
        $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
        $answer = test()->actingAs($user, 'staff')->json($method, "https://localhost/{$uri}");
        bindTenant($GLOBALS['__settings_tenant']);
        expect([$name, $answer->status(), $answer->json('feature')])->toBe([$name, 403, $module]);
        $asked++;
    }
    expect($asked)->toBeGreaterThan(0);
})->with(['sms.enabled', 'telegram.enabled', 'livechat.enabled', 'ai_chatbot.enabled', 'ai_copilot.enabled', 'kb.enabled', 'uploads.enabled', 'translation.enabled', 'surveys.enabled', 'sla.enabled', 'automation.enabled']);

it('the inbox shows nothing of Copilot, SLA and Translation while they are off, whatever the person may do', function (): void {
    [, $user] = settingsScene(['inbox.view', 'tickets.view', 'ai.copilot.use', 'ai.copilot.insert_draft', 'features.toggle']);
    $page = static function () use ($user): array {
        $props = test()->actingAs($user, 'staff')->get('https://localhost/inbox')->assertOk()->viewData('page')['props'];
        bindTenant($GLOBALS['__settings_tenant']);

        return [$props['can']['ai_copilot_use'], $props['can']['ai_copilot_insert'], $props['features']['sla'], $props['features']['translation'], in_array('sla_at_risk', array_column($props['views'], 'key'), true)];
    };
    expect($page())->toBe([true, true, true, true, true]);
    modulesOff($user, 'ai_copilot.enabled', 'sla.enabled', 'translation.enabled');
    expect($page())->toBe([false, false, false, false, false])
        ->and(array_column(app(SystemViewRail::class)->forViewer($user), 'key'))->toContain('my_open');
});

it('Copilot goes on without its translate button when only Translation is off', function (): void {
    [, $user] = settingsScene(['ai.copilot.use']);
    modulesOff($user, 'translation.enabled');
    $ask = static fn (string $action) => test()->actingAs($user, 'staff')->postJson("https://localhost/inbox/ai/copilot/01900000-0000-7000-8000-000000000000/actions/{$action}", ['text' => 'Hello']);
    expect($ask('translate')->assertStatus(403)->json('feature'))->toBe('translation.enabled')
        ->and($ask('improve')->status())->toBe(404); // past the switch: there is no such conversation
});

it('the website chat loses its help tab and its paper clip, and keeps the conversation', function (): void {
    [$tenant, , $key] = widgetFixture();
    bindTenant($tenant);
    $user = ticketActor(['features.toggle'], 'Switcher');
    bindTenant($tenant);
    $config = static function () use ($key): array {
        resetWidgetClient();
        $session = widgetSession($key);

        return widgetClient($key, $session->json('token'), visitorCookieFrom($session))->getJson('/api/widget/v1/config')->assertOk()->json();
    };
    $before = $config();
    expect($before['config']['content']['tabs']['help'])->toBeTrue()->and($before['config']['behavior']['file_upload'])->toBeTrue();

    bindTenant($tenant);
    modulesOff($user, 'uploads.enabled', 'kb.enabled');
    $after = $config();
    expect($after['config']['content']['tabs'])->toEqual(['home' => true, 'help' => false])->and($after['config']['behavior']['file_upload'])->toBeFalse()->and($after['capabilities']['voice'])->toBeFalse();
});

it('with SLA off a mark from before gives a ticket no head start in the queue', function (): void {
    [$tenant, $ticket, $instance] = timerScene(60);
    DB::table('sla_instance_stages')->where('instance_id', $instance->id)->where('stage', 'first_response')->update(['warned' => true]);
    $row = (array) DB::table('tickets')->where('id', $ticket->identifier())->first();
    expect(app(BoostMatcher::class)->matches($row))->toContain('sla_at_risk');
    modulesOff(ticketActor(['features.toggle'], 'Switcher'), 'sla.enabled');
    expect(app(BoostMatcher::class)->matches($row))->not->toContain('sla_at_risk');
});
