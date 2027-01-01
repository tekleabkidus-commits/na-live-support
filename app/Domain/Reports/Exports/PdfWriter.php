<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Support\Cast;
use DateTimeImmutable;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

/**
 * The drawn snapshot (B5-I02): stamp, watermark, key figures, charts and tables. dompdf with remote loading off (ADR 0009):
 * Latin text is set in Helvetica, Ethiopic in the Noto font of this repository, marks in DejaVu; both are embedded, so the
 * file reads the same everywhere.
 */
final class PdfWriter
{
    /** @return int rows of data that were drawn */
    public function write(FileContent $content, ExportWords $words, string $path): int
    {
        $rows = 0;
        $wide = false;
        $sections = [];
        foreach ($content->sections as $section) {
            $drawn = $section->panel === null ? $this->plain($section, $content->language) : $this->panel($section->panel, $content->language, $words);
            $rows += $drawn['count'];
            $wide = $wide || $drawn['wide'];
            $sections[] = ['title' => $section->title, 'note' => $section->note] + $drawn;
        }

        $html = view('reports.export', ['content' => $content, 'words' => $words, 'sections' => $this->together($sections), 'stamp' => $this->stamp($content, $words), 'fonts' => resource_path('fonts')])->render();
        $cache = storage_path('framework/cache/report-fonts');
        if (! is_dir($cache) && ! @mkdir($cache, 0775, true) && ! is_dir($cache)) {
            throw new RuntimeException('no place for the measured fonts');
        }
        $options = new Options;
        $options->setIsRemoteEnabled(false); // a file that can load an address is a way into the network
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([resource_path('fonts')]);
        $options->setFontDir($cache);
        $options->setFontCache($cache);
        $options->setTempDir(sys_get_temp_dir());

        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', $wide ? 'landscape' : 'portrait');
        $pdf->addInfo('Title', $content->title);
        $pdf->addInfo('Author', $content->watermark);
        $pdf->addInfo('Subject', $content->reference);
        $pdf->render();
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('Helvetica');
        if ($font !== null) {
            $canvas->page_text($canvas->get_width() - 66, $canvas->get_height() - 29, '{PAGE_NUM} / {PAGE_COUNT}', $font, 7.5, [0.42, 0.41, 0.38]);
        }
        if (file_put_contents($path, (string) $pdf->output()) === false) {
            throw new RuntimeException('the file could not be written');
        }

        return $rows;
    }

