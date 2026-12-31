<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * An answer of PanelReader as rows and columns. Nothing is calculated here: a cell of the file is the value of the same cell
 * on the page (BR-01), and a column carries the dictionary key it came from (R-05).
 */
final class PanelTables
{
    public function __construct(private readonly ExportWords $words) {}

    /**
     * The key figures: one line for the period, one for the period it is compared with, one column for each number.
     *
     * @param  list<array<string, mixed>>  $panels  KPI cards that have an answer
     */
    public function cards(array $panels): FileTable
    {
        $columns = ['period' => new FileColumn('period', $this->words->say('file.period'))];
        $now = [$this->words->say('file.this_period')];
        $before = [$this->words->say('file.earlier_period')];
        $change = [$this->words->say('file.change')];
        $compared = false;
        foreach ($panels as $panel) {
            foreach ($this->heads($panel) as $head) {
                $key = Cast::str($head['key'] ?? null) ?? '';
                if (isset($columns[$key])) {
                    continue; // a companion that also has a card of its own stands once
                }
                $columns[$key] = $this->column($head);
                $now[] = $this->value($head['total'] ?? null);
                $before[] = $this->value($head['before'] ?? null);
                $change[] = $this->change($head['delta'] ?? null);
                $compared = $compared || ($head['before'] ?? null) !== null;
            }
        }
        $rows = $compared ? [$now, $before] : [$now];

        return new FileTable(array_values($columns), static fn (): array => $rows);
    }

    /** @param array<string, mixed> $panel an answer whose state is ok or empty */
    public function of(array $panel): FileTable
    {
        return match (Cast::str($panel['type'] ?? null)) {
            'kpi_card' => $this->cards([$panel]),
            'line' => $this->line($panel),
            'heatmap' => $this->heatmap($panel),
            default => $this->rows($panel),
        };
    }

    /**
     * Over time. Without a dimension each number has a column; cut by a dimension the names stand in a column of their own,
     * so that a pivot can be made of it.
     *
     * @param  array<string, mixed>  $panel
     */
    private function line(array $panel): FileTable
    {
        $grain = Cast::str($panel['grain'] ?? null);
        $buckets = [];
        foreach (is_array($panel['buckets'] ?? null) ? $panel['buckets'] : [] as $bucket) {
            $bucket = Cast::map($bucket);
            $buckets[] = [CarbonImmutable::parse(Cast::str($bucket['at'] ?? null) ?? 'now'), Cast::str($bucket['twice'] ?? null)];
        }
        $hours = $grain === 'hour' && $buckets !== [] && $this->haveHours($buckets);
        $time = new FileColumn('time', $this->words->say('file.time.'.($hours ? 'hour' : ($grain === 'hour' || $grain === null ? 'day' : $grain))), $hours ? 'datetime' : 'date');
        $heads = [];
        foreach ($this->heads($panel) as $head) {
            $heads[Cast::str($head['key'] ?? null) ?? ''] = $head;
        }
        $series = array_map(Cast::map(...), array_values(is_array($panel['series'] ?? null) ? $panel['series'] : []));
        $by = Cast::strings($panel['by'] ?? []);

        if ($by === []) {
            $columns = [$time];
            $values = [];
            foreach ($series as $line) {
                $key = Cast::str($line['metric'] ?? null) ?? '';
                $earlier = ($line['earlier'] ?? false) === true;
                $column = $this->column($heads[$key] ?? ['key' => $key, 'label' => $key]);
                $columns[] = $earlier ? new FileColumn($key.':before', $column->label.' · '.$this->words->say('file.earlier_period'), $column->type) : $column;
                $values[] = array_values(is_array($line['values'] ?? null) ? $line['values'] : []);
            }

            return new FileTable($columns, static function () use ($buckets, $values): iterable {
                foreach ($buckets as $i => [$at]) {
                    yield [$at, ...array_map(static fn (array $line): ?float => Cast::number($line[$i] ?? null), $values)];
                }
            });
        }

        $columns = [$time, new FileColumn($by[0], $this->words->dimension($by[0])), ...array_values(array_map($this->column(...), $heads))];
        $groups = [];
        foreach ($series as $line) {
            $id = Cast::str($line['group'] ?? null) ?? '';
            $groups[$id]['label'] = $this->name($line);
            $groups[$id]['values'][Cast::str($line['metric'] ?? null) ?? ''] = array_values(is_array($line['values'] ?? null) ? $line['values'] : []);
        }
        $keys = array_keys($heads);

        return new FileTable($columns, static function () use ($buckets, $groups, $keys): iterable {
            foreach ($groups as $group) {
                foreach ($buckets as $i => [$at]) {
                    yield [$at, $group['label'], ...array_map(static fn (string $key): ?float => Cast::number($group['values'][$key][$i] ?? null), $keys)];
                }
            }
        });
    }

