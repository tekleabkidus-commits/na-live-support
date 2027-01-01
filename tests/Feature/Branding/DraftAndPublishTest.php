<?php

declare(strict_types=1);

use App\Domain\Branding\Checks\LookChecks;
use App\Domain\Branding\ThemeStore;
use App\Domain\Settings\CompanyName;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BrandingSupport.php';

/*
 * Doc 16 FR-03, FR-04, SEC-01, BR-02, EC-07, EC-02 (AC-02, AC-03): what stands between a draft and
 * every screen of a company.
 */

it('keeps the first look as version 1 and publishes a draft as version 2, with old and new values in the log', function (): void {
    [, $admin] = brandScene();

    brandSave($admin, ['product_name' => 'Selam Support', 'colors.primary' => '#2F5AC8'])
        ->assertOk()->assertJsonPath('desk.changes', ['product_name', 'colors.primary'])->assertJsonPath('theme.colors.primary', '#2f5ac8');
    expect(app(ThemeStore::class)->live()['version'])->toBe(1)
        ->and(DB::table('theme_versions')->value('kind'))->toBe('seed');

    brandPublish($admin)->assertOk()->assertJsonPath('state', 'published')->assertJsonPath('version', 2);

    $live = app(ThemeStore::class)->live();
    [$entry] = auditPayloads('branding.published');
    expect($live['version'])->toBe(2)->and($live['payload']['product_name'])->toBe('Selam Support')
        ->and(app(ThemeStore::class)->draft())->toBeNull()
        ->and($entry['changes'])->toBe(['product_name', 'colors.primary'])
        ->and($entry['seen'])->toMatch('/^draft \d+$/', 'BR-03: which state was looked at before it went out')
        ->and($entry['old_value']['colors']['primary'])->toBe('#22211d')->and($entry['new_value']['colors']['primary'])->toBe('#2f5ac8')
        ->and(waitingEvents('branding.published'))->toHaveCount(1);
});

it('has no way past a color nobody can read, not even for somebody who skips the page', function (): void {
    [, $admin] = brandScene();
    $answer = brandSave($admin, ['colors.primary' => '#E3B341'])->assertOk();
    $finding = collect($answer->json('report.failures'))->firstWhere('field', 'colors.primary');
    expect($finding['title'])->toContain('1.9:1')->and($finding['fix']['path'])->toBe('colors.primary');

    foreach ([['override' => true], ['force' => 1], ['confirmed' => ['contrast']]] as $trick) {
        $draft = settingsApi($admin, 'POST', '/branding/draft/here')->json('desk');
        settingsApi($admin, 'POST', '/branding/publish', ['draft' => $draft['id'], 'revision' => $draft['revision'], 'typed' => app(ThemeStore::class)->draft()['product_name']] + $trick)
            ->assertStatus(422)->assertJsonPath('refusal_code', 'checks');
    }
    expect(app(ThemeStore::class)->live()['version'])->toBe(1);

    // The one press that repairs it repairs every pair of this color.
    brandSave($admin, [$finding['fix']['path'] => $finding['fix']['value']])->assertJsonPath('report.failures', []);
    brandPublish($admin)->assertOk();
});

it('publishes nothing while the checks cannot run, and keeps the draft', function (): void {
    [, $admin] = brandScene();
    app()->instance(LookChecks::class, new class implements LookChecks
    {
        public function of(array $payload): array
        {
            throw new RuntimeException('the checker is away');
        }
    });

    brandSave($admin, ['product_name' => 'Selam Desk'])->assertOk()->assertJsonPath('report', null); // the page shows that it waits
    brandPublish($admin)->assertStatus(503)->assertJsonPath('refusal_code', 'checks_away');
    expect(app(ThemeStore::class)->live()['version'])->toBe(1)->and(app(ThemeStore::class)->draft()['product_name'] ?? null)->toBe('Selam Desk');
});

