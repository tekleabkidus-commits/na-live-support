<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Chain\AuditChain;
use App\Jobs\Audit\AdvanceAuditChain;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every minute: a job for each company that has entries to link or days to seal (Doc 17 FR-12,
 * NFR-03). A deadline check on rows, not a poll of a queue: the waiting list is a table, and the
 * chain may lag a minute behind the action because nothing waits for it.
 */
final class AuditChainCommand extends Command
{
    protected $signature = 'audit:chain {--now : link and seal in this process instead of on the queue}';

    protected $description = 'Link new audit entries and seal closed days, company by company (Doc 17 FR-12)';

    public function handle(AuditChain $chain): int
    {
        /** @var list<object{id: string}> $companies */
        $companies = PlatformConnection::run(PlatformActor::AuditChain, 'companies with audit work', static fn (): array => DB::connection(PlatformConnection::NAME)->select("
            SELECT t.id FROM tenants t
            WHERE EXISTS (SELECT 1 FROM audit_chain_pending p WHERE p.tenant_id = t.id)
               OR NOT EXISTS (SELECT 1 FROM audit_day_seals s WHERE s.tenant_id = t.id AND s.day = (now() AT TIME ZONE 'UTC')::date - 1)
                  AND ((t.created_at AT TIME ZONE 'UTC')::date < (now() AT TIME ZONE 'UTC')::date
                       OR EXISTS (SELECT 1 FROM audit_log a WHERE a.tenant_id = t.id) AND NOT EXISTS (SELECT 1 FROM audit_chain c WHERE c.tenant_id = t.id)) -- made today, before the chain began
            ORDER BY t.id"));

        foreach ($companies as $company) {
            if ($this->option('now')) {
                $done = $chain->advance($company->id);
                $this->line(sprintf('%s: %d linked, %d day(s) sealed%s', $company->id, $done['linked'], $done['sealed'], $done['busy'] ? ', another run has it' : ''));
            } else {
                AdvanceAuditChain::dispatch($company->id);
            }
        }
        $this->info(sprintf('audit:chain: %d company lane(s)', count($companies)));

        return self::SUCCESS;
    }
}
