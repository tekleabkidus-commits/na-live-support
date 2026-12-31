<?php

declare(strict_types=1);

use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 BR-05, Doc 03 FR-14 and B6-S11 J10: with four eyes on, a change that matters waits for a
| second person, is made in the name of the first, and can be taken back.
*/

/** @return array{0: App\Models\User, 1: App\Models\User} */
function fourEyesScene(): array
{
    [, $first] = settingsScene(['settings.view', 'settings.edit', 'admin.roles.manage']);
    $second = settingsPerson(['settings.view', 'settings.edit', 'admin.roles.manage'], 'Fixture Second Pair');
    app(SettingsRepository::class)->set('rbac.four_eyes', true);

    return [$first, $second];
}

function askForHistory(App\Models\User $by, int $value = 8): string
{
    settingsApi($by, 'PUT', '/values', ['changes' => [['key' => 'auth.password.history', 'value' => $value, 'version' => null]]])
        ->assertOk()->assertJsonPath('results.0.state', 'waiting');

    return (string) DB::table('pending_changes')->where('state', 'waiting')->orderByDesc('id')->value('id');
}

it('a high-risk change waits; the person who asked cannot agree to it; the second can, and then it is made', function (): void {
    [$first, $second] = fourEyesScene();
    $id = askForHistory($first);
    expect(app(SettingsRepository::class)->get('auth.password.history'))->toBe(5);

    settingsApi($first, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertStatus(409)->assertJson(['refusal_code' => 'self']);
    $waiting = settingsPage($second, '/security')->viewData('page')['props']['pending'];
    expect($waiting)->toHaveCount(1)->and($waiting[0]['may'])->toBeTrue()->and($waiting[0]['text'])->toContain('8');
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertOk();

    expect(app(SettingsRepository::class)->get('auth.password.history'))->toBe(8)
        ->and(auditPayloads('change.decided'))->toBe([['action' => 'setting.change', 'decision' => 'approved']])
        ->and(DB::table('audit_log')->where('action_key', 'tenant.setting_changed')->orderByDesc('id')->value('actor_id'))->toBe($first->identifier());
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertStatus(409)->assertJson(['refusal_code' => 'gone']);
});

it('the second person can say no and the first can take it back; neither changes the value', function (): void {
    [$first, $second] = fourEyesScene();
    settingsApi($second, 'POST', '/changes/'.askForHistory($first), ['decision' => 'rejected'])->assertOk();
    $id = askForHistory($first, 9);
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'withdrawn'])->assertStatus(409);
    settingsApi($first, 'POST', "/changes/{$id}", ['decision' => 'withdrawn'])->assertOk();
    expect(app(SettingsRepository::class)->get('auth.password.history'))->toBe(5)
        ->and(DB::table('pending_changes')->orderBy('id')->pluck('state')->all())->toBe(['rejected', 'withdrawn']);
});

it('an ordinary setting does not wait, and a refused value is refused at once and never asked about', function (): void {
    [$first] = fourEyesScene();
    settingsApi($first, 'PUT', '/values', ['changes' => [['key' => 'tenant.company_name', 'value' => 'Habesha Sport', 'version' => null]]])->assertJsonPath('results.0.state', 'saved');
    settingsApi($first, 'PUT', '/values', ['changes' => [['key' => 'auth.password.history', 'value' => 9999, 'version' => null]]])->assertJsonPath('results.0.state', 'refused');
    expect(DB::table('pending_changes')->count())->toBe(0);
});

it('C-10: another company\'s waiting change does not exist here', function (): void {
    [$first] = fourEyesScene();
    $id = askForHistory($first);
    [, $stranger] = settingsScene(['settings.view', 'settings.edit']);
    settingsApi($stranger, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertStatus(409)->assertJson(['refusal_code' => 'gone']);
});