it('asks for the name typed by hand and for the draft that was looked at', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['product_name' => 'Selam Support'])->assertOk();
    brandPublish($admin, 'Selam')->assertStatus(422)->assertJsonPath('refusal_code', 'typed');
    settingsApi($admin, 'POST', '/branding/publish', ['draft' => DB::table('theme_drafts')->value('id'), 'revision' => 999, 'typed' => 'Selam Support'])->assertStatus(409)->assertJsonPath('refusal_code', 'draft_moved');
    expect(DB::table('theme_versions')->count())->toBe(1);
    brandPublish($admin, '  selam support ')->assertOk();
});

it('has nothing to publish when the draft is the live look', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['product_name' => 'Selam Support'])->assertOk();
    brandSave($admin, ['product_name' => app(ThemeStore::class)->live()['payload']['product_name']])->assertJsonPath('desk.changes', []);
    brandPublish($admin)->assertStatus(409)->assertJsonPath('refusal_code', 'nothing_changed');
});

it('goes back by publishing the old look again: the list only grows, and the same checks run', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['colors.primary' => '#2f5ac8'])->assertOk();
    brandPublish($admin)->assertOk();
    $name = app(ThemeStore::class)->live()['payload']['product_name'];

    settingsApi($admin, 'POST', '/branding/versions/1/publish', ['typed' => 'something else'])->assertStatus(422);
    settingsApi($admin, 'POST', '/branding/versions/2/publish', ['typed' => $name])->assertStatus(409)->assertJsonPath('refusal_code', 'already_live');
    settingsApi($admin, 'POST', '/branding/versions/1/publish', ['typed' => $name])->assertOk()->assertJsonPath('version', 3);
    settingsApi($admin, 'POST', '/branding/versions/99/publish', ['typed' => $name])->assertNotFound();

    expect(DB::table('theme_versions')->orderBy('version')->pluck('kind')->all())->toBe(['seed', 'publish', 'rollback'])
        ->and(app(ThemeStore::class)->live()['payload']['colors']['primary'])->toBe('#22211d')
        ->and(auditPayloads('branding.published'))->toHaveCount(2)
        ->and(auditPayloads('branding.published')[1]['restored_version'])->toBe(1);
});

it('does not bring back a look whose picture is gone or whose colors would not pass today', function (): void {
    [$tenant, $admin] = brandScene();
    $logo = brandUpload($admin, 'logo_light', 'mark.png', brandPng(400, 100))->assertCreated()->json('asset.id');
    brandSave($admin, ['logo_light' => $logo])->assertOk();
    brandPublish($admin)->assertOk();
    brandSave($admin, ['logo_light' => null])->assertOk();
    brandPublish($admin)->assertOk();
    DB::table('brand_assets')->where('id', $logo)->update(['removed_at' => now()]);
    $name = app(ThemeStore::class)->live()['payload']['product_name'];

    settingsApi($admin, 'POST', '/branding/versions/2/publish', ['typed' => $name])->assertStatus(422)->assertJsonPath('refusal_code', 'checks');
    expect(settingsApi($admin, 'GET', '/branding/versions/2')->json('report.failures.0.title'))->toContain('not there');

    // A version from before a rule was tightened.
    $old = app(ThemeStore::class)->version(1);
    $old['colors']['primary'] = '#e3b341';
    DB::table('theme_versions')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'version' => 4, 'kind' => 'publish', 'payload' => json_encode($old), 'published_by' => $admin->identifier()]);
    DB::table('theme_versions')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'version' => 5, 'kind' => 'publish', 'payload' => json_encode(app(ThemeStore::class)->version(1)), 'published_by' => $admin->identifier()]);
    app(ThemeStore::class)->forget();
    settingsApi($admin, 'POST', '/branding/versions/4/publish', ['typed' => $name])->assertStatus(422)->assertJsonPath('refusal_code', 'checks');
});

