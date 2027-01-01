<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Exports\AuditExports;
use App\Jobs\Customers\CustomerExportJob;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Removes the packages of audit and customer data exports whose time is over, and says of a build
 * that died that it failed, so that somebody can ask again (Doc 17 FR-14, FR-17). It removes only
 * the copies made for a download; what they were made from is not touched.
 */
final class TidyExportsCommand extends Command
{
    use VisitsActiveTenants;

    private const TABLES = ['audit_exports', 'subject_exports'];

    protected $signature = 'exports:tidy';

    protected $description = 'Remove expired export packages and close builds that died (Doc 17)';

    public function handle(): int
    {
        $removed = 0;
        $dead = "status IN ('queued', 'running') AND coalesce(started_at, created_at) < now() - interval '30 minutes'";
        $over = "status = 'ready' AND expires_at <= now()";
        $failed = $this->visitActiveTenants(
            'Doc 17: companies with export packages to remove',
            implode(' UNION ', array_map(static fn (string $table): string => "SELECT tenant_id FROM {$table} WHERE ({$over}) OR ({$dead})", self::TABLES)),
            static function () use (&$removed, $dead, $over): void {
                foreach (self::TABLES as $table) {
                    // A build that died may have stored its file and not said so.
                    /** @var list<string> $died */
                    $died = DB::table($table)->whereRaw($dead)->pluck('id')->all();
                    foreach ($died as $id) {
                        Storage::disk(config()->string('media.disk'))->delete($table === 'audit_exports' ? AuditExports::storageKey(app(TenantContext::class)->tenantId(), $id) : CustomerExportJob::storageKey(app(TenantContext::class)->tenantId(), $id));
                    }
                    DB::table($table)->whereIn('id', $died)->update(['storage_key' => null, 'status' => 'failed', 'finished_at' => DB::raw('now()'), 'error_reference' => 'E-'.strtoupper(Str::random(8))]);
                    /** @var list<object{id: string, storage_key: string}> $rows */
                    $rows = DB::table($table)->whereRaw($over)->get(['id', 'storage_key'])->all();
                    foreach ($rows as $row) {
                        // The file first: a row that says "expired" must not have one.
                        Storage::disk(config()->string('media.disk'))->delete($row->storage_key);
                        DB::table($table)->where('id', $row->id)->update(['status' => 'expired', 'storage_key' => null]);
                        $removed++;
                    }
                }
            },
        );
        $this->info(sprintf('exports:tidy: %d package(s) removed', $removed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
