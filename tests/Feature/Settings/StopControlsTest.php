<?php

declare(strict_types=1);

use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\StopControls;
use App\Support\Settings\SettingsRepository;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 §8 "incident mode", AC-10, Doc 12 R-04 and B6-S16: everything that can be stopped on
| one page, each control with its own right and its own record.
*/

it('B6-S16: one page holds the AI, the rules, the sending and the channels, and counts what is stopped', function (): void {
    [, $user] = settingsScene(['settings.view', 'settings.edit', 'features.toggle', 'ai.killswitch']);

    $page = settingsPage($user, '/stops')->assertOk()->viewData('page')['props']['page'];
    expect(array_column($page['controls'], 'id'))->toBe(['chatbot', 'copilot', 'rules', 'sends'])
        ->and(array_column($page['channels'], 'key'))->toBe(['telegram.enabled', 'livechat.enabled', 'sms.enabled'])
        ->and($page['stopped'])->toBe(0);

    settingsApi($user, 'POST', '/stops/ai/chatbot', ['stopped' => true, 'reason' => 'Wrong answers about bonuses'])->assertOk();
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => true, 'reason' => 'Wrong text went out'])->assertOk();
    settingsApi($user, 'POST', '/flags/automation.rules_pause', ['on' => true, 'reason' => 'Loop'])->assertOk();

    expect(app(StopControls::class)->active())->toBe(3)
        ->and(app(ModuleGate::class)->sendsHeld())->toBeTrue()
        ->and(auditPayloads('messaging.hold_all.changed'))->toBe([['held' => true, 'reason' => 'Wrong text went out']])
        ->and(auditPayloads('ai.killswitch.changed'))->toHaveCount(1);
    $page = settingsPage($user, '/stops')->viewData('page')['props']['page'];
    expect($page['stopped'])->toBe(3)->and($page['log'])->toHaveCount(3)
        ->and(implode(' ', array_column($page['log'], 'why')))->toContain('Loop')->toContain('Wrong text went out');
});

it('a press on something already stopped writes nothing twice', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => true])->assertOk();
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => true])->assertOk();
    expect(auditPayloads('messaging.hold_all.changed'))->toHaveCount(1);
});

it('each control asks for its own right: who may toggle a module may not stop the AI or the sending with it', function (): void {
    [, $user] = settingsScene(['settings.view', 'features.toggle']);
    settingsApi($user, 'POST', '/stops/ai/chatbot', ['stopped' => true])->assertStatus(403);
    settingsApi($user, 'POST', '/stops/sends', ['stopped' => true])->assertStatus(403);
    $controls = settingsPage($user, '/stops')->assertOk()->viewData('page')['props']['page']['controls'];
    expect(array_column($controls, 'may', 'id'))->toBe(['chatbot' => false, 'copilot' => false, 'rules' => true, 'sends' => false]);
});

it('the hold of the SMS module alone (Doc 14) stays a switch of its own', function (): void {
    settingsScene();
    app(SettingsRepository::class)->set('sms.hold_all_sends', true);
    expect(app(ModuleGate::class)->sendsHeld())->toBeFalse();
});

it('B6-S16: every other module has its switch there too, and any one of the three rights opens the page', function (): void {
    [, $user] = settingsScene(['features.toggle']);
    $page = settingsPage($user, '/stops')->assertOk()->viewData('page')['props']['page'];
    $catalog = app(App\Domain\Modules\ModuleCatalog::class);
    expect(array_column($page['modules'], 'key'))->toBe(array_values(array_diff($catalog->modules(), array_column($page['channels'], 'key'))))->not->toBe([])
        ->and(array_unique(array_column($page['modules'], 'may')))->toBe([true]);

    foreach (['ai.killswitch', 'settings.edit'] as $i => $right) {
        $page = settingsPage(settingsPerson([$right], 'Stop Role '.$i), '/stops')->assertOk()->viewData('page')['props']['page'];
        expect(array_unique(array_column($page['modules'], 'may')))->toBe([false], $right);
    }
    settingsPage(settingsPerson(['tickets.view'], 'Agent Role'), '/stops')->assertForbidden();
});
