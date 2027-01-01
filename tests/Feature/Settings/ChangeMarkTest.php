<?php

declare(strict_types=1);

use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Translations\TextOverrides;
use App\Support\Cache\HeldCopy;
use App\Support\Flags\TenantFlagStore;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;

require_once __DIR__.'/SettingsSupport.php';

/*
| C-07, Doc 16 NFR-03, NFR-04: a server that read a table just before a change must not put its old
| answer into the shared copy just after it. Each case saves between the read and the copy.
*/

/** Runs $then once, right after the first query that begins like this. */
function rightAfter(string $query, Closure $then): Closure
{
    $done = false;
    DB::listen(static function ($ran) use (&$done, $query, $then): void {
        if (! $done && str_starts_with($ran->sql, $query)) {
            $done = true;
            $then();
        }
    });

    return static function () use (&$done): bool {
        return $done;
    };
}

it('shows a changed text from the next view on', function (): void {
    [, $user] = settingsScene();
    $texts = app(TextOverrides::class);
    $texts->put('widget.home.greeting', 'en', 'Old words', $user->identifier());
    HeldCopy::flushHere();
    $met = rightAfter('select "value", "key" from "translation_overrides"', static fn () => $texts->put('widget.home.greeting', 'en', 'New words', $user->identifier()));
    $texts->in('en');
    HeldCopy::flushHere(); // the two seconds of this process are over
    expect($met())->toBeTrue()->and($texts->in('en')['widget.home.greeting'])->toBe('New words');
});

it('stops a module that was switched off', function (): void {
    [, $user] = settingsScene();
    HeldCopy::flushHere();
    app(TenantFlagStore::class)->forget();
    $met = rightAfter('select "feature_key", "is_on" from "tenant_feature_flags"', static fn () => app(ModuleSwitches::class)->flip('ai_chatbot.enabled', false, $user->identifier()));
    app(TenantFlagStore::class)->positions();
    HeldCopy::flushHere();
    Feature::flushCache();
    expect($met())->toBeTrue()->and(app(ModuleGate::class)->on('ai_chatbot.enabled'))->toBeFalse();
});

it('holds the messages when somebody holds them', function (): void {
    settingsScene();
    $settings = app(SettingsRepository::class);
    $settings->set('tenant.company_name', 'Selam'); // and the copy is gone
    $met = rightAfter('select "key", "value" from "tenant_settings"', static fn () => $settings->set('messaging.hold_all_sends', true));
    $settings->get('messaging.hold_all_sends');
    expect($met())->toBeTrue()->and($settings->get('messaging.hold_all_sends'))->toBeTrue();
});

it('keeps a copy when nothing changed, also an empty one', function (): void {
    settingsScene();
    app(TenantFlagStore::class)->forget();
    $settings = app(SettingsRepository::class);
    $settings->get('messaging.hold_all_sends');
    app(TenantFlagStore::class)->positions();
    HeldCopy::flushHere();
    DB::enableQueryLog();
    $settings->get('messaging.hold_all_sends');
    app(TenantFlagStore::class)->positions();
    expect(DB::getQueryLog())->toBe([]);
});
