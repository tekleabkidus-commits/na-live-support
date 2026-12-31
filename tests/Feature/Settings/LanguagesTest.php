<?php

declare(strict_types=1);

use App\Domain\Translations\Languages;
use App\Domain\Translations\Readiness;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/SettingsSupport.php';

/*
| Doc 16 FR-06, FR-07, §4.2, AC-04, T-07 and B6-S14 N09 to N11: which languages the team and the
| customers may choose, what a language needs before a customer is offered it, and the order texts
| are looked for.
*/

it('FR-07: a company starts with English and Amharic; Oromo is on the list and off', function (): void {
    settingsScene();
    $languages = app(Languages::class);
    expect($languages->enabled())->toBe(['en', 'am'])->and($languages->forCustomers())->toBe(['en', 'am'])
        ->and($languages->all())->toHaveKey('om')->and($languages->all()['om']['on'])->toBeFalse();
});

it('a language goes on for the team at once, and for customers only when the company\'s own texts are complete in it', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/languages/om', ['on' => true, 'customers' => false])->assertOk();
    expect(app(Languages::class)->enabled())->toBe(['en', 'am', 'om'])
        ->and(outboxPayloads('languages.changed')[0])->toMatchArray(['language_code' => 'om', 'is_enabled' => true, 'is_customer_enabled' => false]);

    $ready = app(Readiness::class)->of('om');
    expect($ready['ready'])->toBeFalse()->and($ready['percent'])->toBeLessThan(1.0);
    settingsApi($user, 'PUT', '/languages/om', ['on' => true, 'customers' => true])->assertStatus(409)->assertJson(['refusal_code' => 'not_ready']);
    expect(app(Languages::class)->forCustomers())->toBe(['en', 'am']);
});

it('English cannot be switched off, nor the company\'s default; an unknown language is not found', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/languages/en', ['on' => false, 'customers' => false])->assertStatus(409)->assertJson(['refusal_code' => 'english']);
    app(SettingsRepository::class)->set('tenant.default_language', 'am');
    settingsApi($user, 'PUT', '/languages/am', ['on' => true, 'customers' => false])->assertStatus(409)->assertJson(['refusal_code' => 'default']);
    settingsApi($user, 'PUT', '/languages/xx', ['on' => true, 'customers' => false])->assertStatus(404);
});

it('N11: a text is looked for in the person\'s language, then the default, then English', function (): void {
    settingsScene();
    app(SettingsRepository::class)->set('tenant.default_language', 'am');
    expect(app(Languages::class)->chain('om'))->toBe(['om', 'am', 'en'])->and(app(Languages::class)->chain('en'))->toBe(['en', 'am']);
    expect((string) __('auth.login.title', [], 'om'))->toBe((string) __('auth.login.title', [], 'am'));
});

it('a language that was taken from customers is not offered to the next one, and nothing is deleted', function (): void {
    [, $user] = settingsScene();
    settingsApi($user, 'PUT', '/languages/am', ['on' => true, 'customers' => false])->assertOk();
    expect(app(Languages::class)->forCustomers())->toBe(['en']);
    settingsApi($user, 'PUT', '/languages/am', ['on' => true, 'customers' => false])->assertOk();
    expect(auditPayloads('languages.changed'))->toHaveCount(1)->and(DB::table('tenant_languages')->count())->toBe(1);
});
