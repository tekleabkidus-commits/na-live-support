<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\Support\GoldenWeek;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/**
 * Doc 15 SEC-01, SEC-03, SEC-04, EC-04, EC-09; Doc 01 N-01, N-05, BR-02: what the application role may do to the report tables,
 * exactly — a widened grant is as red as a narrowed one — and what one company can do to the rows of another: nothing.
 *
 * TenantTableProtectionTest finds the tables by itself and checks their row-level security; here stand the rights and the
 * attempts. The numbers can be built again, so the application may replace them; a record and a question of rights may not.
 */
const DOC15_RIGHTS = [
    // table => [the columns that never change after they were written ('*' = all, [] = none), may the application delete a row?]
    'report_checks' => ['*', false],
    'report_deliveries' => ['*', false],
    'report_calendars' => ['*', false],
    'report_wait_estimates' => ['*', false],
    'report_team_memberships' => [['began_at', 'id', 'team_id', 'tenant_id', 'user_id'], false],
    'report_preferences' => [['created_at', 'id', 'report', 'tenant_id', 'user_id'], false],
    'report_dashboards' => [['created_at', 'id', 'owner_id', 'tenant_id'], false],
    'report_tv_screens' => [['created_at', 'created_by', 'dashboard_id', 'expires_at', 'id', 'label', 'tenant_id', 'token_hash'], false],
    'report_schedules' => [['created_at', 'id', 'tenant_id'], false],
    'report_exports' => [['created_at', 'dashboard_id', 'format', 'id', 'language', 'params', 'reference', 'requested_by', 'schedule_id', 'scope', 'target', 'tenant_id'], false],
    'report_touches' => [[], true],
    'report_facts' => [[], true],
    'reports_aggregates' => [[], true],
    'report_state' => [[], true],
];

it('gives the application role exactly the rights it uses on every report table (ADR 0003, N-05, SEC-03)', function (): void {
    /** @var list<string> $tables */
    $tables = array_column(DB::connection('pgsql_migrator')->select("SELECT relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND relname ~ '^reports?_' ORDER BY relname"), 'relname');
    expect($tables)->toEqualCanonicalizing(array_keys(DOC15_RIGHTS)); // a new report table has to be named here

    foreach (DOC15_RIGHTS as $table => [$fixed, $deletes]) {
        expect(doc12DeniedSet($table, 'UPDATE'))->toBe($fixed === '*' ? doc12Columns($table) : $fixed, "{$table}: what may change");
        /** @var object{deletes: bool, empties: bool} $may */
        $may = DB::selectOne("SELECT has_table_privilege('app', ?, 'DELETE') AS deletes, has_table_privilege('app', ?, 'TRUNCATE') AS empties", [$table, $table]);
        expect($may->deletes)->toBe($deletes, "{$table}: delete")->and($may->empties)->toBeFalse("{$table}: truncate");
    }
});

/** One row of each table that people or the clock write, in the bound company. @return array<string, string> table → id */
function reportRows(Tenant $tenant, User $user): array
{
    $ids = [];
    $add = static function (string $table, array $row) use (&$ids, $tenant): string {
        $ids[$table] = (string) Str::uuid7();
        DB::table($table)->insert(['id' => $ids[$table], 'tenant_id' => $tenant->identifier()] + $row);

        return $ids[$table];
    };
    $person = $user->identifier();
    $board = $add('report_dashboards', ['owner_id' => $person, 'name' => '[FIXTURE] board']);
    $add('report_preferences', ['user_id' => $person, 'report' => 'agent']);
    $add('report_tv_screens', ['dashboard_id' => $board, 'created_by' => $person, 'label' => 'Lobby', 'token_hash' => hash('sha256', Str::random(20)), 'expires_at' => DB::raw("clock_timestamp() + interval '1 day'")]);
    $schedule = $add('report_schedules', ['owner_id' => $person, 'name' => 'Weekly', 'target' => 'report:agent', 'format' => 'csv', 'cadence' => 'daily', 'run_time' => '08:00', 'owner_scope' => '{}']);
    $export = $add('report_exports', ['requested_by' => $person, 'schedule_id' => $schedule, 'target' => 'report:agent', 'format' => 'csv', 'scope' => '{}', 'reference' => 'FIX-1']);
    $add('report_deliveries', ['schedule_id' => $schedule, 'export_id' => $export, 'due_at' => DB::raw('clock_timestamp()'), 'outcome' => 'delivered']);
    $add('report_checks', ['checked' => 10, 'drifted' => 0]);
    $add('report_calendars', ['calendar_id' => (string) Str::uuid7(), 'name' => 'Hours', 'snapshot' => '{}', 'began_at' => DB::raw('clock_timestamp()')]);
    $add('report_wait_estimates', ['ticket_id' => (string) Str::uuid7(), 'queue_id' => (string) Str::uuid7(), 'band' => 'short', 'shown_at' => DB::raw('clock_timestamp()')]);
    $add('report_team_memberships', ['team_id' => (string) Str::uuid7(), 'user_id' => $person, 'began_at' => DB::raw('clock_timestamp()')]);

    return $ids;
}

