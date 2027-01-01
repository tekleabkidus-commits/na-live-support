<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Sources\FactSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Doc 15 T-02: takes touched objects, derives their facts and brings the buckets up to date — all in one transaction per
 * batch, so a run that is cut leaves the touches where they were. One run at a time per company: two runs that build the
 * same bucket from two snapshots would lose one of them.
 */
final class Projector
{
    private const BATCH = 200;

    public function __construct(
        private readonly Touches $touches,
        private readonly FactSources $sources,
        private readonly FactWriter $writer,
        private readonly Aggregator $aggregator,
        private readonly ReportClock $clock,
        private readonly ReportState $state,
        private readonly Turn $turn,
    ) {}

    /** @return int how many objects were derived */
    public function drain(int $seconds = 50): int
    {
        $until = hrtime(true) + $seconds * 1_000_000_000;
        $done = 0;
        do {
            $batch = DB::transaction(fn (): ?int => $this->batch());
            $done += (int) $batch;
        } while ($batch !== null && $batch > 0 && hrtime(true) < $until);

        return $done;
    }

    /** Null when another run holds the company. */
    private function batch(): ?int
    {
        if (! $this->turn->taken()) {
            return null;
        }
        $taken = $this->touches->take(self::BATCH);
        if ($taken === []) {
            if ($this->state->get('rebuilding') !== [] && $this->touches->ready() === 0) {
                $this->state->forget('rebuilding');
                $this->state->put('settled', ['at_us' => $this->clock->nowUs()]); // the badge comes back with the next check (FS-01)
            }

            return 0;
        }

        $this->sources->forget();
        $horizon = $this->clock->historyBeginsUs();
        $changed = $finished = [];
        foreach ($taken as $touch) {
            try {
                // Its own savepoint: one object that cannot be derived never holds back the others (FS-05).
                $buckets = DB::transaction(fn (): array => $this->writer->replace($touch->source_type, $touch->source_id, $this->sources->get($touch->source_type)->facts($touch->source_id), $horizon));
                $finished[] = $touch->id;
                foreach ($buckets as $bucket) {
                    $changed[$bucket['fact'].'|'.$bucket['bucket']] = $bucket;
                }
            } catch (Throwable $e) {
                $this->touches->failed($touch->id, $touch->failures);
                Log::error('reports: an object could not be counted', ['metric' => 'reports.projection_failed', 'source' => $touch->source_type, 'source_id' => $touch->source_id, 'failures' => $touch->failures + 1, 'exception' => $e::class, 'error' => $e->getMessage()]);
            }
        }
        $this->aggregator->refresh(array_values($changed));
        $this->touches->done($finished);
        $this->state->put('projected', ['at_us' => $this->clock->nowUs()]);

        return count($taken);
    }
}
