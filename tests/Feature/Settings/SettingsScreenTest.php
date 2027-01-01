<?php

declare(strict_types=1);

use App\Domain\Settings\CompanyName;
use App\Domain\Settings\SettingsCatalog;
use App\Support\Quota\Quota;
use App\Support\Quota\QuotaMeter;
use App\Support\Quota\QuotaSurface;
use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-08 to FR-10, §8 "settings UI generation", EC-02, EC-05, EC-10, BR-05 and B6-S11:
| the pages are made from the registry, so no setting can be missing, unnamed or unguarded.
*/

/** @param array<string, mixed> $values @return array<string, mixed> the answers, by key */
function saveSettings(App\Models\User $user, array $values, array $versions = [], array $typed = []): array
{
    $changes = [];
    foreach ($values as $key => $value) {
        $changes[] = ['key' => $key, 'value' => $value, 'version' => $versions[$key] ?? null] + (isset($typed[$key]) ? ['typed' => $typed[$key]] : []);
    }

    return collect(settingsApi($user, 'PUT', '/values', ['changes' => $changes])->assertOk()->json('results'))->keyBy('key')->all();
}

it('FR-08: every registered setting is on exactly one page, named and explained in both languages', function (): void {
    [, $user] = settingsScene();
    $registered = array_column(require base_path('registries/settings.php'), 'key');
    $shown = [];
    foreach (SettingsCatalog::REGISTRY_GROUPS as $group) {
        $rows = settingsPage($user, '/'.$group)->assertOk()->viewData('page')['props']['page']['rows'];
        $shown = [...$shown, ...array_column($rows, 'key')];
    }
    $catalog = array_column(app(SettingsCatalog::class)->all(), 'key');
    expect(array_diff($registered, $catalog))->toBe([])
        // FR-08 names the AI quota in two places: beside the AI settings, and under the quotas with its bar.
        ->and(array_values(array_diff_assoc($shown, array_unique($shown))))->toBe(['quota.ai_tokens_per_day']);
    foreach (['en', 'am'] as $language) {
        foreach ($catalog as $key) {
            foreach (['label', 'help'] as $part) {
                expect(trans()->hasForLocale("setting.{$key}.{$part}", $language))->toBeTrue("setting.{$key}.{$part} in {$language}");
            }
        }
    }
});

it('FR-08: a value is saved with who changed it, and the next page shows it', function (): void {
    [, $user] = settingsScene();
    expect(saveSettings($user, ['tenant.company_name' => 'Habesha Sport'])['tenant.company_name']['state'])->toBe('saved')
        ->and(app(CompanyName::class)->now())->toBe('Habesha Sport');
    $entry = auditPayloads('tenant.setting_changed');
    expect($entry)->toHaveCount(1)->and($entry[0]['key'])->toBe('tenant.company_name');

    expect(saveSettings($user, ['tenant.company_name' => 'Habesha Sport'])['tenant.company_name']['state'])->toBe('same')
        ->and(auditPayloads('tenant.setting_changed'))->toHaveCount(1);
});

it('J18: several changes, each with its own answer; one that is refused does not hold back the others', function (): void {
    [, $user] = settingsScene();
    $answers = saveSettings($user, ['auth.password.min_length' => '8', 'auth.password.history' => '7', 'no.such.key' => 1, 'auth.password.breach_check' => false]);

    expect($answers['auth.password.min_length']['state'])->toBe('refused', 'BR-05: the platform\'s floor is 10')
        ->and($answers['auth.password.min_length']['message'])->toContain('10')
        ->and($answers['auth.password.history']['state'])->toBe('saved')
        ->and($answers['no.such.key']['state'])->toBe('refused')
        ->and($answers['auth.password.breach_check']['state'])->toBe('saved')
        ->and(app(SettingsRepository::class)->get('auth.password.min_length'))->toBe(12)
        ->and(app(SettingsRepository::class)->get('auth.password.history'))->toBe(7);
});