it('lets one person write at a time, and another one take it over, which is written down', function (): void {
    [, $first] = brandScene();
    $second = settingsPerson(['settings.view', 'branding.edit'], 'Second Brand Role');
    brandSave($first, ['product_name' => 'One'])->assertOk()->assertJsonPath('desk.mine', true);

    brandSave($second, ['product_name' => 'Two'])->assertStatus(409)->assertJsonPath('refusal_code', 'held');
    settingsApi($second, 'DELETE', '/branding/draft')->assertStatus(409);
    settingsApi($second, 'POST', '/branding/draft/here')->assertJsonPath('desk.held', true)->assertJsonPath('desk.holder', $first->getAttribute('name'));
    settingsApi($second, 'POST', '/branding/draft/take-over')->assertOk()->assertJsonPath('desk.mine', true)->assertJsonPath('theme.product_name', 'One');
    expect(auditPayloads('branding.draft_taken_over'))->toBe([['previous_holder_id' => $first->identifier()]]);
    brandSave($first, ['product_name' => 'Three'])->assertStatus(409);

    // Whoever leaves the page for five minutes does not hold it any more, and nothing is taken from them.
    DB::table('theme_drafts')->update(['holder_seen_at' => DB::raw("clock_timestamp() - interval '6 minutes'")]);
    brandSave($first, ['product_name' => 'Three'])->assertOk()->assertJsonPath('desk.mine', true);
    expect(auditPayloads('branding.draft_taken_over'))->toHaveCount(1);
});

it('throws a draft away without touching the live look', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['product_name' => 'One'])->assertOk();
    settingsApi($admin, 'DELETE', '/branding/draft')->assertOk()->assertJsonPath('desk.exists', false);
    settingsApi($admin, 'DELETE', '/branding/draft')->assertOk(); // twice is no fault
    expect(auditPayloads('branding.draft_discarded'))->toHaveCount(1)->and(DB::table('theme_versions')->count())->toBe(1);
});

it('has one company name for the look and for the settings', function (): void {
    [, $admin] = brandScene();
    brandSave($admin, ['company_name' => 'Selam Bet Trading PLC'])->assertOk();
    brandPublish($admin)->assertOk();
    expect(app(SettingsRepository::class)->get('tenant.company_name'))->toBe('Selam Bet Trading PLC');

    settingsApi($admin, 'PUT', '/values', ['values' => ['tenant.company_name' => 'Selam Group']]);
    app(SettingsRepository::class)->set('tenant.company_name', 'Selam Group', actorId: $admin->identifier());
    app(ThemeStore::class)->forget();
    expect(app(ThemeStore::class)->live()['payload']['company_name'])->toBe('Selam Group')->and(app(CompanyName::class)->now())->toBe('Selam Group');
});