it('refuses, by attempt, to rewrite a record or whose numbers a file, a wall and a dashboard show (SEC-03, SEC-04, EC-04)', function (string $table, ?array $change): void {
    $tenant = createTenant();
    $user = User::factory()->create();
    $id = reportRows($tenant, $user)[$table];
    $before = DB::table($table)->where('id', $id)->sole();
    // Its own row on purpose: on a foreign one the row-level security alone would answer "0 rows". The nested transaction is a savepoint.
    expect(fn () => DB::transaction(fn () => $change === null ? DB::table($table)->where('id', $id)->delete() : DB::table($table)->where('id', $id)->update($change)))
        ->toThrow(QueryException::class, 'permission denied for table '.$table);
    expect(DB::table($table)->where('id', $id)->sole())->toEqual($before);
})->with([
    'the scope a file was asked with' => ['report_exports', ['scope' => '{"scope":"All"}']],
    'who asked for a file' => ['report_exports', ['requested_by' => '01900000-0000-7000-8000-000000000000']],
    'whose eyes a wall has' => ['report_tv_screens', ['created_by' => '01900000-0000-7000-8000-000000000000']],
    'how long a wall lives' => ['report_tv_screens', ['expires_at' => '2099-01-01 00:00:00+00']],
    'the key of a wall' => ['report_tv_screens', ['token_hash' => 'x']],
    'who owns a dashboard' => ['report_dashboards', ['owner_id' => '01900000-0000-7000-8000-000000000000']],
    'whose preferences they are' => ['report_preferences', ['user_id' => '01900000-0000-7000-8000-000000000000']],
    'what became of a due time' => ['report_deliveries', ['outcome' => 'missed']],
    'a due time that disappears' => ['report_deliveries', null],
    'what the nightly check found' => ['report_checks', ['drifted' => 0]],
    'when somebody joined a team' => ['report_team_memberships', ['began_at' => '2020-01-01 00:00:00+00']],
    'that somebody was in a team' => ['report_team_memberships', null],
    'the hours that counted' => ['report_calendars', ['snapshot' => '{"weekdays":{}}']],
    'what a waiting customer was told' => ['report_wait_estimates', ['band' => 'long']],
    'a dashboard that disappears' => ['report_dashboards', null],
]);

it('shows a company none of the report rows of another and lets it change none, on every table (N-01, SEC-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        app(App\Domain\Reports\Store\Sampler::class)->check();
        reportRows($scene->tenant, $scene->boss);
        DB::table('report_touches')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'source_type' => 'ticket', 'source_id' => $scene->week->tickets['one']->id]);
        $content = static fn (): array => array_map(static fn (string $table): array => (array) DB::selectOne("SELECT count(*) AS rows, md5(string_agg(t::text, '|' ORDER BY t.id)) AS content FROM {$table} t"), array_combine(array_keys(DOC15_RIGHTS), array_keys(DOC15_RIGHTS)));
        $before = $content();
        foreach ($before as $table => $rows) {
            expect($rows['rows'])->toBeGreaterThan(0, "{$table} has a row to protect"); // an empty table would prove nothing
        }

        $stranger = createTenant();
        try {
            foreach (DOC15_RIGHTS as $table => [$fixed, $deletes]) {
                expect(DB::table($table)->count())->toBe(0, "{$table} is read across companies");
                $free = array_values(array_diff(doc12Columns($table), $fixed === '*' ? doc12Columns($table) : $fixed, ['id', 'tenant_id']));
                if ($free !== []) {
                    expect(DB::update("UPDATE {$table} SET {$free[0]} = {$free[0]}"))->toBe(0, "{$table} is changed across companies");
                }
                if ($deletes) {
                    expect(DB::delete("DELETE FROM {$table}"))->toBe(0, "{$table} is emptied across companies");
                }
                // and it cannot put a row into the other one
                $row = (array) DB::connection('pgsql_platform')->table($table)->where('tenant_id', $scene->tenant->identifier())->first();
                expect(fn () => DB::transaction(fn () => DB::table($table)->insert(['id' => (string) Str::uuid7()] + $row)))->toThrow(QueryException::class, 'row-level security');
            }
        } finally {
            cleanupTenants([$stranger->identifier()]);
        }
        bindTenant($scene->tenant);
        expect($content())->toBe($before)->and(DB::table('reports_aggregates')->count())->toBeGreaterThan(count(GoldenWeek::expected()));
    });
});
