<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Registry\FactCatalog;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Sources\ChatDayFacts;
use App\Domain\Reports\Sources\FactSources;
use App\Domain\Reports\Sources\WidgetDayFacts;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The first filling of a company's report store from the history it already has, and FR-04's rebuild of one number over
 * one range. Both only name what must be derived again: the projector does the work, so nothing is counted in two ways.
 */
final class Filler
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Touches $touches,
        private readonly FactSources $sources,
        private readonly FactCatalog $catalog,
        private readonly MetricRegistry $registry,
        private readonly ReportState $state,
        private readonly ReportClock $clock,
        private readonly Witness $witness,
        private readonly Aggregator $aggregator,
        private readonly Turn $turn,
    ) {}

    public function filled(): bool
    {
        return $this->state->get('filled') !== [];
    }

    /** @return int how many objects wait to be derived */
    public function fill(): int
    {
        /** @var object{id: string} $calendar */
        foreach (DB::select('SELECT id FROM business_calendars WHERE tenant_id = ?', [$this->context->tenantId()]) as $calendar) {
            $this->witness->calendar($calendar->id, null);
        }
        $count = 0;
        foreach (array_keys(FactSources::MAP) as $type) {
            $count += $this->touches->addWhere($type, 'SELECT q.i AS id FROM ('.$this->sources->get($type)->allIdsSql().') AS q(i)', [$this->context->tenantId()]);
        }
        $this->state->put('filled', ['at_us' => $this->clock->nowUs(), 'objects' => $count]);
        $this->underWay($count);

        return $count;
    }

    /** The company chose another time zone: a day is another stretch of time now. The next run of the projection renews all buckets. */
    public function moveClock(): void
    {
        $this->state->put('renewing', ['since_us' => $this->clock->nowUs()]);
    }

    /**
     * Throws the buckets away and builds them again from the facts, in the time zone of today; what is counted per local
     * day is derived again too. Until it is done the pages say that the numbers are being renewed. Buckets from before the
     * event history have no facts behind them any more and stay as they were built.
     */
    public function renew(): void
    {
        if ($this->state->get('renewing') === []) {
            return;
        }
        $tenantId = $this->context->tenantId();
        DB::transaction(function () use ($tenantId): void {
            $this->turn->take();
            $this->state->forget('renewing'); // first: a zone that is chosen while we work asks for another run, and must not be forgotten with this one
            $zone = $this->clock->timezone();
            // The first whole month, in the new zone, whose facts are all there. The months themselves are summed again from the days.
            /** @var object{at: string} $first */
            $first = DB::selectOne("SELECT date_trunc('month', 'epoch'::timestamptz + ? * interval '1 microsecond' + interval '32 days', ?)::text AS at", [$this->clock->historyBeginsUs(), $zone]);
            $this->state->forget('months');
            DB::delete("DELETE FROM reports_aggregates WHERE tenant_id = ? AND (grain = 'month' OR bucket >= ?::timestamptz)", [$tenantId, $first->at]);
            DB::update("UPDATE report_facts SET bucket = date_trunc('hour', occurred_at, ?) WHERE tenant_id = ? AND occurred_at >= ?::timestamptz AND bucket <> date_trunc('hour', occurred_at, ?)", [$zone, $tenantId, $first->at, $zone]);
            foreach ($this->catalog->all() as $fact) { // one after the other: thirteen months of hours are too many to hold at once
                /** @var list<object{bucket: string}> $hours */
                $hours = DB::select('SELECT DISTINCT bucket::text AS bucket FROM report_facts WHERE tenant_id = ? AND fact = ? AND occurred_at >= ?::timestamptz', [$tenantId, $fact, $first->at]);
                $this->aggregator->refresh(array_map(static fn (object $row): array => ['fact' => $fact, 'bucket' => $row->bucket], $hours));
            }
            foreach ([ChatDayFacts::TYPE, WidgetDayFacts::TYPE] as $type) {
                $this->touches->addWhere($type, 'SELECT q.i AS id FROM ('.$this->sources->get($type)->allIdsSql().') AS q(i)', [$tenantId]);
                $this->touches->addWhere($type, 'SELECT DISTINCT source_id AS id FROM report_facts WHERE tenant_id = ? AND source_type = ?', [$tenantId, $type]);
            }
        });
    }

    /**
     * FR-04, AC-10: derive one number (or all) again over a range, from the events and the rows behind them, and build
     * its buckets anew whether or not a fact changed. A range that begins before the event history begins with it.
     *
     * @return int how many objects wait to be derived
     */
    public function rebuild(?string $metric, DateTimeImmutable $from, DateTimeImmutable $until): int
    {
        $from = max($from, new DateTimeImmutable('@'.intdiv($this->clock->historyBeginsUs(), 1_000_000)));
        if ($from >= $until) {
            return 0;
        }
        $types = $metric === null
            ? array_keys(FactSources::MAP)
            : array_values(array_unique(array_map(fn (string $fact): string => $this->catalog->sourceOf($fact), $this->registry->get($metric)->facts())));
        $bounds = [$until->format(DateTimeInterface::ATOM), $from->format(DateTimeInterface::ATOM)];
        // Every stored row of the range is taken for wrong until it has been derived again, whatever it says of itself. Before the
        // objects are named: the projector may take one at once, and would find nothing to correct.
        $facts = $metric === null ? $this->catalog->all() : $this->registry->get($metric)->facts();
        DB::update("UPDATE report_facts SET row_hash = '' WHERE tenant_id = ? AND fact = ANY(?::text[]) AND occurred_at < ?::timestamptz AND occurred_at >= ?::timestamptz", [$this->context->tenantId(), '{'.implode(',', $facts).'}', ...$bounds]);

        $count = 0;
        foreach ($types as $type) {
            $source = $this->sources->get($type);
            $count += $this->touches->addWhere($type, 'SELECT q.i AS id FROM ('.$source->allIdsSql().$source->within().') AS q(i)', [$this->context->tenantId(), ...$bounds]);
            // what is stored in the range although its object is gone
            $count += $this->touches->addWhere($type, 'SELECT DISTINCT source_id AS id FROM report_facts WHERE tenant_id = ? AND source_type = ? AND occurred_at < ?::timestamptz AND occurred_at >= ?::timestamptz', [$this->context->tenantId(), $type, ...$bounds]);
        }
        $this->buckets($facts, ...$bounds);
        $this->underWay($count);

        return $count;
    }

    /**
     * Every bucket of these facts in the range, built again from the facts that are stored.
     *
     * @param  list<string>  $facts
     */
    private function buckets(array $facts, string $until, string $from): void
    {
        foreach ($facts as $fact) {
            DB::transaction(function () use ($fact, $until, $from): void {
                $this->turn->take();
                $this->aggregator->anew($fact, $from, $until);
            });
        }
    }

    /** Until the projector is through, the pages say that the numbers are being built (E05). */
    private function underWay(int $objects): void
    {
        if ($objects > 0) {
            $this->state->put('rebuilding', ['since_us' => $this->clock->nowUs(), 'objects' => $objects]);
        }
    }
}
