<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\FactCatalog;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * FR-03's disclosure, the same words on every surface: what the number is, what counts, on which calendar, what is left
 * out, and which tier it is. Written from the registry entry, so no screen explains a formula of its own.
 */
final class FormulaCard
{
    public function __construct(private readonly MetricRegistry $registry, private readonly FactCatalog $facts, private readonly TenantContext $context) {}

    public function label(Metric $metric): string
    {
        return $this->text('metric.'.$metric->slug().'.label', ['how' => $this->text('how.'.$metric->aggregation)]) ?? $metric->key;
    }

    /** The label with the way of counting where it matters: "First reply time · median · business hours". */
    public function fullLabel(Metric $metric): string
    {
        $parts = [$this->label($metric)];
        if (in_array($metric->aggregation, ['median', 'p90', 'avg'], true) && $metric->unit !== 'score') {
            $parts[] = $this->text('how.'.$metric->aggregation);
        }
        if ($metric->clock === 'business') {
            $parts[] = $this->text('clock.business');
        }

        return implode(' · ', array_filter($parts));
    }

    /** @return array<string, mixed> */
    public function of(Metric $metric, ?ReportRange $range = null, ?ReportRange $before = null): array
    {
        $events = [];
        // EC-04: wherever a number can be cut by team, its disclosure says whose team that is.
        $notes = $metric->live() || ! $metric->allows('team') ? $metric->notes : array_unique([...$metric->notes, 'event_team']);
        foreach ($metric->live() ? [] : $metric->facts() as $fact) {
            $events = [...$events, ...$this->facts->eventsOf($fact)];
        }

        return [
            'key' => $metric->key,
            'version' => $metric->version,
            'label' => $this->label($metric),
            'full_label' => $this->fullLabel($metric),
            'sentence' => $this->text('metric.'.$metric->slug().'.formula') ?? '',
            'counts' => $this->text('metric.'.$metric->slug().'.counts'),
            'aggregation' => $metric->live() ? $this->text('tier.now') : $this->text('how_sentence.'.$metric->aggregation),
            'unit' => $metric->unit,
            'clock' => $metric->clock,
            'clock_text' => $metric->clock === null ? null : $this->text('clock_sentence.'.$metric->clock),
            'calendars' => $metric->clock === 'business' && $range !== null ? $this->calendars($range, $before) : null,
            'other_clock' => $metric->otherClock === null ? null : ['key' => $metric->otherClock, 'label' => $this->text($metric->clock === 'business' ? 'clock.calendar' : 'clock.business')],
            'excluded' => $this->text('excluded'),
            'notes' => array_values(array_filter(array_map(fn (string $note): ?string => $this->text('note.'.$note), $notes))),
            'tier' => $metric->tier,
            'tier_text' => $this->text('tier.'.$metric->tier),
            'per_agent' => $metric->privacy === 'per_agent',
            'of' => $metric->per === null ? null : $this->text('metric.'.$metric->slug().'.of'),
            'per' => $metric->per === null ? null : $this->text('metric.'.$metric->slug().'.per'),
            // BR-06: the name of the one list behind a number whose second side is no list of things.
            'list' => in_array($metric->kind, Metric::ONE_LIST, true) ? $this->text('metric.team_utilisation.of') : null,
            'sources' => array_values(array_unique($events)),
            'dimensions' => $metric->dimensions,
            'companions' => array_map(fn (string $key): array => ['key' => $key, 'label' => $this->fullLabel($this->registry->get($key))], $metric->companions),
            'replaced_by' => $metric->replacedBy,
        ];
    }

