<?php

declare(strict_types=1);

use App\Domain\Translations\TextHits;
use App\Domain\Translations\TextOverrides;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-06, §4.2, US-07, EC-03, EC-07, AC-04, S16-R1 and B6-S14: a company words the platform's
| texts anew; the rules keep every text whole; a gap is counted and shown, never a blank or a key.
*/

function inLanguage(string $language, string $key, array $values = []): string
{
    return (string) __($key, $values, $language);
}

it('FR-06, AC-04: a new wording is what everybody of this company sees, and back to the platform\'s with one press', function (): void {
    [$tenant, $user] = settingsScene();
    $shipped = inLanguage('am', 'auth.login.title');

    settingsApi($user, 'PUT', '/texts/am/text', ['key' => 'auth.login.title', 'value' => 'ወደ ሐበሻ ይግቡ'])->assertOk();
    expect(inLanguage('am', 'auth.login.title'))->toBe('ወደ ሐበሻ ይግቡ')
        ->and(auditPayloads('translation.override_changed')[0])->toMatchArray(['key' => 'auth.login.title', 'language' => 'am']);

    // Another company keeps the platform's (AC-07).
    createTenant();
    expect(inLanguage('am', 'auth.login.title'))->toBe($shipped);
    bindTenant($tenant);

    settingsApi($user, 'POST', '/texts/am/reset', ['key' => 'auth.login.title'])->assertOk();
    expect(inLanguage('am', 'auth.login.title'))->toBe($shipped)
        ->and(DB::table('translation_overrides')->count())->toBe(0);
});

it('§4.2: a text that is missing falls to the company\'s default, then to English, and never shows its key', function (): void {
    settingsScene();
    // Oromo ships with nothing: every text of it is a gap.
    expect(inLanguage('om', 'auth.login.title'))->toBe(inLanguage('am', 'auth.login.title') === '' ? '' : inLanguage('en', 'auth.login.title'));
    $group = trans()->get('auth.login', [], 'om');
    expect($group)->toBeArray()->and($group['title'])->toBe(inLanguage('en', 'auth.login.title'));
});

it('US-07, T-03: a gap that was reached is counted and stands at the top of the list', function (): void {
    [, $user] = settingsScene();
    $hits = app(TextHits::class);
    inLanguage('om', 'auth.login.title');
    $hits->hold();
    inLanguage('om', 'auth.login.title');
    inLanguage('om', 'auth.login.submit');
    $hits->hold();
    expect($hits->write())->toBeGreaterThanOrEqual(2)
        ->and((int) DB::table('translation_hits')->where('language_code', 'om')->where('key', 'auth.login.title')->value('misses'))->toBe(2);

    DB::table('tenant_languages')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $GLOBALS['__settings_tenant']->identifier(), 'language_code' => 'om', 'is_enabled' => true, 'is_customer_enabled' => false]);
    $table = settingsPage($user, '/texts?language=om')->assertOk()->viewData('page')['props']['table'];
    expect($table['rows'][0]['key'])->toBe('auth.login.title')->and($table['counts']['missing'])->toBeGreaterThan(4000);
});

it('S16-R1, EC-07: what a text needs stays in it, and nothing gets in that a screen could not carry', function (string $key, string $value, string $refusal): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/texts/en/text', ['key' => $key, 'value' => $value])->assertStatus(422)->assertJson(['refusal_code' => $refusal]);
    expect(DB::table('translation_overrides')->count())->toBe(0);
})->with([
    'a value lost' => ['settings.start.body', 'Everything works', 'placeholder_lost'],
    'a value nobody fills' => ['auth.login.title', 'Sign in :person', 'placeholder_new'],
    'empty' => ['auth.login.title', '   ', 'empty'],
    'markup' => ['auth.login.title', 'Sign <b>in</b>', 'markup'],
    'a script' => ['auth.login.title', '<script>alert(1)</script>', 'markup'],
    'a control character' => ['auth.login.title', "Sign\x07in", 'characters'],
    'too long' => ['auth.login.title', str_repeat('a', 4001), 'too_long'],
    'regulated words' => ['ai.disclosure.sentence', 'Hello', 'guarded'],
]);

it('the page about texts has no wording of its own to change, so "Reset" cannot be renamed away', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/texts/en/text', ['key' => 'translations.title', 'value' => 'x'])->assertStatus(422);
    settingsApi($user, 'PUT', '/texts/en/text', ['key' => 'no.such.text', 'value' => 'x'])->assertStatus(422);
});

