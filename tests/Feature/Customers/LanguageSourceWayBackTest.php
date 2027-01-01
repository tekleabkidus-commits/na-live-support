<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

// Doc 01 R-02: an update that cannot be taken back stops in the middle, after the later ones are already gone.
it('the update for "the customer chose the language" can be taken back with rows of two companies in the table', function (): void {
    $ids = [];
    foreach (['a', 'b'] as $company) {
        bindTenant(createTenant());
        $ids[] = (string) App\Models\Customer::query()->create(['display_name' => 'Fixture '.$company, 'is_shell' => true, 'created_source' => 'staff'])->getKey();
    }
    commitFixtures();
    DB::connection('pgsql_platform')->table('customers')->whereIn('id', $ids)->update(['language' => 'am', 'language_source' => 'customer']);
    $migration = require database_path('migrations/2027_01_01_020000_customer_may_choose_the_language.php');
    $asMigrator = static function (Closure $run): void {
        $usual = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_migrator');
        try {
            DB::transaction($run);
        } finally {
            DB::setDefaultConnection($usual);
        }
    };
    $sources = static fn (): array => DB::connection('pgsql_platform')->table('customers')->whereIn('id', $ids)->pluck('language_source')->all();

    try {
        $asMigrator($migration->down(...));
        expect($sources())->toBe(['detected', 'detected'])
            ->and(DB::connection('pgsql_platform')->scalar("SELECT relforcerowsecurity FROM pg_class WHERE relname = 'customers'"))->toBeTrue('the table is open to its owner now');
    } finally {
        $asMigrator($migration->up(...));
        cleanupTenants(DB::connection('pgsql_platform')->table('customers')->whereIn('id', $ids)->pluck('tenant_id')->all());
    }
});
