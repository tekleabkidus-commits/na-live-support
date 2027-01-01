<?php

declare(strict_types=1);

use App\Models\Role;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/* Doc 16 FR-08 "Security": IP allowlists; Doc 02 SEC-05 holds them at the sign-in (IpAllowlistTest). */

const PLACES_RIGHTS = ['settings.view', 'settings.edit', 'admin.roles.manage'];

function places(App\Models\User $user): array
{
    return collect(settingsPage($user, '/security')->assertOk()->viewData('page')['props']['places']['roles'])->keyBy('name')->all();
}

it('gives a role its addresses, with a version, a record, and a word about what is no address', function (): void {
    [, $admin] = settingsScene(PLACES_RIGHTS);
    $agent = settingsPerson(['tickets.view'], 'Agent Role');
    $role = places($admin)['Agent Role'];
    expect($role['places'])->toBe([])->and($role['people'])->toBe(1);

    $save = static fn (array $places, int $version) => settingsApi($admin, 'PUT', '/roles/'.$role['id'].'/places', ['places' => $places, 'version' => $version]);
    expect($save(['the office'], $role['version'])->assertStatus(409)->json('refusal_code'))->toBe('place_wrong')
        ->and($save(['196.188.0.0/0'], $role['version'])->json('refusal_code'))->toBe('place_wrong')
        ->and($save([' 196.188.1.7 ', '', '196.188.1.7', '2a01:db8::/32'], $role['version'])->assertOk()->json('state'))->toBe('saved')
        ->and($save(['10.0.0.1'], $role['version'])->json('refusal_code'))->toBe('place_changed', 'somebody was faster');
    expect(places($admin)['Agent Role']['places'])->toBe(['196.188.1.7', '2a01:db8::/32'])
        ->and(collect(auditPayloads('rbac.role.updated'))->last())->toBe(['new' => ['ip_allowlist' => ['196.188.1.7', '2a01:db8::/32']], 'old' => ['ip_allowlist' => null]]);

    $now = places($admin)['Agent Role']['version'];
    expect($save([], $now)->json('state'))->toBe('saved')->and(Role::query()->find($role['id'])?->ip_allowlist)->toBeNull('empty is everywhere, never nowhere');
    settingsApi($agent, 'PUT', '/roles/'.$role['id'].'/places', ['places' => [], 'version' => 1])->assertStatus(403);
});

it('nobody shuts themselves out', function (): void {
    [, $admin] = settingsScene(PLACES_RIGHTS);
    $own = places($admin)['Fixture Settings Role'];
    $save = static fn (array $places) => settingsApi($admin, 'PUT', '/roles/'.$own['id'].'/places', ['places' => $places, 'version' => $own['version']]);
    expect($save(['203.0.113.9'])->assertStatus(409)->json('refusal_code'))->toBe('place_own')->and($save(['127.0.0.0/8'])->assertOk()->json('state'))->toBe('saved');
});

it('waits for a second person when the company wants two; another company\'s role does not exist', function (): void {
    [$tenant, $admin] = settingsScene(PLACES_RIGHTS);
    $second = settingsPerson(['settings.view', 'settings.edit', 'admin.roles.manage'], 'Second Admin');
    settingsPerson(['admin.roles.manage'], 'Third Admin');
    settingsPerson(['tickets.view'], 'Agent Role');
    app(SettingsRepository::class)->set('rbac.four_eyes', true);
    $role = places($admin)['Agent Role'];
    expect(settingsApi($admin, 'PUT', '/roles/'.$role['id'].'/places', ['places' => ['196.188.1.7'], 'version' => $role['version']])->assertOk()->json('state'))->toBe('waiting')
        ->and(places($admin)['Agent Role']['places'])->toBe([]);
    $pending = settingsPage($second, '/security')->viewData('page')['props']['pending'];
    expect($pending)->toHaveCount(1)->and($pending[0]['text'])->toContain('196.188.1.7')->toContain('Agent Role');
    settingsApi($second, 'POST', '/changes/'.$pending[0]['id'], ['decision' => 'approved'])->assertOk();
    expect(places($admin)['Agent Role']['places'])->toBe(['196.188.1.7']);

    $other = createTenant();
    $theirs = asTenant($other, static fn (): string => Role::query()->create(['name' => 'Theirs', 'color' => '#336699', 'scopes' => []])->identifier());
    bindTenant($tenant);
    settingsApi($admin, 'PUT', '/roles/'.$theirs.'/places', [])->assertStatus(404);
    expect(DB::table('pending_changes')->count())->toBe(1);
});

it('is changed only by somebody who may manage roles, and by a request that is still true', function (): void {
    [, $admin] = settingsScene(PLACES_RIGHTS);
    $editor = settingsPerson(['settings.view', 'settings.edit'], 'Editor');
    $second = settingsPerson(PLACES_RIGHTS, 'Second Admin');
    settingsPerson(['tickets.view'], 'Agent Role');
    $role = places($admin)['Agent Role'];
    settingsApi($editor, 'PUT', '/roles/'.$role['id'].'/places', ['places' => ['203.0.113.9'], 'version' => $role['version']])->assertStatus(403);
    expect(settingsPage($editor, '/security')->viewData('page')['props']['can']['admin.roles.manage'])->toBeFalse();

    app(SettingsRepository::class)->set('rbac.four_eyes', true);
    $ask = static function (array $places) use ($admin, $role): string {
        settingsApi($admin, 'PUT', '/roles/'.$role['id'].'/places', ['places' => $places, 'version' => $role['version']])->assertJsonPath('state', 'waiting');

        return (string) DB::table('pending_changes')->orderByDesc('id')->value('id');
    };
    [$old, $new] = [$ask(['198.51.100.1']), $ask(['198.51.100.2'])];
    settingsApi($editor, 'POST', "/changes/{$new}", ['decision' => 'approved'])->assertStatus(409);
    settingsApi($second, 'POST', "/changes/{$new}", ['decision' => 'approved'])->assertOk();
    expect(settingsApi($second, 'POST', "/changes/{$old}", ['decision' => 'approved'])->assertStatus(409)->json('detail'))->toContain('198.51.100.2')
        ->and(places($admin)['Agent Role']['places'])->toBe(['198.51.100.2']);
});