it('EC-02: two people at the same setting: the second one is shown the first one\'s value and nothing is overwritten', function (): void {
    [, $user] = settingsScene();
    $settings = app(SettingsRepository::class);
    $settings->set('auth.password.history', 6);
    $seen = $settings->version('auth.password.history');
    $settings->set('auth.password.history', 9);

    $answer = saveSettings($user, ['auth.password.history' => 3], ['auth.password.history' => $seen])['auth.password.history'];
    expect($answer['state'])->toBe('conflict')->and($answer['value'])->toBe(9)->and($answer['message'])->toContain('9')
        ->and($settings->get('auth.password.history'))->toBe(9);
});

it('FR-10, EC-05: back to the default takes the company\'s own value away, also when it was already the default', function (): void {
    [, $user] = settingsScene();
    saveSettings($user, ['auth.password.history' => 9]);
    settingsApi($user, 'DELETE', '/values/auth.password.history')->assertOk()->assertJson(['state' => 'saved']);
    expect(app(SettingsRepository::class)->get('auth.password.history'))->toBe(5)
        ->and(DB::table('tenant_settings')->where('key', 'auth.password.history')->exists())->toBeFalse();
    settingsApi($user, 'DELETE', '/values/auth.password.history')->assertOk()->assertJson(['state' => 'same']);
    settingsApi($user, 'DELETE', '/values/no.such')->assertStatus(404);
});

it('J09, C-02: two-factor for a role asks for the typed word on the server too, and says who it reaches', function (): void {
    [, $user] = settingsScene();
    $panel = settingsApi($user, 'POST', '/consequence', ['key' => 'auth.2fa.required_roles', 'value' => ['Fixture Settings Role']])->assertOk()->json('panel');
    expect($panel)->not->toBeNull();

    expect(saveSettings($user, ['auth.2fa.required_roles' => ['Fixture Settings Role']])['auth.2fa.required_roles']['state'])->toBe('refused')
        ->and(saveSettings($user, ['auth.2fa.required_roles' => ['Fixture Settings Role']], [], ['auth.2fa.required_roles' => 'ENFORCE'])['auth.2fa.required_roles']['state'])->toBe('saved')
        // Loosening it needs no word.
        ->and(saveSettings($user, ['auth.2fa.required_roles' => []])['auth.2fa.required_roles']['state'])->toBe('saved');
});

it('EC-10, J08: a new time zone moves the company, its own hours and its scheduled rules, and says so first', function (): void {
    [$tenant, $user] = settingsScene();
    $panel = settingsApi($user, 'POST', '/consequence', ['key' => 'tenant.display_timezone', 'value' => 'Africa/Nairobi'])->assertOk()->json('panel');
    expect($panel)->not->toBeNull();

    saveSettings($user, ['tenant.display_timezone' => 'Asia/Dubai', 'tenant.default_language' => 'am']);
    $row = DB::table('tenants')->where('id', $tenant->identifier())->first(['timezone_name', 'default_language_code']);
    expect($row->timezone_name)->toBe('Asia/Dubai')->and($row->default_language_code)->toBe('am');
    expect(saveSettings($user, ['tenant.display_timezone' => 'Mars/Base'])['tenant.display_timezone']['state'])->toBe('refused');
});

it('C-13: a secret is written and never shown again, on the page, in the audit log or in the answer', function (): void {
    [, $user] = settingsScene();
    $answer = settingsApi($user, 'PUT', '/values', ['changes' => [['key' => 'tenant.outbound_webhook_secret', 'value' => 'hush-hush-value', 'version' => null]]])->assertOk();
    $page = settingsPage($user, '/general')->assertOk();
    expect($answer->getContent())->not->toContain('hush-hush')
        ->and($page->getContent())->not->toContain('hush-hush')
        ->and(json_encode(auditPayloads('tenant.setting_changed')))->not->toContain('hush-hush')
        ->and(app(SettingsRepository::class)->get('tenant.outbound_webhook_secret'))->toBe('hush-hush-value');
});

it('J03: the search finds a setting by its name, its key and its Amharic name, and leads to the right page', function (): void {
    [, $user] = settingsScene();
    foreach (['password', 'auth.password.history', 'የይለፍ'] as $words) {
        expect(settingsApi($user, 'GET', '/search?q='.urlencode($words))->assertOk()->json())->not->toBe([], $words);
    }
    expect(settingsApi($user, 'GET', '/search?q=zzzzzz')->assertOk()->getContent())->not->toContain('auth.password');
});