    /**
     * EC-09: which business calendars counted in the range and in the one it is compared with. `changed` is filled only
     * where a recorded change lies between the two: then the hours before and after can be said for sure.
     *
     * @return array{now: list<array{name: string, hours: string}>, before: list<array{name: string, hours: string}>, differ: bool, changed: ?array{name: string, at: string, from: string, to: string}}
     */
    private function calendars(ReportRange $range, ?ReportRange $before): array
    {
        $now = $this->inForce($range);
        $then = $before === null ? [] : $this->inForce($before);
        $differ = $before !== null && array_column($now, 'id') !== array_column($then, 'id');
        $changed = null;
        if ($differ) {
            foreach ($now as $new) {
                foreach ($then as $old) {
                    if ($new['calendar'] === $old['calendar'] && $new['hours'] !== $old['hours']) {
                        $changed = ['name' => $new['name'], 'at' => $new['began'], 'from' => $old['hours'], 'to' => $new['hours']];
                    }
                }
            }
        }

        return ['now' => $this->named($now), 'before' => $this->named($then), 'differ' => $differ, 'changed' => $changed];
    }

    /**
     * @param  list<array{id: string, calendar: string, name: string, hours: string, began: string}>  $calendars
     * @return list<array{name: string, hours: string}>
     */
    private function named(array $calendars): array
    {
        return array_values(array_unique(array_map(static fn (array $one): array => ['name' => $one['name'], 'hours' => $one['hours']], $calendars), SORT_REGULAR));
    }

    /** @return list<array{id: string, calendar: string, name: string, hours: string, began: string}> */
    private function inForce(ReportRange $range): array
    {
        /** @var list<object{id: string, calendar_id: string, name: string, snapshot: string, began_at: string}> $rows */
        $rows = DB::select("SELECT r.id, r.calendar_id, r.name, r.snapshot, r.began_at FROM report_calendars r
              WHERE r.tenant_id = ? AND r.began_at < ?::timestamptz AND (r.snapshot->'serves'->>'active')::boolean AND ((r.snapshot->'serves'->>'company')::boolean OR r.snapshot->'serves'->>'department' IS NOT NULL)
                AND NOT EXISTS (SELECT 1 FROM report_calendars n WHERE n.tenant_id = r.tenant_id AND n.calendar_id = r.calendar_id AND n.began_at > r.began_at AND n.began_at <= ?::timestamptz)
              ORDER BY (r.snapshot->'serves'->>'company')::boolean DESC, r.name, r.began_at LIMIT 4",
            [$this->context->tenantId(), $range->end->format(DateTimeInterface::ATOM), $range->start->format(DateTimeInterface::ATOM)]);

        return array_map(fn (object $row): array => ['id' => $row->id, 'calendar' => $row->calendar_id, 'name' => $row->name, 'hours' => $this->hours(Cast::map($row->snapshot)), 'began' => (new \DateTimeImmutable($row->began_at))->setTimezone($range->zone)->format('Y-m-d')], $rows);
    }

    /**
     * "08:00–22:00 (every day)" — the plain form of a week; days with other hours are named one by one.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function hours(array $snapshot): string
    {
        $byHours = [];
        foreach (Cast::map($snapshot['weekdays'] ?? null) as $day => $spans) {
            $text = [];
            foreach (is_array($spans) ? $spans : [] as $span) {
                if (is_array($span)) {
                    $text[] = Cast::str($span['open'] ?? null).'–'.Cast::str($span['close'] ?? null);
                }
            }
            if ($text !== []) {
                $byHours[implode(', ', $text)][] = (int) $day;
            }
        }
        $parts = [];
        foreach ($byHours as $hours => $days) {
            $parts[] = $hours.' ('.(count($days) === 7 ? $this->text('days.all') : implode(', ', array_map(fn (int $day): string => $this->text('days.'.$day) ?? (string) $day, $days))).')';
        }

        return $parts === [] ? ($this->text('days.closed') ?? '') : implode(' · ', $parts);
    }

    /** @param array<string, string|null> $with */
    private function text(string $key, array $with = []): ?string
    {
        $text = __('reports.'.$key, array_filter($with, is_string(...)));

        return is_string($text) && $text !== 'reports.'.$key ? $text : null;
    }
}