    /** @param array<string, mixed> $panel */
    private function rows(array $panel): FileTable
    {
        $by = Cast::strings($panel['by'] ?? []);
        $heads = $this->heads($panel);
        $compared = ($panel['before'] ?? null) !== null;
        $columns = array_map(fn (string $dimension): FileColumn => new FileColumn($dimension, $this->words->dimension($dimension)), $by);
        foreach ($heads as $head) {
            $columns[] = $column = $this->column($head);
            if ($compared) {
                $columns[] = new FileColumn($column->key.':change', $column->label.' · '.$this->words->say(($head['unit'] ?? null) === 'percent' ? 'file.change_points' : 'file.change_percent'), 'ratio');
            }
        }
        $rows = [];
        foreach (is_array($panel['rows'] ?? null) ? $panel['rows'] : [] as $row) {
            $row = Cast::map($row);
            $line = [];
            foreach (is_array($row['group'] ?? null) ? $row['group'] : [] as $group) {
                $line[] = $this->name(Cast::map($group));
            }
            $cells = Cast::map($row['cells'] ?? null);
            foreach ($heads as $head) {
                $cell = Cast::map($cells[Cast::str($head['key'] ?? null) ?? ''] ?? null);
                $line[] = $this->value($cell);
                if ($compared) {
                    $line[] = $this->change($cell['delta'] ?? null);
                }
            }
            $rows[] = $line;
        }
        if (($panel['type'] ?? null) === 'table' && $rows !== []) {
            $total = [$this->words->say('file.total'), ...array_fill(0, max(0, count($by) - 1), '')];
            foreach ($heads as $head) {
                $total[] = $this->value($head['total'] ?? null);
                if ($compared) {
                    $total[] = $this->change($head['delta'] ?? null);
                }
            }
            $rows[] = $total;
        }

        return new FileTable($columns, static fn (): array => $rows);
    }

    /** @param array<string, mixed> $panel */
    private function heatmap(array $panel): FileTable
    {
        $head = $this->heads($panel)[0] ?? [];
        $rows = [];
        foreach (is_array($panel['cells'] ?? null) ? $panel['cells'] : [] as $cell) {
            $cell = Cast::map($cell);
            $rows[] = [Cast::int($cell['weekday'] ?? null), $this->words->say('weekday.'.Cast::int($cell['weekday'] ?? null)), sprintf('%02d:00', Cast::int($cell['hour'] ?? null)), $this->value($cell)];
        }

        return new FileTable([
            new FileColumn('weekday', $this->words->say('file.weekday_number'), 'count'), new FileColumn('weekday_name', $this->words->say('file.weekday')),
            new FileColumn('hour', $this->words->say('file.hour')), $this->column($head),
        ], static fn (): array => $rows);
    }

    /** @param array<string, mixed> $head */
    private function column(array $head): FileColumn
    {
        $unit = Cast::str($head['unit'] ?? null) ?? 'count';
        $label = Cast::str($head['full_label'] ?? null) ?? Cast::str($head['label'] ?? null) ?? '';
        $suffix = match ($unit) {
            'seconds' => $this->words->say('file.unit.seconds'),
            'percent' => '%',
            'money' => Cast::str($head['currency'] ?? null) ?? '',
            default => '',
        };
        $type = match ($unit) {
            'seconds', 'percent', 'score', 'money' => $unit,
            'ratio', 'times' => 'ratio',
            default => 'count',
        };

        return new FileColumn(Cast::str($head['key'] ?? null) ?? '', $suffix === '' ? $label : "{$label} ({$suffix})", $type);
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return list<array<string, mixed>>
     */
    private function heads(array $panel): array
    {
        return array_map(Cast::map(...), array_values(is_array($panel['metrics'] ?? null) ? $panel['metrics'] : []));
    }

    /** @param array<string, mixed> $who */
    private function name(array $who): string
    {
        return (Cast::str($who['label'] ?? null) ?? '').(($who['deleted'] ?? false) === true ? ' '.$this->words->say('file.deleted') : '');
    }

    private function value(mixed $cell): ?float
    {
        return Cast::number(Cast::map($cell)['value'] ?? null);
    }

    private function change(mixed $delta): float|string|null
    {
        $delta = Cast::map($delta);

        return ($delta['kind'] ?? null) === 'new' ? $this->words->say('file.new') : Cast::number($delta['value'] ?? null);
    }

    /** @param non-empty-list<array{0: DateTimeImmutable, 1: ?string}> $buckets */
    private function haveHours(array $buckets): bool
    {
        foreach ($buckets as [$at]) {
            if ($at->format('H:i') !== '00:00') {
                return true;
            }
        }

        return false;
    }
}
