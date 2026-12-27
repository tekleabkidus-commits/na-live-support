<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\Supervisor\DailyDigest;
use App\Domain\Ai\Supervisor\QaPrescore;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 09 FR-17 (S09 step 11): the daily supervisor pass — QA pre-score sample + the localized digest per manager, per tenant. */
final class AiSupervisorDaily extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'ai:supervisor-daily';

    protected $description = 'Doc 09 FR-17 daily: qa_prescore (sampled, advisory) + daily_digest (6 bullets, per manager scope, localized)';

    public function handle(): int
    {
        $scored = 0;
        $digests = 0;
        $failed = $this->visitActiveTenants(
            'Doc 09 FR-17 daily supervisor: every active tenant',
            'SELECT id FROM tenants',
            function () use (&$scored, &$digests): void {
                $scored += app(QaPrescore::class)->run()['scored'];
                $digests += count(app(DailyDigest::class)->run()['digests']);
            },
        );
        $this->info(sprintf('ai:supervisor-daily: %d ticket(s) pre-scored, %d digest(s) written', $scored, $digests));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
