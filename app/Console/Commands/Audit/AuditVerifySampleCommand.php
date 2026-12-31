<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Chain\MismatchAlarm;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Doc 17 FR-12, NFR-03, R-04: every night, for every company, yesterday and a random share of its
 * sealed days (at least 5%). A chain that nobody checks proves nothing.
 *
 * Companies are walked in random order, so that a night that runs out of time does not leave out
 * the same ones each night.
 */
final class AuditVerifySampleCommand extends Command
{
    protected $signature = 'audit:verify-sample';

    protected $description = 'Check yesterday and a random sample of sealed audit days of every company (Doc 17 FR-12)';

    public function handle(ChainVerifier $verifier, MismatchAlarm $alarm): int
    {
        $stop = now()->addMinutes(config()->integer('audit.verify.max_minutes'));
        $share = max(5, config()->integer('audit.verify.sample_percent'));
        /** @var list<object{tenant_id: string, days: string}> $companies */
        $companies = PlatformConnection::run(PlatformActor::AuditChain, 'sample of sealed audit days', static fn (): array => DB::connection(PlatformConnection::NAME)->select('
            SELECT tenant_id, json_agg(day ORDER BY day) AS days FROM (
                SELECT tenant_id, day::text, row_number() OVER (PARTITION BY tenant_id ORDER BY random()) AS n, count(*) OVER (PARTITION BY tenant_id) AS total,
                       max(day) OVER (PARTITION BY tenant_id) = day AS newest
                FROM audit_day_seals) s
            WHERE newest OR n <= ceil(total * ? / 100.0)
            GROUP BY tenant_id ORDER BY random()', [$share]));

        $days = $broken = $left = 0;
        foreach ($companies as $company) {
            if (now()->greaterThan($stop)) {
                $left++;

                continue;
            }
            /** @var non-empty-list<string> $sample */
            $sample = json_decode($company->days, true, 4, JSON_THROW_ON_ERROR);
            $report = $verifier->verify($company->tenant_id, $sample[0], $sample[count($sample) - 1], 'nightly', $sample);
            $days += count($report['days']);
            $broken += $alarm->raiseIfBroken($report) ? 1 : 0;
        }
        if ($left > 0) {
            Log::error('the nightly audit check ran out of time', ['metric' => 'audit.sample_incomplete', 'companies_left' => $left]);
        }
        $this->info(sprintf('audit:verify-sample: %d company(ies), %d day(s), %d with a mismatch, %d left out', count($companies) - $left, $days, $broken, $left));

        return $broken + $left === 0 ? self::SUCCESS : self::FAILURE;
    }
}
