<?php

declare(strict_types=1);

namespace App\Domain\Privacy\SubjectExport;

use App\Domain\Audit\Reading\CollectHistory;
use App\Domain\Conversations\Privacy\CollectFiles;
use App\Domain\Conversations\Privacy\CollectMessages;
use App\Domain\Csat\Privacy\CollectRatings;
use App\Domain\Customers\Privacy\CollectProfile;
use App\Domain\Sms\Privacy\CollectChoices;
use App\Domain\Sms\Privacy\CollectSms;
use App\Domain\Tickets\Privacy\CollectTickets;
use App\Support\Documents\PdfDocument;
use App\Support\Documents\SealedPackage;
use Closure;
use Generator;

/**
 * The package a customer is entitled to (Doc 17 FR-14, T-06): one JSON file per kind of data,
 * and the same as a document to read.
 */
final class PackageBuilder
{
    public const COLLECTORS = [CollectProfile::class, CollectTickets::class, CollectMessages::class, CollectFiles::class, CollectRatings::class, CollectSms::class, CollectChoices::class, CollectHistory::class];

    /** Rows of one list in the PDF. dompdf needs about half a megabyte for each; the HTML document has all of them. */
    public const PDF_ROWS = 200;

    /**
     * @param  Closure(string): void  $progress  told the section that is being collected
     * @param  array<string, mixed>  $about
     * @return array{path: string, manifest: array<string, mixed>, manifest_sha256: string, counts: array<string, int>}
     */
    public function build(Subject $subject, string $language, string $watermark, array $about, Closure $progress): array
    {
        $package = new SealedPackage($watermark);
        $package->add('watermark.txt', $watermark);
        $counts = [];
        $all = $short = '';
        foreach (self::COLLECTORS as $class) {
            $collector = app($class);
            $section = $collector->section();
            $progress($section);
            $counts[$section] = 0;
            $table = $head = [];
            $package->addRows($collector->file(), $section, self::walk($collector, $subject, $counts[$section], $table));
            $head = array_map(static fn (string $c): string => (string) __('privacy.package.field.'.$c), $collector->columns());
            $title = '<h2>'.e((string) __('privacy.package.section.'.$section)).' ('.$counts[$section].')</h2>';
            if ($table === []) {
                $title .= '<p>'.e((string) __('privacy.package.nothing')).'</p>';
                $all .= $title;
                $short .= $title;

                continue;
            }
            $all .= $title.PdfDocument::table($head, $table);
            $cut = count($table) > self::PDF_ROWS;
            $short .= $title.($cut ? '<p>'.e((string) __('privacy.package.cut', ['shown' => self::PDF_ROWS, 'count' => $counts[$section], 'file' => $collector->file()])).'</p>' : '').PdfDocument::table($head, $cut ? array_slice($table, -self::PDF_ROWS) : $table);
        }
        $progress('document');
        $title = (string) __('privacy.package.title');
        $lead = '<p>'.e((string) __('privacy.package.lead')).'</p><p>'.e((string) __('privacy.package.left_out')).'</p>';
        $package->add('report.html', PdfDocument::html($title, $lead.$all, $language, $watermark));
        $package->add('report.pdf', PdfDocument::fromHtml(PdfDocument::html($title, $lead.$short, $language, $watermark)));

        return $package->build($about + ['counts' => $counts]) + ['counts' => $counts];
    }

    /**
     * @param  list<list<string|int|null>>  $table  filled for the document
     * @return Generator<array<string, scalar|list<string>|null>>
     */
    private static function walk(SubjectCollector $collector, Subject $subject, int &$count, array &$table): Generator
    {
        foreach ($collector->rows($subject) as $row) {
            $count++;
            $table[] = array_map(static fn (string $column): string => self::cell($column, $row[$column] ?? null), $collector->columns());
            yield $row;
        }
    }

    /** @param scalar|list<string>|null $value */
    private static function cell(string $column, mixed $value): string
    {
        if (is_array($value)) {
            return implode(', ', $value);
        }
        $text = (string) $value;
        // Words of ours are said in the document's language; the person's own words stay as they are.
        $said = in_array($column, ['from', 'by', 'choice', 'source', 'field', 'kind'], true) && preg_match('/^[a-z_]+$/', $text) === 1 ? __('privacy.package.word.'.$text) : null;
        if (is_string($said) && ! str_starts_with($said, 'privacy.')) {
            return $said;
        }

        return in_array($column, ['at', 'since', 'created_at', 'closed_at', 'ended_at'], true) ? substr($text, 0, 16) : $text;
    }
}