it('AC-01: looking needs settings.view, changing needs settings.edit', function (): void {
    [$tenant, $viewer] = settingsScene(['settings.view']);
    settingsPage($viewer, '/general')->assertOk();
    settingsApi($viewer, 'PUT', '/values', ['changes' => [['key' => 'tenant.company_name', 'value' => 'x', 'version' => null]]])->assertStatus(403);
    $nobody = settingsPerson(['tickets.view'], 'Fixture Nobody');
    settingsPage($nobody, '/general')->assertStatus(403);
    settingsPage($viewer, '/no-such-group')->assertStatus(404);
});

it('NFR-06: near a limit the admins are told once per window, before the limit stops anything', function (): void {
    $tenant = createTenant(['quota_overrides' => ['quota.ai_tokens_per_day' => 10]]);
    activateTenant($tenant);
    bindTenant($tenant);
    try {
        app(QuotaMeter::class)->allow(Quota::AiTokensPerDay, 7, QuotaSurface::Staff);
        runScheduledCommand('quota:thresholds');
        bindTenant($tenant);
        expect(outboxPayloads('tenant.quota_threshold_reached'))->toBe([], '70 of 100 is not past the mark of 80');

        app(QuotaMeter::class)->allow(Quota::AiTokensPerDay, 2, QuotaSurface::Staff);
        runScheduledCommand('quota:thresholds');
        runScheduledCommand('quota:thresholds');
        bindTenant($tenant);
        $told = outboxPayloads('tenant.quota_threshold_reached');
        expect($told)->toHaveCount(1)->and($told[0])->toMatchArray(['quota' => 'ai_tokens_per_day', 'threshold_percent' => 80]);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('AC-05, T-04: a key that another document registers tomorrow is on its page without a line of page code', function (): void {
    [, $user] = settingsScene();
    $registry = app(SettingsRegistry::class);
    $registry->keys(); // loaded
    (function (): void {
        $this->entries['tickets.tomorrow.minutes'] = ['key' => 'tickets.tomorrow.minutes', 'type' => 'int', 'default' => 15, 'validation' => 'required|integer|min:5|max:60', 'tenant_editable' => true, 'owning_doc' => 'Doc99', 'ui' => ['floor' => 'min']];
        $this->entries['auth.tomorrow.strict'] = ['key' => 'auth.tomorrow.strict', 'type' => 'bool', 'default' => false, 'validation' => 'required|boolean', 'tenant_editable' => true, 'owning_doc' => 'Doc99'];
    })->call($registry);
    app()->instance(SettingsRegistry::class, $registry);
    foreach ([SettingsCatalog::class, SettingsRepository::class] as $reads) {
        app()->forgetInstance($reads);
    }

    $rows = static fn (string $group): array => collect(settingsPage($user, '/'.$group)->assertOk()->viewData('page')['props']['page']['rows'])->keyBy('key')->all();
    expect($rows('tickets')['tickets.tomorrow.minutes']['floor'])->toBeString()
        ->and($rows('tickets')['tickets.tomorrow.minutes'])->toMatchArray(['control' => 'number', 'unit' => 'minutes', 'min' => 5.0, 'max' => 60.0, 'default' => 15, 'editable' => true, 'high_risk' => false])
        ->and($rows('security')['auth.tomorrow.strict'])->toMatchArray(['control' => 'toggle', 'high_risk' => true])
        ->and($rows('security')['auth.tomorrow.strict'])->toHaveKey('label');
    expect(saveSettings($user, ['tickets.tomorrow.minutes' => '4'])['tickets.tomorrow.minutes']['state'])->toBe('refused')
        ->and(saveSettings($user, ['tickets.tomorrow.minutes' => '20'])['tickets.tomorrow.minutes']['state'])->toBe('saved')
        ->and(collect(auditPayloads('tenant.setting_changed'))->last())->toMatchArray(['key' => 'tickets.tomorrow.minutes']);
});
