<?php

declare(strict_types=1);

use App\Domain\Modules\ModuleCatalog;
use App\Domain\Modules\ModuleGate;
use App\Jobs\Modules\ReleaseParkedWork;
use App\Support\Flags\TenantFlagStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 §4.4, FR-11, FR-12, BR-04, BR-07, §8, US-02, AC-02, AC-03 and B6-S13: thirteen modules,
| on unless somebody turned one off; a module that others need takes them with it, by name.
*/

const MODULES_OF_DOC_16 = [
    'telegram.enabled', 'livechat.enabled', 'sms.enabled', 'ai_chatbot.enabled', 'ai_copilot.enabled', 'kb.enabled', 'voice.enabled',
    'uploads.enabled', 'translation.enabled', 'reports.enabled', 'surveys.enabled', 'sla.enabled', 'automation.enabled',
];

it('FR-11: knows the thirteen modules, all on for a new company, each with who needs it', function (): void {
    [, $user] = settingsScene();

    $board = settingsPage($user, '/flags')->assertOk()->viewData('page')['props']['board'];
    expect(array_column($board['modules'], 'key'))->toEqualCanonicalizing(MODULES_OF_DOC_16)
        ->and(array_filter($board['modules'], static fn (array $m): bool => ! $m['on']))->toBe([])
        ->and(app(ModuleCatalog::class)->dependents('kb.enabled'))->toEqualCanonicalizing(['ai_chatbot.enabled', 'ai_copilot.enabled']);
    foreach ($board['modules'] as $module) {
        expect($module['name'])->not->toBe('')->and($module['clauses'])->not->toBe([], $module['key'].' says what happens when it is off')
            ->and($module['kept'])->not->toBe('');
    }
});

it('AC-03, §8: a module goes off with a reason, one audit entry and one event, and the same press again changes nothing', function (): void {
    [$tenant, $user] = settingsScene();

    settingsApi($user, 'POST', '/flags/surveys.enabled', ['on' => false, 'reason' => 'Questions are being rewritten'])->assertOk()->assertJson(['on' => false, 'moved' => ['surveys.enabled']]);
    expect(app(ModuleGate::class)->on('surveys.enabled'))->toBeFalse()
        ->and(auditPayloads('features.toggled'))->toBe([['key' => 'surveys.enabled', 'reason' => 'Questions are being rewritten', 'new_value' => false, 'old_value' => true, 'cascade_from' => null]])
        ->and(waitingEvents('features.toggled'))->toHaveCount(1)
        ->and(waitingEvents('features.toggled')[0])->toMatchArray(['tenant_id' => $tenant->identifier(), 'feature_key' => 'surveys.enabled', 'is_on' => false]);

    settingsApi($user, 'POST', '/flags/surveys.enabled', ['on' => false])->assertOk()->assertJson(['moved' => []]);
    expect(auditPayloads('features.toggled'))->toHaveCount(1);
});

it('FR-11, US-02: turning the knowledge base off names Chatbot and Copilot first, takes them along, and brings back only those', function (): void {
    [, $user] = settingsScene();

    $asked = settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => false])->assertStatus(409);
    expect($asked->json('refusal_code'))->toBe('confirm_list')
        ->and(app(ModuleGate::class)->on('kb.enabled'))->toBeTrue('nothing moved before the list was agreed');

    settingsApi($user, 'POST', '/flags/ai_copilot.enabled', ['on' => false])->assertOk();
    settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => false, 'confirmed' => ['ai_chatbot.enabled']])->assertOk()
        ->assertJson(['moved' => ['kb.enabled', 'ai_chatbot.enabled']]);
    $cascade = collect(auditPayloads('features.toggled'))->firstWhere('key', 'ai_chatbot.enabled');
    expect($cascade['cascade_from'])->toBe('kb.enabled');

    // Copilot was off before: it is not brought back by the knowledge base (BR-07, L05).
    settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => true, 'confirmed' => ['ai_chatbot.enabled']])->assertOk();
    $gate = app(ModuleGate::class);
    expect($gate->on('kb.enabled'))->toBeTrue()->and($gate->on('ai_chatbot.enabled'))->toBeTrue()->and($gate->on('ai_copilot.enabled'))->toBeFalse();
});

it('L05: turning Copilot on while the knowledge base is off needs the knowledge base, said and agreed', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => false, 'confirmed' => ['ai_chatbot.enabled', 'ai_copilot.enabled']])->assertOk();

    settingsApi($user, 'POST', '/flags/ai_copilot.enabled', ['on' => true])->assertStatus(409)->assertJson(['refusal_code' => 'confirm_list']);
    settingsApi($user, 'POST', '/flags/ai_copilot.enabled', ['on' => true, 'confirmed' => ['kb.enabled']])->assertOk();
    expect(app(ModuleGate::class)->on('kb.enabled'))->toBeTrue()->and(app(ModuleGate::class)->on('ai_chatbot.enabled'))->toBeFalse();
});

