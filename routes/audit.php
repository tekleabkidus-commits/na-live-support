<?php

declare(strict_types=1);

use App\Http\Controllers\Audit as A;
use App\Http\Controllers\Privacy as P;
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
        Route::get('integrity', [A\AuditScreensController::class, 'integrity'])->name('integrity');
        Route::get('exports', [A\AuditScreensController::class, 'exports'])->middleware('also:audit.export')->name('exports');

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

        // Holds (FR-10). Whoever may read the log may see them.
        Route::get('holds/list', [A\HoldsController::class, 'index'])->name('holds.list');
    });

    // FR-06: exports (FR-17) and the making and releasing of holds (FR-10) have a key of their own, and
    // are still for readers of the log. A route names one key; `also` asks for the second.
    Route::middleware(['permission:audit.export', 'also:audit.view'])->prefix('audit')->name('audit.')->group(function (): void {
        Route::get('holds/preview', [A\HoldsController::class, 'preview'])->name('holds.preview');
        Route::post('holds', [A\HoldsController::class, 'store'])->middleware('audit:audit.hold.created')->name('holds.store');
        Route::post('holds/{id}/release', [A\HoldsController::class, 'release'])->middleware('audit:audit.hold.released')->name('holds.release');
        Route::get('exports/list', [A\AuditExportsController::class, 'index'])->name('exports.list');
        Route::post('exports', [A\AuditExportsController::class, 'store'])->middleware('audit:audit.export_requested')->name('exports.store');
        Route::post('exports/{id}/download', [A\AuditExportsController::class, 'download'])->middleware('audit:audit.export_downloaded')->name('exports.download');
    });

    // FR-15, FR-16: erasure. Asking, reviewing and deciding all need customers.delete, and the one
    // who asked is never the one who approves; no setting changes that (SEC-04).
    Route::middleware('permission:customers.delete')->prefix('privacy')->name('privacy.')->group(function (): void {
        Route::get('/', static fn () => redirect('/admin/privacy/erasures'))->name('home');
        Route::get('erasures', [P\PrivacyScreensController::class, 'erasures'])->name('erasures');
        Route::get('erasures/list', [P\ErasuresController::class, 'index'])->name('erasures.list');
        Route::get('customers', [P\ErasuresController::class, 'people'])->name('customers');
        Route::get('customers/{customerId}', [P\ErasuresController::class, 'subject'])->name('customers.show');
        Route::post('erasures', [P\ErasuresController::class, 'store'])->middleware('audit:erasure.requested')->name('erasures.store');
        Route::get('erasures/{id}', [P\PrivacyScreensController::class, 'erasure'])->name('erasures.show');
        Route::get('erasures/{id}/state', [P\ErasuresController::class, 'show'])->name('erasures.state');
        Route::post('erasures/{id}/review', [P\ErasuresController::class, 'review'])->middleware('audit:erasure.review_updated')->name('erasures.review');
        Route::post('erasures/{id}/approve', [P\ErasuresController::class, 'approve'])->middleware('audit:erasure.approved')->name('erasures.approve');
        Route::post('erasures/{id}/reject', [P\ErasuresController::class, 'reject'])->middleware('audit:erasure.rejected')->name('erasures.reject');
        Route::post('erasures/{id}/cancel', [P\ErasuresController::class, 'cancel'])->middleware('audit:erasure.canceled')->name('erasures.cancel');
        Route::post('erasures/{id}/retry', [P\ErasuresController::class, 'retry'])->middleware('audit:erasure.retried')->name('erasures.retry');
        Route::get('erasures/{id}/report', [P\ErasuresController::class, 'report'])->name('erasures.report');
    });

    // FR-14: data packages of customers.
    Route::middleware('permission:customers.export')->prefix('privacy/exports')->name('privacy.exports')->group(function (): void {
        Route::get('/', [P\PrivacyScreensController::class, 'exports']);
        Route::get('list', [P\SubjectExportsController::class, 'index'])->name('.list');
        Route::get('customers', [P\SubjectExportsController::class, 'people'])->name('.customers');
        Route::post('/', [P\SubjectExportsController::class, 'store'])->middleware('audit:customer.export_requested')->name('.store');
        Route::get('{id}/files', [P\SubjectExportsController::class, 'files'])->name('.files');
        Route::get('{id}/download', [P\SubjectExportsController::class, 'download'])->name('.download');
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