it('waits for a second person when the company wants two, and checks once more when they agree', function (): void {
    brandScene();
    $first = settingsPerson(['settings.view', 'branding.edit', 'admin.roles.manage', 'admin.overrides.manage'], 'First Admin Role');
    $second = settingsPerson(['settings.view', 'settings.edit', 'branding.edit', 'admin.roles.manage', 'admin.overrides.manage'], 'Second Admin Role');
    app(SettingsRepository::class)->set('rbac.four_eyes', true, actorId: $first->identifier());

    brandSave($first, ['product_name' => 'Selam Support'])->assertOk();
    brandPublish($first)->assertOk()->assertJsonPath('state', 'waiting');
    expect(app(ThemeStore::class)->live()['version'])->toBe(1);
    $id = DB::table('pending_changes')->value('id');

    settingsApi($first, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertStatus(409);
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertOk();
    expect(app(ThemeStore::class)->live()['version'])->toBe(2)
        ->and(DB::table('theme_versions')->where('version', 2)->value('published_by'))->toBe($first->identifier());

    // A draft that moved on after the question is not what was agreed to.
    brandSave($first, ['product_name' => 'Selam One'])->assertOk();
    brandPublish($first)->assertOk()->assertJsonPath('state', 'waiting');
    brandSave($first, ['product_name' => 'Selam Two'])->assertOk();
    $id = DB::table('pending_changes')->where('state', 'waiting')->value('id');
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertStatus(409);
    expect(app(ThemeStore::class)->live()['version'])->toBe(2);
});

it('shows the look to everybody who may read settings and gives the pen only to who may edit it', function (): void {
    [, $admin] = brandScene();
    $reader = settingsPerson(['settings.view'], 'Reader Role');
    settingsPage($reader, '/branding')->assertOk();
    foreach ([['PUT', '/branding/draft'], ['POST', '/branding/publish'], ['POST', '/branding/versions/1/publish'], ['POST', '/branding/draft/take-over'], ['DELETE', '/branding/draft'], ['POST', '/branding/preview'], ['POST', '/branding/senders/check'], ['POST', '/branding/emails/reset/test'], ['POST', '/branding/emails/reset/hold']] as [$method, $path]) {
        settingsApi($reader, $method, $path)->assertForbidden();
    }
    $agent = settingsPerson(['tickets.reply'], 'Agent Role');
    settingsApi($agent, 'GET', '/branding')->assertForbidden();
});

it('refuses what cannot be a value of a field, by the name of the field', function (string $path, mixed $value, string $reason): void {
    [, $admin] = brandScene();
    brandSave($admin, [$path => $value])->assertStatus(422)->assertJsonPath('refusal_code', $reason);
    expect(app(ThemeStore::class)->draft())->toBeNull();
})->with([
    ['colors.primary', 'red;}body{display:none', 'color'], ['colors.primary', '#12345', 'color'], ['product_name', '', 'empty'], ['product_name', str_repeat('x', 81), 'too_long'],
    ['font', 'Comic Sans', 'choice'], ['login.scrim', 95, 'choice'], ['login.scrim', '40', 'choice'], ['senders.auth.address', 'not an address', 'email'],
    ['logo_light', '0190a0a0-0000-7000-8000-000000000000', 'field'], ['no.such.field', 'x', 'field'], ['colors', ['primary' => '#000000'], 'field'], ['links', 'x', 'field'],
]);

it('publishes the draft that was asked for, and nothing over a look that went live in between', function (): void {
    brandScene();
    $rights = ['settings.view', 'settings.edit', 'branding.edit', 'admin.roles.manage', 'admin.overrides.manage'];
    [$first, $second] = [settingsPerson($rights, 'First Admin Role'), settingsPerson($rights, 'Second Admin Role')];
    brandSave($first, ['product_name' => 'Version Two'])->assertOk();
    brandPublish($first)->assertOk()->assertJsonPath('version', 2);
    app(SettingsRepository::class)->set('rbac.four_eyes', true, actorId: $first->identifier());
    $waiting = static fn (): string => (string) DB::table('pending_changes')->where('state', 'waiting')->orderByDesc('id')->value('id');
    $agree = static fn (string $id) => settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved']);

    // Another draft in the same state, with as many steps, is another draft.
    brandSave($first, ['product_name' => 'Asked For'])->assertOk();
    $asked = DB::table('theme_drafts')->first(['id', 'revision']);
    brandPublish($first)->assertOk()->assertJsonPath('state', 'waiting');
    settingsApi($first, 'DELETE', '/branding/draft')->assertOk();
    brandSave($first, ['product_name' => 'Something Else'])->assertOk();
    expect(DB::table('theme_drafts')->value('revision'))->toBe($asked->revision);
    $agree($waiting())->assertStatus(409);
    settingsApi($first, 'POST', '/branding/publish', ['draft' => $asked->id, 'revision' => $asked->revision, 'typed' => 'Something Else'])->assertStatus(409)->assertJsonPath('refusal_code', 'draft_moved');
    expect(app(ThemeStore::class)->live()['payload']['product_name'])->toBe('Version Two');

    // "Back to version 1" was asked for while version 2 was live. Version 3 is a newer decision.
    settingsApi($first, 'POST', '/branding/versions/1/publish', ['typed' => 'Version Two'])->assertOk()->assertJsonPath('state', 'waiting');
    $back = $waiting();
    brandPublish($first)->assertOk();
    $agree($waiting())->assertOk();
    expect($agree($back)->assertStatus(409)->json('detail'))->toContain('3')->and(app(ThemeStore::class)->live()['payload']['product_name'])->toBe('Something Else');
});
