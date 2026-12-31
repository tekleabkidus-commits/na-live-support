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
     * day is derived again too. Until it is done the pages say that the numbers are being renewed.
     */
    public function renew(): void
    {
        if ($this->state->get('renewing') === []) {
            return;
        }
        $tenantId = $this->context->tenantId();
        DB::transaction(function () use ($tenantId): void {
            $this->state->forget('months');
            DB::table('reports_aggregates')->where('tenant_id', $tenantId)->delete();
            DB::update("UPDATE report_facts SET bucket = date_trunc('hour', occurred_at, ?) WHERE tenant_id = ? AND bucket <> date_trunc('hour', occurred_at, ?)", [$this->clock->timezone(), $tenantId, $this->clock->timezone()]);
            /** @var list<object{fact: string, bucket: string}> $hours */
            $hours = DB::select('SELECT DISTINCT fact, bucket::text AS bucket FROM report_facts WHERE tenant_id = ?', [$tenantId]);
            $this->aggregator->refresh(array_map(static fn (object $row): array => ['fact' => $row->fact, 'bucket' => $row->bucket], $hours));
            foreach ([ChatDayFacts::TYPE, WidgetDayFacts::TYPE] as $type) {
                $this->touches->addWhere($type, 'SELECT q.i AS id FROM ('.$this->sources->get($type)->allIdsSql().') AS q(i)', [$tenantId]);
                $this->touches->addWhere($type, 'SELECT DISTINCT source_id AS id FROM report_facts WHERE tenant_id = ? AND source_type = ?', [$tenantId, $type]);
            }
            $this->state->forget('renewing');
        });
    }

    /**
     * FR-04: derive one number (or all) again over a range, from the events and the rows behind them.
     *
     * @return int how many objects wait to be derived
     */
    public function rebuild(?string $metric, DateTimeImmutable $from, DateTimeImmutable $until): int
    {
        $types = $metric === null
            ? array_keys(FactSources::MAP)
            : array_values(array_unique(array_map(fn (string $fact): string => $this->catalog->sourceOf($fact), $this->registry->get($metric)->facts())));
        $bounds = [$until->format(DateTimeInterface::ATOM), $from->format(DateTimeInterface::ATOM)];
        $count = 0;
        foreach ($types as $type) {
            $source = $this->sources->get($type);
            $count += $this->touches->addWhere($type, 'SELECT q.i AS id FROM ('.$source->allIdsSql().$source->within().') AS q(i)', [$this->context->tenantId(), ...$bounds]);
            // what is stored in the range although its object is gone
            $count += $this->touches->addWhere($type, 'SELECT DISTINCT source_id AS id FROM report_facts WHERE tenant_id = ? AND source_type = ? AND occurred_at < ?::timestamptz AND occurred_at >= ?::timestamptz', [$this->context->tenantId(), $type, ...$bounds]);
        }

        $this->underWay($count);

        return $count;
    }

    /** Until the projector is through, the pages say that the numbers are being built (E05). */
    private function underWay(int $objects): void
    {
        if ($objects > 0) {
            $this->state->put('rebuilding', ['since_us' => $this->clock->nowUs(), 'objects' => $objects]);
        }
    }
}