it('L06: the last way in for customers asks for a typed word', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'POST', '/flags/livechat.enabled', ['on' => false])->assertOk();

    settingsApi($user, 'POST', '/flags/telegram.enabled', ['on' => false])->assertStatus(409)->assertJson(['refusal_code' => 'confirm_last_channel']);
    settingsApi($user, 'POST', '/flags/telegram.enabled', ['on' => false, 'typed' => 'CLOSE ALL'])->assertOk();
    expect(app(ModuleGate::class)->on('telegram.enabled'))->toBeFalse();
});

it('AC-07, C-10: the switches belong to one company, need their own right, and unknown names are not found', function (): void {
    [$tenant, $user] = settingsScene();
    settingsApi($user, 'POST', '/flags/sla.enabled', ['on' => false])->assertOk();
    settingsApi($user, 'POST', '/flags/no.such', ['on' => false])->assertStatus(404);

    $viewer = settingsPerson(['settings.view'], 'Fixture Viewer');
    settingsApi($viewer, 'POST', '/flags/sla.enabled', ['on' => true])->assertStatus(403);
    settingsPage($viewer, '/flags')->assertOk();

    createTenant();
    expect(app(ModuleGate::class)->on('sla.enabled'))->toBeTrue('the other company never touched it');
    bindTenant($tenant);
    expect(app(ModuleGate::class)->on('sla.enabled'))->toBeFalse();
});

it('BR-04: a door of a module that is off answers with the module\'s name, not with an error, and its row leaves the menu', function (): void {
    [, $user] = settingsScene(['settings.view', 'features.toggle', 'kb.view', 'kb.categories.view']);
    settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => false, 'confirmed' => ['ai_chatbot.enabled', 'ai_copilot.enabled']])->assertOk();

    $page = test()->actingAs($user, 'staff')->get('https://localhost/admin/kb');
    expect($page->viewData('page')['component'])->toBe('Admin/Settings/ModuleOff')
        ->and($page->viewData('page')['props']['backoffice_nav']['off'])->toContain('kb');
});

it('EC-06: work that waited is handed out when the module is on again, by one release job', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'POST', '/flags/sla.enabled', ['on' => false])->assertOk();
    Queue::fake();
    settingsApi($user, 'POST', '/flags/sla.enabled', ['on' => true])->assertOk();
    Queue::assertPushed(ReleaseParkedWork::class, 1);
});

it('FS-03: while the table of the switches is away every module keeps its state, and switching says honestly that it cannot', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'POST', '/flags/sla.enabled', ['on' => false])->assertOk();
    $gate = app(ModuleGate::class);
    expect($gate->on('sla.enabled'))->toBeFalse();

    app(TenantFlagStore::class)->forget();
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (str_contains($query, '"tenant_feature_flags"')) {
            throw new RuntimeException('the table is away');
        }
    });
    expect($gate->on('sla.enabled'))->toBeFalse('off stays off')->and($gate->on('kb.enabled'))->toBeTrue('on stays on');
    $page = settingsPage($user, '/flags')->assertOk()->viewData('page')['props']['board'];
    expect($page['store_away'])->toBeString()->and($page['modules'])->toHaveCount(13);
    $answer = settingsApi($user, 'POST', '/flags/kb.enabled', ['on' => false, 'confirmed' => ['ai_chatbot.enabled', 'ai_copilot.enabled']]);
    expect($answer->status())->toBe(503)->and($answer->json('detail'))->not->toContain('tenant_feature_flags')->and($gate->on('kb.enabled'))->toBeTrue()
        ->and(settingsApi($user, 'POST', '/flags/sla.enabled', ['on' => true])->status())->toBe(503);
    // Somebody at two in the morning still reaches the stops that do not need the switches.
    expect(settingsPage($user, '/stops')->assertOk()->viewData('page')['props']['page']['controls'])->toHaveCount(4);
});

it('T-06: whoever waits while somebody else flips looks again, and is refused when the list has changed', function (): void {
    [, $user] = settingsScene();
    $switches = app(App\Domain\Modules\ModuleSwitches::class);
    $switches->flip('ai_copilot.enabled', false, $user->identifier());
    $switches->flip('ai_chatbot.enabled', false, $user->identifier());
    $once = false;
    DB::connection()->beforeExecuting(static function (string $sql) use (&$once, $switches, $user): void {
        if (! $once && str_contains($sql, 'pg_advisory_xact_lock')) {
            $once = true; // the other person was first at the lock
            $switches->flip('ai_chatbot.enabled', true, $user->identifier());
        }
    });
    expect(static fn () => $switches->flip('kb.enabled', false, $user->identifier()))->toThrow(App\Domain\Modules\SwitchRefused::class);
    $gate = app(ModuleGate::class);
    expect([$once, $gate->on('kb.enabled'), $gate->on('ai_chatbot.enabled')])->toBe([true, true, true]);
});
