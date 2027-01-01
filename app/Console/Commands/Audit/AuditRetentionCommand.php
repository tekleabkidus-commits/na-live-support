<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Retention\AuditRetention;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Doc 17 FR-10. By hand it needs `--force`, because it deletes for good; `--dry-run` only counts.
 * The schedule runs it only with AUDIT_RETENTION_SCHEDULED=true.
 */
final class AuditRetentionCommand extends Command
{
    protected $signature = 'audit:retention {--dry-run : count what would go and delete nothing} {--force : delete, also when the schedule is switched off}';

    protected $description = 'Remove audit entries that are past the retention period, except held ones (Doc 17 FR-10)';

    public function handle(AuditRetention $retention): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $this->option('force') && ! config()->boolean('audit.retention.scheduled')) {
            $this->warn('audit:retention is switched off, so this only counts. Nothing was deleted. See docs/runbooks/retention-switches.md');
            $dryRun = true;
        }
        $months = $retention->run(CarbonImmutable::now('UTC'), $dryRun);
        foreach ($months as $month) {
            $this->line(sprintf('  entries before %s: %d %s, %d held', $month['month_end'], $month['removed'], $dryRun ? 'would go' : 'removed', $month['kept']));
            foreach ($month['refused'] as $tenantId) {
                $this->error(sprintf('  company %s: this month does not check out, so nothing of it was removed. See docs/runbooks/audit-mismatch.md', $tenantId));
            }
        }
        $this->info(sprintf('audit:retention: %d month(s)%s', count($months), $dryRun ? ', nothing deleted' : ''));

        return array_merge(...array_column($months, 'refused')) === [] ? self::SUCCESS : self::FAILURE;
    }
}
