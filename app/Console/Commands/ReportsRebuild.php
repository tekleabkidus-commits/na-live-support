<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Registry\MetricUnknown;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\Touches;
use App\Support\Tenancy\RunsWithinTenant;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;

/**
 * Doc 15 FR-04, T-06, AC-10: `reports:rebuild {metric} {range}` — one number, or all, worked out again from the events over
 * a stretch of days. For the operator; docs/RUNBOOK-REPORTS.md says when. It can be stopped and started again at any time.
 */
final class ReportsRebuild extends Command
{
    use RunsWithinTenant;

    protected $signature = 'reports:rebuild
        {metric : the key of a number, such as tickets.frt_bh.median, or "all"}
        {range : a month (2026-12), a day (2026-12-24) or two days (2026-12-01..2026-12-31), in the company\'s time zone}
        {--tenant= : the tenant id}';

    protected $description = 'Doc 15 T-06: works one number out again from the events, over a range';

    public function handle(MetricRegistry $registry): int
    {
        $tenant = $this->option('tenant');
        if (! is_string($tenant) || $tenant === '') {
            $this->error('Say which company with --tenant=…');

            return self::INVALID;
        }
        $metric = (string) $this->argument('metric');
        $range = (string) $this->argument('range');
        if ($metric !== 'all') {
            try {
                if ($registry->get($metric)->live()) {
                    $this->error(sprintf('"%s" is a live number; it has no history to work out again.', $metric));

                    return self::INVALID;
                }
            } catch (MetricUnknown) {
                $this->error(sprintf('There is no number "%s" in the dictionary.', $metric));

                return self::INVALID;
            }
        }

        return $this->withinTenant($tenant, function () use ($metric, $range): int {
            $stretch = $this->stretch($range, new DateTimeZone(app(ReportClock::class)->timezone()));
            if ($stretch === null) {
                $this->error('The range is a month (2026-12), a day (2026-12-24) or two days (2026-12-01..2026-12-31).');

                return self::INVALID;
            }
            $begun = microtime(true);
            $objects = app(Filler::class)->rebuild($metric === 'all' ? null : $metric, ...$stretch);
            $this->info(sprintf('%d objects to look at again', $objects));
            while (true) {
                $done = app(Projector::class)->drain(20);
                $left = app(Touches::class)->ready();
                $this->line(sprintf('  %d left', $left));
                if ($left === 0) {
                    break;
                }
                if ($done === 0) {
                    sleep(1); // another run is counting at this moment: it has our objects too
                }
            }
            app(Projector::class)->drain(1); // the run that finds nothing left ends the rebuild
            $this->info(sprintf('Done in %.1f seconds. The badge on the pages comes back with the next check: reports:check --tenant=…', microtime(true) - $begun));

            return self::SUCCESS;
        });
    }

    /** @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null from … until, the last day included */
    private function stretch(string $range, DateTimeZone $zone): ?array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $range) === 1) {
            $from = new DateTimeImmutable($range.'-01', $zone);

            return [$from, $from->modify('+1 month')];
        }
        $days = explode('..', $range, 2);
        $out = [];
        foreach ([$days[0], $days[1] ?? $days[0]] as $day) {
            $at = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
            if ($at === false || $at->format('Y-m-d') !== $day) {
                return null;
            }
            $out[] = $at;
        }

        return $out[1] < $out[0] ? null : [$out[0], $out[1]->modify('+1 day')];
    }
}
