<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\NamesCompany;
use App\Domain\Foundation\Tenancy\EmergencyReadOnly;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Doc 01 FS-03's switch, for one company or for all. While it is on, staff can read and nothing
 * they do is stored; what customers write still arrives.
 *
 * With --all, one company that fails does not stop the others: the command says which, and ends
 * with an error so that nobody believes everything is shut.
 */
final class TenantReadOnly extends Command
{
    use NamesCompany;
    use RunsWithinTenant;

    protected $signature = 'tenant:read-only
        {switch : on or off}
        {company? : The short company id (slug) or the company id}
        {--all : Every company}
        {--reason= : Why; it is written in the audit trail}
        {--by= : Your name, for the audit trail}';

    protected $description = 'Emergency read-only mode: staff can read but change nothing, incoming messages are still kept (Doc 01 FS-03)';

    public function handle(): int
    {
        $switch = $this->argument('switch');
        $all = $this->option('all') === true;

        if (! in_array($switch, ['on', 'off'], true) || $all === ($this->argument('company') !== null)) {
            $this->error($this->copy('read_only_usage'));

            return self::FAILURE;
        }

        $one = $all ? null : $this->company();
        $companies = $all ? $this->everyCompany() : array_filter([$one]);

        if ($companies === []) {
            return self::FAILURE;
        }

        $reason = $this->reason();

        if ($reason === null) {
            return self::FAILURE;
        }

        $failed = 0;
        foreach ($companies as $company) {
            try {
                // Made inside the company: a service keeps the context it was built with (Octane, tests).
                $changed = $this->withinTenant($company->id, fn (): bool => app(EmergencyReadOnly::class)->switch($switch === 'on', $reason, $this->operator()));
                $this->info($this->copy(($changed ? 'read_only_now.' : 'read_only_already.').$switch, ['name' => $company->name]));
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error($this->copy('read_only_failed', ['name' => $company->name]));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<object{id: string, name: string, slug: string}> */
    private function everyCompany(): array
    {
        /** @var list<object{id: string, name: string, slug: string}> $rows */
        $rows = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'tenant:read-only --all company list',
            static fn (): array => DB::connection(PlatformConnection::NAME)->table('tenants')->where('state', '<>', 'archived')->orderBy('id')->get(['id', 'name', 'slug'])->all(),
        );

        return $rows;
    }
}
