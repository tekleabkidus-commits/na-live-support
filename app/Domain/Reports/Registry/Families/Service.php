<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/** FR-02 SLA. The clock is Doc 12's library; here its results are counted, never calculated again (§3). */
final class Service
{
    public static function write(MetricBook $book): void
    {
        $by = [...Dimensions::TICKET, 'policy', 'stage'];
        $ended = new Measure('sla.met');

        $book->rate('sla.attainment', 'sla', $ended, new Measure('sla.breached'), $by, 'up', notes: ['sla_clock'], kind: 'share');
        $book->count('sla.met', 'sla', 'sla.met', $by, better: 'up', splits: 'stage');
        $book->count('sla.breaches', 'sla', 'sla.breached', $by, better: 'down', splits: 'stage');
        $book->duration('sla.time_to_breach', 'sla', 'sla.time_to_breach', $by, ops: ['median', 'p90'], better: 'up');
        $book->count('sla.warnings', 'sla', 'sla.warned', $by, splits: 'stage');
        $book->rate('sla.save_rate', 'sla', new Measure('sla.warning_ended', where: ['saved' => true]), new Measure('sla.warning_ended'), $by, 'up');
        $book->rate('sla.pause_share', 'sla', new Measure('sla.held', 'sum'), new Measure('sla.elapsed', 'sum'), $by, 'none');
        $book->count('sla.pause_time', 'sla', 'sla.paused', [...$by, 'reason'], splits: 'reason', op: 'sum', unit: 'seconds');
    }
}
