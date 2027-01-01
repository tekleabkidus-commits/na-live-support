<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\BrandingController;
use App\Http\Controllers\Settings\BrandPartsController;
use App\Http\Controllers\Settings\NotificationsController;
use App\Http\Controllers\Settings\SettingsController;
use App\Http\Controllers\Settings\StaffPictureController;
use App\Http\Controllers\Settings\SwitchesController;
use App\Http\Controllers\Settings\TextsController;
use App\Http\Controllers\Settings\TransferController;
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
    Route::get('stops', [SwitchesController::class, 'stops'])->name('stops.page');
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

    // §4.1, B7-S10 to B7-S21: the look of the company
    Route::prefix('branding')->middleware('permission:branding.edit')->group(function (): void {
        Route::put('draft', [BrandingController::class, 'save'])->name('branding.save');
        Route::post('draft/here', [BrandingController::class, 'here'])->name('branding.here');
        Route::post('draft/take-over', [BrandingController::class, 'takeOver'])->middleware('audit:branding.draft_taken_over')->name('branding.take_over');
        Route::delete('draft', [BrandingController::class, 'discard'])->middleware('audit:branding.draft_discarded')->name('branding.discard');
        Route::post('publish', [BrandingController::class, 'publish'])->middleware('audit:branding.published')->name('branding.publish');
        Route::post('versions/{version}/publish', [BrandingController::class, 'rollback'])
            ->middleware('audit:branding.published')->name('branding.rollback');
        Route::post('preview', [BrandingController::class, 'preview'])->name('branding.preview');
        Route::post('pictures/{kind}', [BrandPartsController::class, 'upload'])->middleware('audit:branding.asset_uploaded')->name('branding.upload');
        Route::post('pictures/{id}/pixels', [BrandPartsController::class, 'pixels'])->whereUuid('id')->middleware('audit:branding.asset_uploaded')->name('branding.pixels');
        Route::post('emails/{template}/test', [BrandPartsController::class, 'test'])->name('branding.email.test');
        Route::post('emails/{template}/hold', [BrandPartsController::class, 'hold'])->middleware('audit:branding.email_template_pinned')->name('branding.email.hold');
        Route::delete('emails/{template}/hold', [BrandPartsController::class, 'release'])->middleware('audit:branding.email_template_released')->name('branding.email.release');
        Route::post('senders/check', [BrandPartsController::class, 'recheck'])->middleware('audit:branding.sender_state_changed')->name('branding.senders.check');
    });
    Route::post('branding/preview/exit', [BrandingController::class, 'exitPreview'])->name('branding.preview.exit');
    Route::get('branding/versions/{version}', [BrandingController::class, 'version'])->middleware('permission:settings.view')->name('branding.version');
    Route::get('branding/emails/{template}', [BrandPartsController::class, 'email'])->middleware('permission:settings.view')->name('branding.email');

    // FR-09, B6-S12: who hears about what. The first page is everybody's own; the second is the role's.
    Route::prefix('notifications')->name('notifications.')->group(function (): void {
        Route::get('/', [NotificationsController::class, 'mine'])->name('page');
        Route::put('mine', [NotificationsController::class, 'choose'])->name('choose');
        Route::put('phone', [NotificationsController::class, 'phone'])->middleware('audit:notification.sms_consent_changed')->name('phone');
        Route::put('zone', [NotificationsController::class, 'zone'])->name('zone');
        Route::post('mute', [NotificationsController::class, 'mute'])->name('mute');
        Route::get('roles/{role?}', [NotificationsController::class, 'roles'])->whereUuid('role')->middleware('permission:settings.view')->name('roles');
        Route::put('roles/{role}', [NotificationsController::class, 'setDefault'])->whereUuid('role')
            ->middleware(['permission:settings.edit', 'audit:notification.role_default_changed'])->name('roles.default');
        Route::post('roles/{role}/mandate', [NotificationsController::class, 'mandate'])->whereUuid('role')
            ->middleware(['permission:settings.edit', 'audit:notification.mandate_changed'])->name('roles.mandate');
    });

    // R-D10-2: a person's own picture, seen by colleagues only.
    Route::get('picture', [StaffPictureController::class, 'mine'])->name('picture.mine');
    Route::post('picture', [StaffPictureController::class, 'put'])->middleware(['throttle:20,1', 'audit:branding.asset_uploaded'])->name('picture.put');
    Route::delete('picture', [StaffPictureController::class, 'remove'])->middleware('audit:staff.picture_removed')->name('picture.remove');
    Route::get('people/{id}/picture', [StaffPictureController::class, 'show'])->whereUuid('id')->name('picture.show');

    // FR-13, B6-S15: the configuration as a file, and the list of what a file would change.
    Route::prefix('transfer')->name('transfer.')->group(function (): void {
        Route::get('/', [TransferController::class, 'page'])->middleware('permission:settings.view')->name('page');
        Route::get('export', [TransferController::class, 'export'])->middleware(['permission:settings.edit', 'audit:config.exported'])->name('export');
        Route::post('/', [TransferController::class, 'open'])->middleware(['permission:settings.edit', 'throttle:20,1'])->name('open');
        Route::get('{id}', [TransferController::class, 'list'])->whereUuid('id')->middleware('permission:settings.view')->name('list');
        Route::get('{id}/state', [TransferController::class, 'state'])->whereUuid('id')->middleware('permission:settings.view')->name('state');
        Route::post('{id}/apply', [TransferController::class, 'apply'])->whereUuid('id')->middleware('permission:settings.edit')->name('apply');
        Route::post('{id}/again', [TransferController::class, 'again'])->whereUuid('id')->middleware('permission:settings.edit')->name('again');
        Route::delete('{id}', [TransferController::class, 'discard'])->whereUuid('id')->middleware('permission:settings.edit')->name('discard');
    });

    // FR-08 to FR-10, B6-S11: the groups of settings. Last, because a group is one word after the prefix.
    Route::get('/', [SettingsController::class, 'home'])->middleware('permission:settings.view')->name('screens.home');
    Route::get('search', [SettingsController::class, 'search'])->middleware('permission:settings.view')->name('search');
    Route::post('consequence', [SettingsController::class, 'consequence'])->middleware('permission:settings.view')->name('consequence');
    Route::put('values', [SettingsController::class, 'save'])->middleware(['permission:settings.edit', 'audit:tenant.setting_changed'])->name('save');
    Route::delete('values/{key}', [SettingsController::class, 'reset'])->where('key', '[a-z0-9_.-]+')
        ->middleware(['permission:settings.edit', 'audit:tenant.setting_changed'])->name('reset');
    Route::put('roles/{id}/places', [SettingsController::class, 'places'])->whereUuid('id')
        // The list belongs to the role, so it needs the right to manage roles as well (Doc 03 SEC-02).
        ->middleware(['permission:settings.edit', 'permission:admin.roles.manage', 'audit:rbac.role.updated'])->name('places');
    Route::post('changes/{id}', [SettingsController::class, 'decide'])->whereUuid('id')
        ->middleware(['permission:settings.view', 'audit:change.decided'])->name('decide');
    Route::get('branding/{tab}', [BrandingController::class, 'page'])->middleware('permission:settings.view')->name('branding.tab');
    Route::get('{group}', [SettingsController::class, 'group'])->where('group', '(?!branding$)[^/]+')->middleware('permission:settings.view')->name('group');
});

/*
| The first page of the look has the name the menu knows it by, and the two addresses that are no
| page of the Backoffice: a picture of a look, asked for by strangers (a mail program, the sign-in
| page, a website), and the question of an open page whether there is a new look.
*/
Route::middleware(['auth:staff', 'tenant:staff_session', 'tenant.state:staff', App\Http\Middleware\ApplyUserLocale::class])->group(function (): void {
    Route::get('admin/settings/branding', [BrandingController::class, 'page'])->middleware('permission:settings.view')->name('branding.page');
    Route::get('brand/now', [BrandingController::class, 'now'])->name('branding.now');
});
Route::get('brand/{id}/{size?}', [BrandPartsController::class, 'picture'])->withoutMiddleware('web')->whereUuid('id')->name('branding.picture');
