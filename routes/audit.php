<?php

declare(strict_types=1);

use App\Http\Controllers\Audit as A;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Doc 17: the audit log and privacy (required by routes/web.php)
|------------------------------------------------------------------------------
| No route here changes or deletes an audit entry, and none may be added (N-13, AC-02).
*/

Route::middleware([
    'auth:staff',
    'tenant:staff_session',
    'tenant.state:staff',
    App\Http\Middleware\ApplyUserLocale::class,
    App\Http\Middleware\ValidationAsProblem::class,
])->prefix('admin')->group(function (): void {
    Route::middleware('permission:audit.view')->prefix('audit')->name('audit.')->group(function (): void {
        // The pages.
        Route::get('/', static fn () => redirect('/admin/audit/log'))->name('home');
        Route::get('log', [A\AuditScreensController::class, 'log'])->name('log');
        Route::get('investigations', [A\AuditScreensController::class, 'investigations'])->name('investigations');
        Route::get('holds', [A\AuditScreensController::class, 'holds'])->name('holds');
        Route::get('exports', [A\AuditScreensController::class, 'exports'])->middleware('permission:audit.export')->name('exports');
        Route::get('integrity', [A\AuditScreensController::class, 'integrity'])->name('integrity');

        // What stands in them (FR-08, FR-13).
        Route::get('entries', [A\AuditLogController::class, 'entries'])->name('entries');
        Route::get('entries/count', [A\AuditLogController::class, 'count'])->name('entries.count');
        Route::get('traces/{traceId}', [A\AuditLogController::class, 'trace'])->name('trace');
        Route::get('people', [A\AuditLogController::class, 'people'])->name('people');
        Route::get('days', [A\IntegrityController::class, 'show'])->name('days');
        Route::post('days/verify', [A\IntegrityController::class, 'verify'])->middleware('audit:audit.verified')->name('days.verify');

        // Investigations (FR-09).
        Route::post('investigations', [A\InvestigationsController::class, 'store'])->middleware('audit:audit.investigation.saved')->name('investigations.store');
        Route::post('investigations/{id}/name', [A\InvestigationsController::class, 'rename'])->middleware('audit:audit.investigation.saved')->name('investigations.rename');
        Route::post('investigations/{id}/share', [A\InvestigationsController::class, 'share'])->middleware('audit:audit.investigation.shared')->name('investigations.share');
        Route::delete('investigations/{id}', [A\InvestigationsController::class, 'destroy'])->middleware('audit:audit.investigation.deleted')->name('investigations.delete');

        // Holds (FR-10). Whoever may read the log may see them; making and releasing one is for audit.export.
        Route::get('holds/list', [A\HoldsController::class, 'index'])->name('holds.list');
        Route::get('holds/preview', [A\HoldsController::class, 'preview'])->middleware('permission:audit.export')->name('holds.preview');
        Route::post('holds', [A\HoldsController::class, 'store'])->middleware(['permission:audit.export', 'audit:audit.hold.created'])->name('holds.store');
        Route::post('holds/{id}/release', [A\HoldsController::class, 'release'])->middleware(['permission:audit.export', 'audit:audit.hold.released'])->name('holds.release');

        // Exports (FR-17).
        Route::get('exports/list', [A\AuditExportsController::class, 'index'])->middleware('permission:audit.export')->name('exports.list');
        Route::post('exports', [A\AuditExportsController::class, 'store'])->middleware(['permission:audit.export', 'audit:audit.export_requested'])->name('exports.store');
        Route::post('exports/{id}/download', [A\AuditExportsController::class, 'download'])->middleware(['permission:audit.export', 'audit:audit.export_downloaded'])->name('exports.download');
    });

    // FR-07: the history of an object, for whoever may open the object. One door per kind, each
    // behind the permission of that kind's own screen.
    foreach (App\Domain\Audit\Reading\ObjectTimeline::DOORS as $type => $permission) {
        if ($type !== 'tenant_setting') {
            Route::get("history/{$type}/{id}", [A\ObjectTimelineController::class, 'show'])->defaults('type', $type)->middleware("permission:{$permission}")->name("audit.history.{$type}");
            Route::get("history/{$type}/{id}/{entryId}/trace", [A\ObjectTimelineController::class, 'trace'])->defaults('type', $type)->middleware("permission:{$permission}")->name("audit.history.{$type}.trace");
        }
    }
    Route::get('history/settings', [A\ObjectTimelineController::class, 'settings'])->middleware('permission:settings.view')->name('audit.history.settings');
});
