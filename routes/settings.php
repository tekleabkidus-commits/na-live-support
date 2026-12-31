<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\SettingsController;
use App\Http\Controllers\Settings\SwitchesController;
use App\Http\Controllers\Settings\TextsController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Doc 16 — the settings Backoffice
|------------------------------------------------------------------------------
|
| Pages read under `settings.view`; every change has the key of its own area and names the
| audit entry it writes. The company is bound and its state checked before any of them runs.
|
*/
Route::middleware([
    'auth:staff',
    'tenant:staff_session',
    'tenant.state:staff',
    App\Http\Middleware\ApplyUserLocale::class,
])->prefix('admin/settings')->name('settings.')->group(function (): void {
    // §4.4, B6-S13, B6-S16: the switches and the stops
    Route::get('flags', [SwitchesController::class, 'flags'])->middleware('permission:settings.view')->name('flags.page');
    Route::post('flags/{key}', [SwitchesController::class, 'flip'])->where('key', '[a-z0-9_.-]+')
        ->middleware(['permission:features.toggle', 'audit:features.toggled'])->name('flags.flip');
    Route::get('stops', [SwitchesController::class, 'stops'])->middleware('permission:features.toggle')->name('stops.page');
    Route::post('stops/ai/{surface}', [SwitchesController::class, 'ai'])
        ->middleware(['permission:ai.killswitch', 'audit:ai.killswitch.changed'])->name('stops.ai');
    Route::post('stops/sends', [SwitchesController::class, 'hold'])
        ->middleware(['permission:settings.edit', 'audit:messaging.hold_all.changed'])->name('stops.sends');

    // §4.2, B6-S14: languages and texts
    Route::get('languages', [TextsController::class, 'languages'])->middleware('permission:settings.view')->name('languages.page');
    Route::put('languages/{code}', [TextsController::class, 'change'])
        ->middleware(['permission:languages.manage', 'audit:languages.changed'])->name('languages.change');
    Route::get('texts', [TextsController::class, 'page'])->middleware('permission:settings.view')->name('texts.page');
    Route::prefix('texts/{language}')->middleware('permission:languages.manage')->name('texts.')->group(function (): void {
        Route::put('text', [TextsController::class, 'save'])->middleware('audit:translation.override_changed')->name('save');
        Route::post('reset', [TextsController::class, 'reset'])->middleware('audit:translation.override_changed')->name('reset');
        Route::put('own', [TextsController::class, 'saveOwn'])->middleware('audit:translation.own_text_changed')->name('own');
        Route::get('export', [TextsController::class, 'export'])->middleware('audit:translation.exported')->name('export');
        Route::post('import', [TextsController::class, 'import'])->middleware('audit:translation.imported')->name('import');
    });
    Route::post('texts/orphans/remove', [TextsController::class, 'removeOrphans'])
        ->middleware(['permission:languages.manage', 'audit:translation.orphans_removed'])->name('texts.orphans');

    // FR-08 to FR-10, B6-S11: the groups of settings. Last, because a group is one word after the prefix.
    Route::get('/', [SettingsController::class, 'home'])->middleware('permission:settings.view')->name('screens.home');
    Route::get('search', [SettingsController::class, 'search'])->middleware('permission:settings.view')->name('search');
    Route::post('consequence', [SettingsController::class, 'consequence'])->middleware('permission:settings.view')->name('consequence');
    Route::put('values', [SettingsController::class, 'save'])->middleware(['permission:settings.edit', 'audit:tenant.setting_changed'])->name('save');
    Route::delete('values/{key}', [SettingsController::class, 'reset'])->where('key', '[a-z0-9_.-]+')
        ->middleware(['permission:settings.edit', 'audit:tenant.setting_changed'])->name('reset');
    Route::post('changes/{id}', [SettingsController::class, 'decide'])->whereUuid('id')
        ->middleware(['permission:settings.view', 'audit:change.decided'])->name('decide');
    Route::get('{group}', [SettingsController::class, 'group'])->middleware('permission:settings.view')->name('group');
});