    /**
     * The single numbers of a dashboard stand beside each other on the screen, and so they do on paper: neighbours become one
     * row of cards, each under the name its widget has.
     *
     * @param  list<array{title: string, note: ?string, kind: string, wide: bool, count: int, data: array<string, mixed>}>  $sections
     * @return list<array{title: ?string, note: ?string, kind: string, wide: bool, count: int, data: array<string, mixed>}>
     */
    private function together(array $sections): array
    {
        $out = [];
        /** @var list<array<string, mixed>> $row */
        $row = [];
        foreach ([...$sections, null] as $section) {
            $card = $section === null || $section['kind'] !== 'cards' ? null : $this->alone($section['data']);
            if ($section !== null && $card !== null) {
                $row[] = ['label' => $section['title'], 'note' => $section['note'] ?? $card['note'] ?? null] + $card;

                continue;
            }
            if (count($row) > 0) {
                $out[] = ['title' => null, 'note' => null, 'kind' => 'cards', 'wide' => false, 'count' => count($row), 'data' => ['rows' => array_chunk($row, 4)]];
                $row = [];
            }
            if ($section !== null) {
                $out[] = $section;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null the card, when there is exactly one
     */
    private function alone(array $data): ?array
    {
        $rows = is_array($data['rows'] ?? null) ? array_values($data['rows']) : [];
        $first = is_array($rows[0] ?? null) ? array_values($rows[0]) : [];

        return count($rows) === 1 && count($first) === 1 ? Cast::map($first[0]) : null;
    }

    /** @return list<string> the lines under the title (B5-I02) */
    private function stamp(FileContent $content, ExportWords $words): array
    {
        $line = static fn (?string ...$parts): string => implode(' · ', array_filter($parts, static fn (?string $part): bool => $part !== null));
        $before = $content->fact('compared');

        return [
            $line($content->fact('range'), $before === null ? null : $words->say('file.against', ['range' => $before]), $content->fact('zone')),
            $line($content->fact('filters'), $content->fact('clock')),
            $words->say('fact.scope').': '.$content->fact('scope'),
            $line($content->fact('excluded'), $content->fact('checked')),
        ];
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function panel(array $panel, string $language, ExportWords $words): array
    {
        $type = Cast::str($panel['type'] ?? null) ?? '';
        $options = Cast::map(is_object($panel['options'] ?? null) ? (array) $panel['options'] : ($panel['options'] ?? null));

        return match (true) {
            $type === 'kpi_card' => $this->cards($panel, $language, $words),
            $type === 'line' && ($options['draw'] ?? null) === 'strip' => $this->strip($panel, $language),
            $type === 'line' => $this->line($panel, $language),
            $type === 'heatmap' => $this->heatmap($panel, $language, $words),
            in_array($type, ['bar', 'pie'], true) => $this->bars($panel, $language, $words),
            default => $this->table($panel, $language, $words),
        };
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function cards(array $panel, string $language, ExportWords $words): array
    {
        $cards = [];
        foreach ($this->list($panel, 'metrics') as $head) {
            $key = Cast::str($head['key'] ?? null) ?? '';
            $cards[$key] ??= ['label' => $this->label($head), 'value' => $this->number($head, $head['total'] ?? null, $language), 'delta' => $this->delta($head['delta'] ?? null, $words), 'note' => $this->band($panel, $head)];
        }

        return ['kind' => 'cards', 'wide' => false, 'count' => 1, 'data' => ['rows' => array_chunk(array_values($cards), 4)]];
    }

    /**
     * The words of the target band in which the number lies (B5-H05): on paper there is no colour to say it.
     *
     * @param  array<string, mixed>  $panel
     * @param  array<string, mixed>  $head
     */
    private function band(array $panel, array $head): ?string
    {
        $options = Cast::map(is_object($panel['options'] ?? null) ? (array) $panel['options'] : ($panel['options'] ?? null));
        $value = Cast::number(Cast::map($head['total'] ?? null)['value'] ?? null);
        $bands = $this->list($options, 'targets');
        if ($value === null) {
            return null;
        }
        usort($bands, static fn (array $a, array $b): int => (Cast::number($a['upto'] ?? null) ?? INF) <=> (Cast::number($b['upto'] ?? null) ?? INF));
        foreach ($bands as $band) {
            if ($value <= (Cast::number($band['upto'] ?? null) ?? INF)) {
                return Cast::str($band['text'] ?? null);
            }
        }

        return null;
    }

    /**
     * Numbers of different units stand under each other, each with its own axis (the honest triad, BR-05).
     *
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function line(array $panel, string $language): array
    {
        $grain = Cast::str($panel['grain'] ?? null) ?? 'day';
        $buckets = array_map(fn (array $bucket): string => $this->bucket(Cast::str($bucket['at'] ?? null) ?? 'now', $grain, $language), $this->list($panel, 'buckets'));
        $heads = [];
        foreach ($this->list($panel, 'metrics') as $head) {
            $heads[Cast::str($head['key'] ?? null) ?? ''] = $head;
        }
        $units = array_unique(array_map(static fn (array $head): string => Cast::str($head['unit'] ?? null) ?? '', $heads));
        $groups = [];
        foreach ($this->list($panel, 'series') as $line) {
            $key = Cast::str($line['metric'] ?? null) ?? '';
            $groups[count($units) > 1 ? $key : ''][] = $line;
        }
        $charts = [];
        foreach ($groups as $lines) {
            $head = $heads[Cast::str($lines[0]['metric'] ?? null) ?? ''] ?? [];
            $values = array_map(static fn (array $line): array => array_map(Cast::number(...), array_values(is_array($line['values'] ?? null) ? $line['values'] : [])), $lines);
            $all = array_filter(array_merge(...$values), static fn (?float $value): bool => $value !== null);
            $top = $all === [] ? 0.0 : max($all);
            $legend = [];
            foreach ($lines as $n => $line) {
                $label = $this->label($line).(($line['earlier'] ?? false) === true ? ' · '.__('reports_exports.file.earlier_period') : '');
                $legend[] = ['label' => $label, 'swatch' => PdfCharts::swatch($n)];
            }
            $charts[] = [
                'image' => PdfCharts::lines($values, count($buckets), $top > 0 ? $top : 1.0),
                'top' => FileNumbers::text($top, Cast::str($head['unit'] ?? null) ?? 'count', $language, Cast::str($head['currency'] ?? null)),
                'legend' => $legend,
            ];
        }
        $last = count($buckets) - 1;

        return ['kind' => 'lines', 'wide' => false, 'count' => count($buckets), 'data' => ['charts' => $charts, 'axis' => $last < 0 ? [] : [$buckets[0], $last > 1 ? $buckets[intdiv($last, 2)] : '', $last > 0 ? $buckets[$last] : '']]];
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function strip(array $panel, string $language): array
    {
        $grain = Cast::str($panel['grain'] ?? null) ?? 'day';
        $buckets = $this->list($panel, 'buckets');
        $rows = [];
        foreach ($this->list($panel, 'series') as $line) {
            $cells = [];
            foreach (is_array($line['values'] ?? null) ? $line['values'] : [] as $value) {
                $value = Cast::number($value);
                $cells[] = $value === null ? null : PdfCharts::heat($value, 100.0) + [2 => FileNumbers::text($value, 'percent', $language)];
            }
            $rows[] = ['label' => $this->label($line), 'cells' => array_slice($cells, -31)];
        }
        $shown = array_slice($buckets, -31);
        $at = fn (int $i): string => isset($shown[$i]) ? $this->bucket(Cast::str($shown[$i]['at'] ?? null) ?? 'now', $grain, $language) : '';

        return ['kind' => 'strip', 'wide' => count($shown) > 14, 'count' => count($rows), 'data' => ['rows' => $rows, 'from' => $at(0), 'to' => $at(count($shown) - 1)]];
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function bars(array $panel, string $language, ExportWords $words): array
    {
        $heads = $this->list($panel, 'metrics');
        $top = [];
        foreach ($heads as $head) {
            $key = Cast::str($head['key'] ?? null) ?? '';
            $top[$key] = max(1e-9, ...array_map(static fn (array $row): float => Cast::float(Cast::map(Cast::map($row['cells'] ?? null)[$key] ?? null)['value'] ?? 0), $this->list($panel, 'rows') ?: [[]]));
        }
        $rows = [];
        foreach ($this->list($panel, 'rows') as $row) {
            $bars = [];
            foreach ($heads as $head) {
                $key = Cast::str($head['key'] ?? null) ?? '';
                $cell = Cast::map(Cast::map($row['cells'] ?? null)[$key] ?? null);
                $value = Cast::number($cell['value'] ?? null);
                $bars[] = ['width' => $value === null ? 0.0 : max(0.0, round($value / $top[$key] * 100, 1)), 'text' => $this->number($head, $cell, $language), 'delta' => $this->delta($cell['delta'] ?? null, $words)];
            }
            $rows[] = ['label' => $this->group($row, $words), 'bars' => $bars];
        }

        return ['kind' => 'bars', 'wide' => false, 'count' => count($rows), 'data' => ['heads' => array_map($this->label(...), $heads), 'rows' => $rows]];
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function heatmap(array $panel, string $language, ExportWords $words): array
    {
        $head = $this->list($panel, 'metrics')[0] ?? [];
        $cells = [];
        $top = 0.0;
        foreach ($this->list($panel, 'cells') as $cell) {
            $value = Cast::number($cell['value'] ?? null);
            $cells[Cast::int($cell['weekday'] ?? null)][Cast::int($cell['hour'] ?? null)] = $value;
            $top = max($top, $value ?? 0.0);
        }
        $rows = [];
        foreach (range(1, 7) as $day) {
            $row = [];
            foreach (range(0, 23) as $hour) {
                $value = $cells[$day][$hour] ?? null;
                $row[] = $value === null ? null : PdfCharts::heat($value, $top) + [2 => $value === 0.0 ? '' : FileNumbers::text($value, Cast::str($head['unit'] ?? null) ?? 'count', $language)];
            }
            $rows[] = ['label' => $words->say('weekday.'.$day), 'cells' => $row];
        }

        return ['kind' => 'heatmap', 'wide' => true, 'count' => count($this->list($panel, 'cells')), 'data' => ['rows' => $cells === [] ? [] : $rows]];
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function table(array $panel, string $language, ExportWords $words): array
    {
        $heads = $this->list($panel, 'metrics');
        $by = Cast::strings($panel['by'] ?? []);
        $rows = [];
        foreach ($this->list($panel, 'rows') as $row) {
            $cells = [];
            foreach ($heads as $head) {
                $cell = Cast::map(Cast::map($row['cells'] ?? null)[Cast::str($head['key'] ?? null) ?? ''] ?? null);
                $cells[] = ['text' => $this->number($head, $cell, $language), 'delta' => $this->delta($cell['delta'] ?? null, $words)];
            }
            $rows[] = ['label' => $this->group($row, $words), 'cells' => $cells, 'total' => false];
        }
        if (($panel['type'] ?? null) === 'table' && $rows !== []) {
            $rows[] = ['label' => $words->say('file.total'), 'total' => true, 'cells' => array_map(fn (array $head): array => ['text' => $this->number($head, $head['total'] ?? null, $language), 'delta' => $this->delta($head['delta'] ?? null, $words)], $heads)];
        }

        return ['kind' => 'table', 'wide' => count($heads) > 6, 'count' => max(0, count($rows) - 1), 'data' => ['heads' => [implode(' · ', array_map($words->heading(...), $by)), ...array_map($this->label(...), $heads)], 'rows' => $rows]];
    }

    /**
     * The list behind a number: only the columns in which something stands.
     *
     * @return array{kind: string, wide: bool, count: int, data: array<string, mixed>}
     */
    private function plain(FileSection $section, string $language): array
    {
        $rows = [];
        $used = [];
        foreach (($section->table->rows)() as $row) {
            $line = [];
            foreach ($row as $i => $cell) {
                $line[$i] = match (true) {
                    $cell === null => '',
                    $cell instanceof DateTimeImmutable => $cell->format('Y-m-d H:i'),
                    is_string($cell) => $cell,
                    default => CellGuard::number($cell),
                };
                if ($line[$i] !== '') {
                    $used[$i] = true;
                }
            }
            $rows[] = $line;
        }
        ksort($used);
        $columns = array_keys($used);

        return ['kind' => 'list', 'wide' => true, 'count' => count($rows), 'data' => [
            'heads' => array_map(static fn (int $i): string => $section->table->columns[$i]->label, $columns),
            'rows' => array_map(static fn (array $row): array => array_map(static fn (int $i): string => $row[$i], $columns), $rows),
        ]];
    }

    /**
     * @param  array<string, mixed>  $from
     * @return list<array<string, mixed>>
     */
    private function list(array $from, string $key): array
    {
        return array_map(Cast::map(...), array_values(is_array($from[$key] ?? null) ? $from[$key] : []));
    }

    /** @param array<string, mixed> $head */
    private function number(array $head, mixed $cell, string $language): string
    {
        return FileNumbers::text(Cast::number(Cast::map($cell)['value'] ?? null), Cast::str($head['unit'] ?? null) ?? 'count', $language, Cast::str($head['currency'] ?? null));
    }

    private function delta(mixed $delta, ExportWords $words): ?string
    {
        return FileNumbers::delta($delta, $words->say('file.unit.points'), $words->say('file.new'));
    }

    /** @param array<string, mixed> $what */
    private function label(array $what): string
    {
        return Cast::str($what['full_label'] ?? null) ?? Cast::str($what['label'] ?? null) ?? '';
    }

    /** @param array<string, mixed> $row */
    private function group(array $row, ExportWords $words): string
    {
        return implode(' · ', array_map(fn (array $group): string => $this->label($group).(($group['deleted'] ?? false) === true ? ' '.$words->say('file.deleted') : ''), $this->list($row, 'group')));
    }

    private function bucket(string $at, string $grain, string $language): string
    {
        return ExportWords::said(new DateTimeImmutable($at), $language)->isoFormat(match ($grain) {
            'hour' => 'D MMM HH:mm', 'month' => 'MMM YYYY', default => 'D MMM'
        });
    }
}
