<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 SEC-03, SEC-04, EC-04, EC-09 — the rights the application really uses on the report tables, and no more (ADR 0003).
 *
 *   The numbers (touches, facts, aggregates, state) can be built again from the truth, so the application may rebuild them.
 *   What cannot be built again is a record: who was in which team when, which hours counted when, what a customer was told.
 *   And what decides whose numbers are shown never changes after it was written: who made a dashboard, a wall or its key.
 */
return new class extends Migration
{
    /** table → the columns that may change; none = written once */
    private const MAY_CHANGE = [
        'report_team_memberships' => ['ended_at'],
        'report_calendars' => [],
        'report_preferences' => ['filters', 'pinned', 'opened_at', 'updated_at'],
        'report_dashboards' => ['name', 'widgets', 'sharing', 'team_ids', 'tv', 'version', 'deleted_at', 'updated_at'],
        'report_tv_screens' => ['last_seen_at', 'revoked_at'],
        'report_schedules' => [
            'owner_id', 'name', 'target', 'dashboard_id', 'filters', 'format', 'cadence', 'run_time', 'run_day', 'recipients', 'owner_scope',
            'state', 'paused_reason', 'paused_detail', 'next_run_at', 'last_run_at', 'deleted_at', 'updated_at',
        ],
    ];

    private const NEVER_GONE = ['report_team_memberships', 'report_calendars', 'report_wait_estimates'];

    public function up(): void
    {
        foreach (self::MAY_CHANGE as $table => $columns) {
            DB::statement("REVOKE UPDATE ON {$table} FROM app");
            if ($columns !== []) {
                DB::statement('GRANT UPDATE ('.implode(', ', $columns).") ON {$table} TO app");
            }
        }
        foreach (self::NEVER_GONE as $table) {
            DB::statement("REVOKE DELETE ON {$table} FROM app");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::MAY_CHANGE) as $table) {
            DB::statement("GRANT UPDATE ON {$table} TO app");
        }
        foreach (self::NEVER_GONE as $table) {
            DB::statement("GRANT DELETE ON {$table} TO app");
        }
    }
};
