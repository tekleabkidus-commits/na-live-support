<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use DateTimeImmutable;
use RuntimeException;

/**
 * CSV: UTF-8 with its mark (Excel reads Amharic wrongly without it), every table under two header rows — dictionary keys,
 * then the words (R-05). The tables come first and the stamp last, so that cell A1 of a file with one table is a header and
 * a program can read it as it is.
 */
final class CsvWriter
{
    /** @return int rows of data that were written */
    public function write(FileContent $content, ExportWords $words, string $path): int
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('the file could not be opened for writing');
        }
        try {
            fwrite($file, "\xEF\xBB\xBF");
            $rows = 0;
            $many = count($content->sections) > 1;
            foreach ($content->sections as $section) {
                if ($many) {
                    $this->line($file, ['# '.$section->title]);
                }
                $this->line($file, array_map(static fn (FileColumn $column): string => $column->key, $section->table->columns));
                $this->line($file, array_map(static fn (FileColumn $column): string => $column->label, $section->table->columns));
                foreach (($section->table->rows)() as $row) {
                    $this->line($file, $row, $section->table->columns);
                    $rows++;
                }
                if ($section->note !== null) {
                    $this->line($file, ['# '.$section->note]);
                }
                $this->line($file, []);
            }
            $this->line($file, ['# '.$words->say('file.about')]);
            $this->line($file, [$words->say('file.report'), $content->title]);
            foreach ($content->facts as $fact) {
                $this->line($file, [$fact['label'], $fact['value']]);
            }
            foreach ($content->skipped as $skipped) {
                $this->line($file, [$words->say('file.left_out'), $skipped['title'], $skipped['text']]);
            }
            $this->line($file, []);
            $this->line($file, ['# '.$words->say('file.numbers')]);
            foreach ($content->numbers as $number) {
                $this->line($file, [$number['key'], $words->say('file.version', ['n' => $number['version']]), $number['label'], $number['sentence']]);
            }

            return $rows;
        } finally {
            fclose($file);
        }
    }

    /**
     * @param  resource  $file
     * @param  array<int, string|int|float|DateTimeImmutable|null>  $cells
     * @param  list<FileColumn>  $columns
     */
    private function line($file, array $cells, array $columns = []): void
    {
        $out = [];
        foreach ($cells as $i => $cell) {
            $out[] = match (true) {
                $cell === null => '',
                is_int($cell) || is_float($cell) => CellGuard::number($cell),
                $cell instanceof DateTimeImmutable => $cell->format(($columns[$i] ?? null)?->type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s'),
                default => CellGuard::csv($cell),
            };
        }
        if ($out === []) {
            fwrite($file, "\r\n");
        } elseif (fputcsv($file, $out, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('the file could not be written');
        }
    }
}