it('two people at the same text: the second is shown the first one\'s wording', function (): void {
    [, $user] = settingsScene();
    $first = app(TextOverrides::class)->put('auth.login.title', 'en', 'Come in', $user->identifier());
    app(TextOverrides::class)->put('auth.login.title', 'en', 'Welcome back', $user->identifier());
    settingsApi($user, 'PUT', '/texts/en/text', ['key' => 'auth.login.title', 'value' => 'Hello', 'version' => 1])->assertStatus(409)->assertJson(['refusal_code' => 'conflict']);
    expect(inLanguage('en', 'auth.login.title'))->toBe('Welcome back')->and($first['state'])->toBe('saved');
});

it('EC-03: wordings whose text a release took away are listed, and go when somebody says so', function (): void {
    [$tenant, $user] = settingsScene();
    DB::table('translation_overrides')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'key' => 'gone.long.ago', 'language_code' => 'en', 'value' => 'Old', 'updated_by' => $user->identifier()]);
    app(TextOverrides::class)->put('auth.login.title', 'en', 'Come in', $user->identifier());

    expect(settingsPage($user, '/texts')->viewData('page')['props']['orphans'])->toHaveCount(1);
    settingsApi($user, 'POST', '/texts/orphans/remove')->assertOk()->assertJson(['removed' => 1]);
    expect(DB::table('translation_overrides')->pluck('key')->all())->toBe(['auth.login.title']);
});

it('N06: the file goes out, comes back changed, is read first and applied after; nothing in it can run in a spreadsheet', function (): void {
    [, $user] = settingsScene();
    app(TextOverrides::class)->put('auth.login.title', 'am', '=SUM(A1)', $user->identifier());
    $out = test()->actingAs($user, 'staff')->get('https://localhost/admin/settings/texts/am/export?state=modified')->assertOk()->streamedContent();
    bindTenant($GLOBALS['__settings_tenant']);
    expect($out)->toContain("'=SUM(A1)")->and($out)->toStartWith("\xEF\xBB\xBFkey,english,am");

    $csv = "key,english,am\nauth.login.title,Sign in,'=SUM(A1)\nauth.login.submit,Sign in,ግባ በል\nno.such,x,y\nsettings.start.body,x,ያለ ስም\nauth.login.email_label,Email,\n";
    $send = function (bool $apply) use ($user, $csv) {
        $response = test()->actingAs($user, 'staff')->post('https://localhost/admin/settings/texts/am/import', [
            'file' => UploadedFile::fake()->createWithContent('texts.csv', $csv), 'apply' => $apply ? '1' : '0',
        ], ['Accept' => 'application/json']);
        bindTenant($GLOBALS['__settings_tenant']);

        return $response->assertOk();
    };
    $read = $send(false)->json();
    expect($read['counts'])->toBe(['rows' => 5, 'ready' => 1, 'same' => 2, 'refused' => 2])
        ->and(DB::table('translation_overrides')->count())->toBe(1, 'reading changes nothing');
    expect($send(true)->json('applied'))->toBe(1)
        ->and(inLanguage('am', 'auth.login.submit'))->toBe('ግባ በል')
        ->and(auditPayloads('translation.imported'))->toBe([['rows' => 5, 'applied' => 1, 'refused' => 2, 'language' => 'am']]);
});

it('AC-01: reading the texts needs settings.view; changing one, or taking the file, needs languages.manage', function (): void {
    [, $viewer] = settingsScene(['settings.view']);
    settingsPage($viewer, '/texts')->assertOk();
    settingsApi($viewer, 'PUT', '/texts/am/text', ['key' => 'auth.login.title', 'value' => 'x'])->assertStatus(403);
    settingsApi($viewer, 'GET', '/texts/am/export')->assertStatus(403);
    settingsApi($viewer, 'PUT', '/languages/am', ['on' => false, 'customers' => false])->assertStatus(403);
});

it('N02: a company\'s own text needs the right of the part it belongs to, on top of the right for texts', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/texts/en/own', ['id' => 'rg:disclosure', 'value' => 'I am a machine'])->assertStatus(403);
    settingsApi($user, 'PUT', '/texts/en/own', ['id' => 'what:ever', 'value' => 'x'])->assertStatus(403);
});
