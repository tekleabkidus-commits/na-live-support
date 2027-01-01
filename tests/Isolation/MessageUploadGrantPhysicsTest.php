<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
| Doc 04 SEC-04, ADR 0083: a row of message_uploads says "these bytes were scanned clean". So the app may
| write it once, and later only say that the file was used or taken away. Read from pg_catalog.
*/

it('the app may write a scanned file once, and later only that it was used or taken away', function (): void {
    /** @var list<string> $columns */
    $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'message_uploads')->orderBy('column_name')->pluck('column_name')->all();
    $may = static fn (string $privilege): array => array_values(array_filter(
        $columns,
        static fn (string $column): bool => (bool) DB::scalar("SELECT has_column_privilege('app', 'message_uploads', ?, ?)", [$column, $privilege]),
    ));

    expect(array_values(array_diff($columns, $may('INSERT'))))->toBe(['created_at', 'removed_at', 'used_at'])
        ->and($may('UPDATE'))->toBe(['file_name', 'removed_at', 'used_at'])
        ->and(DB::scalar("SELECT has_table_privilege('app', 'message_uploads', 'DELETE')"))->toBeFalse();
});

it('its times are the database\'s own and exact: files keep the order in which they came', function (): void {
    $times = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'message_uploads')
        ->where('data_type', 'timestamp with time zone')->pluck('datetime_precision', 'column_name')->all();

    expect($times)->toEqual(['created_at' => 6, 'removed_at' => 6, 'used_at' => 6])
        ->and(DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'message_uploads')->where('column_name', 'created_at')->value('column_default'))->toBe('clock_timestamp()');
});

it('row-level security is on and forced, with the policy of the company', function (): void {
    $table = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'message_uploads'::regclass");

    expect($table->relrowsecurity)->toBeTrue()->and($table->relforcerowsecurity)->toBeTrue()
        ->and(DB::table('pg_policies')->where('tablename', 'message_uploads')->pluck('policyname')->all())->toBe(['tenant_isolation']);
});
