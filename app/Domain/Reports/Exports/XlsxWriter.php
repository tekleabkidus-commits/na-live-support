<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use DateTimeImmutable;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * An Excel workbook, written as a stream (P15-15, NFR-05): each sheet goes row by row to a file of its own and the parts are
 * zipped at the end, so 100,000 rows take no more memory than ten. Numbers are numbers, dates are dates in the company's
 * time, and every text is an inline string, which Excel never reads as a formula.
 *
 * Sheet one says what the workbook is; every other sheet has the dictionary keys in row 1 and the words in row 2 (R-05).
 */
final class XlsxWriter
{
    /** Excel ends at 1,048,576 rows; a longer list goes on in the next sheet. */
    private const SHEET_ROWS = 1_000_000;

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Position in cellXfs of styles.xml. */
    private const STYLE = ['plain' => 0, 'key' => 1, 'label' => 2, 'count' => 3, 'count_parts' => 4, 'seconds' => 3, 'seconds_parts' => 4, 'percent' => 5, 'score' => 6, 'money' => 6, 'ratio' => 6, 'date' => 7, 'datetime' => 8, 'guarded' => 9, 'title' => 10];

    /** @var array<string, true> */
    private array $names = [];

    /** @var list<array{name: string, file: string, frozen: bool}> */
    private array $sheets = [];

