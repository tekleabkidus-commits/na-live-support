<?php

declare(strict_types=1);

use App\Http\Controllers\Reports\DashboardsController;
use App\Http\Controllers\Reports\ExportsController;
use App\Http\Controllers\Reports\LiveFloorController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Reports\SchedulesController;
use App\Http\Controllers\Reports\TvController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Doc 15 — Reports, dashboards, the live floor, exports and schedules
|--------------------------------------------------------------------------
|
| Every page and every door of the staff's report area. Reads need `reports.view`; what more is needed stands on the row.
| The number itself is guarded once more in MetricQuery (scope and people's figures), whoever asks.
|
*/

// ── the wall (FR-12, SEC-04): the token in the address is the only key. Outside the `web` group on purpose: no session, no
// cookie, nobody signed in. Both doors read; there is no third. (`:staff` is the header posture with no framing; written
// out, because leaving the group also leaves out what is named exactly like one of its members.)
Route::withoutMiddleware('web')->middleware([App\Http\Middleware\SecurityHeaders::class.':staff', 'throttle:240,1,report-tv'])->prefix('reports/tv')->group(function (): void {
    Route::get('{token}', [TvController::class, 'wall'])->name('reports.tv.wall');
    Route::get('{token}/numbers', [TvController::class, 'numbers'])->name('reports.tv.numbers');
});

Route::middleware(['auth:staff', 'tenant:staff_session', 'tenant.state:staff', App\Http\Middleware\ApplyUserLocale::class, App\Http\Middleware\RefuseUnreadableText::class])->prefix('reports')->group(function (): void {
    // ── the live floor (FR-10, FR-11) ─────────────────────────────────────
    // [live] Reads only. What a supervisor does goes through the doors of Doc 07 and Doc 11 in web.php.
    Route::controller(LiveFloorController::class)->prefix('live')->name('reports.live')->group(function (): void {
        Route::get('/', 'show')->middleware('permission:reports.supervisor.live');
        Route::get('data', 'data')->middleware('permission:reports.supervisor.live')->name('.data');
        Route::get('alerts', 'alerts')->middleware('permission:reports.supervisor.live')->name('.alerts');
        // Written out, as 'file' below: a bare 'queue' is taken for the facade Queue once anything in the process has used that name.
        Route::get('queues/{queueId}', [LiveFloorController::class, 'queue'])->whereUuid('queueId')->middleware('permission:reports.supervisor.live')->name('.queue');
        Route::get('agents/{userId}', 'agent')->whereUuid('userId')->middleware('permission:reports.supervisor.live')->name('.agent');
        Route::get('tickets/{ticketId}/reassign', 'reassign')->whereUuid('ticketId')->middleware('permission:supervision.reassign')->name('.reassign');
        Route::get('tickets/{ticketId}/undo/{recordId}', 'undo')->whereUuid(['ticketId', 'recordId'])->middleware('permission:supervision.reassign')->name('.undo');
        Route::get('queues/{queueId}/pull-in', 'pullIn')->whereUuid('queueId')->middleware('permission:org.queues.pull_in')->name('.pull_in');
        Route::get('queues/{queueId}/recipients', 'recipients')->whereUuid('queueId')->middleware('permission:supervision.broadcast')->name('.recipients');
    });

    // ── dashboards (FR-13 … FR-15) ────────────────────────────────────────
    // [dashboards]
    Route::get('dashboards', [DashboardsController::class, 'index'])->middleware('permission:reports.view')->name('reports.dashboards');
    Route::get('dashboards/new', [DashboardsController::class, 'create'])->middleware('permission:reports.dashboards.create')->name('reports.dashboards.new');
    Route::post('dashboards/preview', [DashboardsController::class, 'preview'])->middleware('permission:reports.dashboards.create')->name('reports.dashboards.preview');
    Route::post('dashboards/offer', [DashboardsController::class, 'offer'])->middleware('permission:reports.dashboards.create')->name('reports.dashboards.offer');
    Route::post('dashboards/audience', [DashboardsController::class, 'audience'])->middleware('permission:reports.dashboards.share')->name('reports.dashboards.audience');
    Route::post('dashboards', [DashboardsController::class, 'store'])->middleware(['permission:reports.dashboards.create', 'audit:report.dashboard.created'])->name('reports.dashboards.store');
    Route::get('dashboards/{board}', [DashboardsController::class, 'show'])->name('reports.dashboards.show'); // its own verdict: EC-05
    Route::get('dashboards/{board}/panels', [DashboardsController::class, 'panels'])->middleware('permission:reports.view')->name('reports.dashboards.panels');
    Route::post('dashboards/{board}/copy', [DashboardsController::class, 'copy'])->middleware(['permission:reports.dashboards.create', 'audit:report.dashboard.created'])->name('reports.dashboards.copy');
    Route::put('dashboards/{board}', [DashboardsController::class, 'update'])->middleware(['permission:reports.dashboards.create', 'audit:report.dashboard.updated'])->name('reports.dashboards.update');
    Route::put('dashboards/{board}/sharing', [DashboardsController::class, 'share'])->middleware(['permission:reports.dashboards.share', 'audit:report.dashboard.shared'])->name('reports.dashboards.share');
    Route::put('dashboards/{board}/tv', [DashboardsController::class, 'configureTv'])->middleware(['permission:reports.dashboards.create', 'audit:report.dashboard.updated'])->name('reports.dashboards.tv');
    Route::delete('dashboards/{board}', [DashboardsController::class, 'destroy'])->middleware(['permission:reports.dashboards.create', 'audit:report.dashboard.deleted'])->name('reports.dashboards.destroy');
    Route::get('walls', [TvController::class, 'index'])->middleware('permission:reports.view')->name('reports.walls');
    Route::post('walls', [TvController::class, 'open'])->middleware(['permission:reports.dashboards.create', 'audit:report.tv.opened'])->name('reports.walls.open');
    Route::delete('walls/{screen}', [TvController::class, 'revoke'])->middleware(['permission:reports.dashboards.create', 'audit:report.tv.revoked'])->name('reports.walls.revoke');

    // ── exports and schedules (FR-16, FR-17) ──────────────────────────────
    // [exports] The page and the file are open to `reports.view`: a scheduled file goes to people who may not export themselves.
    Route::controller(ExportsController::class)->prefix('exports')->name('reports.exports')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:reports.view');
        Route::get('list', 'list')->middleware('permission:reports.view')->name('.list');
        Route::get('preview', 'preview')->middleware('permission:reports.export')->name('.preview');
        Route::post('/', 'store')->middleware(['permission:reports.export', 'throttle:20,1,report-exports', 'audit:report.export.requested'])->name('.store');
        Route::post('{export}/retry', 'retry')->whereUuid('export')->middleware(['permission:reports.export', 'throttle:20,1,report-exports', 'audit:report.export.requested'])->name('.retry');
        Route::post('{export}/cancel', 'cancel')->whereUuid('export')->middleware(['permission:reports.export', 'audit:report.export.canceled'])->name('.cancel');
        Route::get('{export}/file', [ExportsController::class, 'file'])->whereUuid('export')->middleware(['permission:reports.view', 'audit:report.export.downloaded'])->name('.file');
    });
    Route::controller(SchedulesController::class)->prefix('schedules')->name('reports.schedules')->middleware('permission:reports.schedule')->group(function (): void {
        Route::get('/', 'index');
        Route::get('list', 'list')->name('.list');
        Route::get('people', 'people')->name('.people');
        Route::get('{schedule}/history', 'history')->whereUuid('schedule')->name('.history');
        Route::post('/', 'store')->middleware('audit:report.schedule.created')->name('.store');
        Route::put('{schedule}', 'update')->whereUuid('schedule')->middleware('audit:report.schedule.updated')->name('.update');
        Route::post('{schedule}/pause', 'pause')->whereUuid('schedule')->middleware('audit:report.schedule.paused')->name('.pause');
        Route::post('{schedule}/resume', 'resume')->whereUuid('schedule')->middleware('audit:report.schedule.resumed')->name('.resume');
        Route::post('{schedule}/send', 'sendNow')->whereUuid('schedule')->middleware(['throttle:20,1,report-exports', 'audit:report.schedule.sent_now'])->name('.send');
        Route::delete('{schedule}', 'destroy')->whereUuid('schedule')->middleware('audit:report.schedule.deleted')->name('.destroy');
    });

    // ── report pages (FR-07 … FR-09) ──────────────────────────────────────
    Route::get('/', [ReportsController::class, 'home'])->middleware('permission:reports.view')->name('reports.home');
    Route::get('data/cards', [ReportsController::class, 'cards'])->middleware('permission:reports.view')->name('reports.cards');
    Route::get('data/feed', [ReportsController::class, 'feed'])->middleware('permission:reports.view')->name('reports.feed');
    Route::get('data/health', [ReportsController::class, 'health'])->middleware('permission:reports.view')->name('reports.health');
    Route::get('data/choices/{dimension}', [ReportsController::class, 'choices'])->middleware('permission:reports.view')->name('reports.choices');
    Route::get('data/list', [ReportsController::class, 'list'])->middleware('permission:reports.view')->name('reports.list');
    Route::get('data/dictionary', [ReportsController::class, 'dictionary'])->middleware('permission:reports.view')->name('reports.dictionary');
    Route::post('data/panel', [ReportsController::class, 'panel'])->middleware('permission:reports.view')->name('reports.panel');
    Route::put('preferences/{report}', [ReportsController::class, 'remember'])->middleware('permission:reports.view')->name('reports.preferences');
    Route::get('{family}', [ReportsController::class, 'show'])->middleware('permission:reports.view')->name('reports.show');
    Route::get('{family}/panels', [ReportsController::class, 'panels'])->middleware('permission:reports.view')->name('reports.panels');
});
