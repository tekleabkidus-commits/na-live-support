<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Sla\Timers\SlaTimerSweep;
use App\Support\Operations\RunsAlone;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Doc 12 FR-10/NFR-02 — the 1-minute SLA sweep (the T-03 posture); --rebuild
 * is FS-02's recovery arm (late-not-early, flagged late_fired).
 */
final class SlaTimersSweep extends Command
{
    use RunsAlone;

    protected $signature = 'sla:timers-sweep {--limit=200 : due candidates per pass} {--rebuild : restore candidates from row truth (FS-02)}';

    protected $description = 'Sweep due SLA warning/breach timers (Doc 12 FR-10/T-04)';

    /**
     * `--rebuild` is a repair by hand: it only puts candidates back from the rows, and must never be skipped.
     * Beside the sweep it does no harm: it sends no event and marks nothing as warned or breached, so at
     * worst the next sweep looks once more at a clock that was told already.
     */
    protected function mustRunAlone(InputInterface $input): bool
    {
        return ! (bool) $input->getOption('rebuild');
    }

    public function handle(SlaTimerSweep $sweep): int
    {
        if ((bool) $this->option('rebuild')) {
            $this->info(sprintf('rebuilt %d candidates from row truth (FS-02)', $sweep->rebuild()));

            return self::SUCCESS;
        }
        $result = $sweep->sweep((int) $this->option('limit'));
        $this->info(sprintf('warned %d, breached %d, dropped %d stale', $result['warned'], $result['breached'], $result['dropped']));
        if ($result['failed'] > 0) {
            $this->error(sprintf('%d timers failed and stay due (see the log: sla.timer_failed)', $result['failed']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