    /** @return int rows of data that were written */
    public function write(FileContent $content, ExportWords $words, string $path): int
    {
        $this->names = [];
        $this->sheets = [];
        $dir = sys_get_temp_dir().'/report-xlsx-'.bin2hex(random_bytes(8));
        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('no room to write the workbook');
        }
        try {
            $rows = 0;
            $this->about($content, $words, $dir);
            foreach ($content->sections as $section) {
                $rows += $this->section($section, $content, $dir);
            }
            $this->zip($content, $path);

            return $rows;
        } finally {
            foreach (glob($dir.'/*') ?: [] as $part) {
                @unlink($part);
            }
            @rmdir($dir);
        }
    }

    private function section(FileSection $section, FileContent $content, string $dir): int
    {
        $columns = $section->table->columns;
        $widths = array_map(static fn (FileColumn $column): int => max(11, min(44, (int) ceil(mb_strlen($column->label) * 1.1) + 2)), $columns);
        $total = 0;
        $xml = null;
        $n = 0;
        foreach (($section->table->rows)() as $row) {
            if ($xml === null || $n === self::SHEET_ROWS) {
                if ($xml !== null) {
                    $this->end($xml, $content);
                }
                $xml = $this->begin($section->title, $dir, $widths, $columns);
                $n = 0;
            }
            $this->row($xml, 3 + $n, $row, $columns);
            $n++;
            $total++;
            if ($n % 500 === 0) {
                $xml->flush();
            }
        }
        $xml ??= $this->begin($section->title, $dir, $widths, $columns);
        if ($section->note !== null) {
            $this->row($xml, 4 + $n, [$section->note], []);
        }
        $this->end($xml, $content);

        return $total;
    }

    private function about(FileContent $content, ExportWords $words, string $dir): void
    {
        $xml = $this->begin($words->say('file.about'), $dir, [30, 26, 40, 70], []);
        $line = 1;
        $this->row($xml, $line, [$content->title], [], 'title');
        $line += 2;
        foreach ($content->facts as $fact) {
            $this->row($xml, $line++, [$fact['label'], $fact['value']], []);
        }
        if ($content->skipped !== []) {
            $this->row($xml, ++$line, [$words->say('file.left_out')], [], 'key');
            foreach ($content->skipped as $skipped) {
                $this->row($xml, ++$line, [$skipped['title'], $skipped['text']], []);
            }
            $line++;
        }
        $this->row($xml, ++$line, [$words->say('file.numbers')], [], 'key');
        foreach ($content->numbers as $number) {
            $this->row($xml, ++$line, [$number['key'], $words->say('file.version', ['n' => $number['version']]), $number['label'], $number['sentence']], []);
        }
        $this->end($xml, $content);
    }

    /**
     * @param  list<int>  $widths
     * @param  list<FileColumn>  $columns
     */
    private function begin(string $title, string $dir, array $widths, array $columns): XMLWriter
    {
        $file = $dir.'/sheet'.(count($this->sheets) + 1).'.xml';
        $this->sheets[] = ['name' => $this->sheetName($title), 'file' => $file, 'frozen' => $columns !== []];
        $xml = new XMLWriter;
        if (! $xml->openUri($file)) {
            throw new RuntimeException('a sheet could not be opened for writing');
        }
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', self::NS);
        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        if ($columns !== []) {
            $xml->startElement('pane');
            foreach (['ySplit' => '2', 'topLeftCell' => 'A3', 'activePane' => 'bottomLeft', 'state' => 'frozen'] as $name => $value) {
                $xml->writeAttribute($name, $value);
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->endElement();
        $xml->startElement('cols');
        foreach ($widths as $i => $width) {
            $xml->startElement('col');
            foreach (['min' => $i + 1, 'max' => $i + 1, 'width' => $width, 'customWidth' => 1] as $name => $value) {
                $xml->writeAttribute($name, (string) $value);
            }
            $xml->endElement();
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        if ($columns !== []) {
            $this->row($xml, 1, array_map(static fn (FileColumn $column): string => $column->key, $columns), [], 'key');
            $this->row($xml, 2, array_map(static fn (FileColumn $column): string => $column->label, $columns), [], 'label');
        }

        return $xml;
    }

    private function end(XMLWriter $xml, FileContent $content): void
    {
        $xml->endElement();
        // SEC-03 on paper too: whoever prints a sheet prints who asked for it.
        $xml->startElement('headerFooter');
        $xml->writeElement('oddFooter', CellGuard::xml('&L'.str_replace('&', '&&', $content->watermark.' · '.$content->reference).'&R&P / &N'));
        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();
    }

    /**
     * @param  array<int, string|int|float|DateTimeImmutable|null>  $cells
     * @param  list<FileColumn>  $columns
     */
    private function row(XMLWriter $xml, int $number, array $cells, array $columns, ?string $style = null): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        foreach (array_values($cells) as $i => $cell) {
            if ($cell === null || $cell === '') {
                continue;
            }
            $type = isset($columns[$i]) ? $columns[$i]->type : 'text';
            $xml->startElement('c');
            $xml->writeAttribute('r', self::letters($i).$number);
            if (is_int($cell) || is_float($cell)) {
                $whole = floor((float) $cell) === (float) $cell;
                $xml->writeAttribute('s', (string) self::STYLE[in_array($type, ['count', 'seconds'], true) && ! $whole ? $type.'_parts' : ($type === 'text' ? 'count' : $type)]);
                $xml->writeElement('v', CellGuard::number($cell));
            } elseif ($cell instanceof DateTimeImmutable) {
                $xml->writeAttribute('s', (string) self::STYLE[$type === 'date' ? 'date' : 'datetime']);
                $xml->writeElement('v', CellGuard::number(self::serial($cell)));
            } else {
                $xml->writeAttribute('s', (string) self::STYLE[$style ?? (CellGuard::dangerous($cell) ? 'guarded' : 'plain')]);
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(CellGuard::xml($cell));
                $xml->endElement();
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }

    /** Days since 1899-12-30, by the clock on the company's wall: Excel knows no time zones. */
    private static function serial(DateTimeImmutable $at): float
    {
        $wall = $at->getTimestamp() + $at->getOffset();

        return round($wall / 86400 + 25569, 9);
    }

    private static function letters(int $index): string
    {
        $out = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $out = chr(65 + ($n - 1) % 26).$out;
        }

        return $out;
    }

    /** At most 31 characters, none of []:*?/\ and no name twice, whatever the case. */
    private function sheetName(string $title): string
    {
        $base = trim((string) preg_replace('/[\[\]:*?\/\\\\\x00-\x1F]+/u', ' ', $title), " '");
        $base = $base === '' ? 'Sheet' : $base;
        for ($n = 1; ; $n++) {
            $end = $n === 1 ? '' : " ({$n})";
            $name = rtrim(mb_substr($base, 0, 31 - mb_strlen($end))).$end;
            if (! isset($this->names[mb_strtolower($name)])) {
                $this->names[mb_strtolower($name)] = true;

                return $name;
            }
        }
    }

    private function zip(FileContent $content, string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('the workbook could not be opened for writing');
        }
        $types = '';
        $rels = '';
        $list = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $types .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $rels .= '<Relationship Id="rId'.$n.'" Type="'.self::REL."/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
            $list .= '<sheet name="'.self::attribute($sheet['name'])."\" sheetId=\"{$n}\" r:id=\"rId{$n}\"/>";
            $zip->addFile($sheet['file'], "xl/worksheets/sheet{$n}.xml");
        }
        $style = count($this->sheets) + 1;
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $made = $content->made->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        foreach ([
            '[Content_Types].xml' => "<Types xmlns=\"{$package}/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/>"
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                ."<Override PartName=\"/docProps/core.xml\" ContentType=\"application/vnd.openxmlformats-package.core-properties+xml\"/>{$types}</Types>",
            '_rels/.rels' => "<Relationships xmlns=\"{$package}/relationships\"><Relationship Id=\"rId1\" Type=\"".self::REL."/officeDocument\" Target=\"xl/workbook.xml\"/><Relationship Id=\"rId2\" Type=\"{$package}/relationships/metadata/core-properties\" Target=\"docProps/core.xml\"/></Relationships>",
            'docProps/core.xml' => "<cp:coreProperties xmlns:cp=\"{$package}/metadata/core-properties\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:dcterms=\"http://purl.org/dc/terms/\" xmlns:xsi=\"http://www.w3.org/2001/XMLSchema-instance\">"
                .'<dc:title>'.self::attribute($content->title).'</dc:title><dc:creator>'.self::attribute($content->watermark).'</dc:creator><cp:keywords>'.self::attribute($content->reference)."</cp:keywords><dcterms:created xsi:type=\"dcterms:W3CDTF\">{$made}</dcterms:created></cp:coreProperties>",
            'xl/workbook.xml' => '<workbook xmlns="'.self::NS.'" xmlns:r="'.self::REL."\"><bookViews><workbookView/></bookViews><sheets>{$list}</sheets></workbook>",
            'xl/_rels/workbook.xml.rels' => "<Relationships xmlns=\"{$package}/relationships\">{$rels}<Relationship Id=\"rId{$style}\" Type=\"".self::REL.'/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => self::styles(),
        ] as $name => $body) {
            $zip->addFromString($name, $head.$body);
        }
        if (! $zip->close()) {
            throw new RuntimeException('the workbook could not be closed');
        }
    }

    private static function attribute(string $text): string
    {
        return htmlspecialchars(CellGuard::xml($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function styles(): string
    {
        $xf = static fn (int $format, int $font = 0, string $more = ''): string => "<xf numFmtId=\"{$format}\" fontId=\"{$font}\" fillId=\"0\" borderId=\"0\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\"{$more}/>";

        return '<styleSheet xmlns="'.self::NS.'">'
            .'<numFmts count="4"><numFmt numFmtId="164" formatCode="#,##0.0##"/><numFmt numFmtId="165" formatCode="0.0##&quot;%&quot;"/><numFmt numFmtId="166" formatCode="yyyy\-mm\-dd"/><numFmt numFmtId="167" formatCode="yyyy\-mm\-dd\ hh:mm"/></numFmts>'
            .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Consolas"/></font><font><i/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font></fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="11">'.$xf(0).$xf(0, 1).$xf(0, 2).$xf(3).$xf(164).$xf(165).$xf(4).$xf(166).$xf(167).$xf(49, 0, ' quotePrefix="1"').$xf(0, 3).'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }
}
