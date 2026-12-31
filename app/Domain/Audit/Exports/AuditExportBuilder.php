<?php

declare(strict_types=1);

namespace App\Domain\Audit\Exports;

use App\Domain\Audit\Chain\ReportSigner;
use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\EntryPresenter;
use App\Domain\Audit\Reading\EntryQuery;
use App\Domain\Audit\Reading\Reader;
use App\Support\Documents\PdfDocument;
use App\Support\Documents\SealedPackage;
use Generator;

/**
 * The files of one export (Doc 17 FR-17, SEC-03, section 14): entries as CSV and PDF, the
 * parameters, the signed verification report, a manifest with every file's SHA-256, and in each
 * file the watermark that names who took it out.
 *
 * What the requester may not see is not in it: the same query as the screen, asked again here.
 *
 * @phpstan-import-type Filters from EntryFilters
 * @phpstan-import-type Entry from EntryPresenter
 * @phpstan-import-type Report from \App\Domain\Audit\Chain\ChainVerifier
 */
final class AuditExportBuilder
{
    /** A PDF is for reading, and dompdf needs a megabyte for two rows; the CSV has all, and the PDF says so. */
    public const PDF_ENTRIES = 250;

    public function __construct(private readonly EntryQuery $query, private readonly EntryPresenter $presenter) {}

    /**
     * @param  Filters  $filters
     * @param  list<string>  $formats
     * @param  Report|null  $verification
     * @param  array<string, mixed>  $about
     * @return array{path: string, manifest: array<string, mixed>, manifest_sha256: string, entries: int, high: int}
     */
    public function build(Reader $reader, array $filters, array $formats, ?array $verification, array $about, string $watermark, string $language, bool $entries = true): array
    {
        $package = new SealedPackage($watermark);
        $total = $high = 0;
        $first = [];
        $walk = function () use ($entries, $reader, $filters, &$total, &$high, &$first): Generator {
            foreach ($entries ? $this->entries($reader, $filters) : [] as $entry) {
                if ($total++ < self::PDF_ENTRIES) {
                    $first[] = $entry;
                }
                $high += $entry['high'] ? 1 : 0;
                yield $entry;
            }
        };
        if ($entries && in_array('csv', $formats, true)) {
            $package->addCsv('entries.csv',
                ['id', 'occurred_at_utc', 'action_key', 'action', 'visibility', 'actor_type', 'actor', 'on_behalf_of', 'object_type', 'object_id', 'object', 'reason', 'changes', 'details', 'ip', 'user_agent', 'trace_id', 'corrects', 'flawed', 'watermark'],
                (static function () use ($walk, $watermark): Generator {
                    foreach ($walk() as $e) {
                        yield [
                            $e['id'], $e['at'], $e['action'], $e['phrase'], $e['high'] ? 'high' : 'standard', $e['actor']['type'], $e['actor']['label'], $e['behalf']['label'] ?? null,
                            $e['object']['type'], $e['object']['id'], $e['object']['name'] ?? $e['object']['label'], $e['reason'], self::changes($e, '; '),
                            implode('; ', array_map(static fn (array $d): string => $d['field'].'='.$d['value'], $e['details'])), $e['ip'], $e['user_agent'], $e['trace'], $e['corrects'], $e['flawed'] ? 'yes' : '', $watermark,
                        ];
                    }
                })());
        } else {
            foreach ($walk() as $_) {
                // counts, and keeps the first ones for the PDF
            }
        }
        // More match than one export holds: the package says so instead of looking complete.
        $about += ['entries' => $total, 'complete' => $total < config()->integer('audit.exports.max_entries')];
        $package->addJson('parameters.json', ['watermark' => $watermark] + $about + ['filters' => (object) $filters, 'days' => 'UTC']);

        if (in_array('pdf', $formats, true)) {
            $html = PdfDocument::html((string) __('audit.export.title'), $this->body($first, $total, $verification, $filters, $about, $entries), $language, $watermark);
            $package->add('report.html', $html);
            $package->add('report.pdf', PdfDocument::fromHtml($html, 'landscape'));
        }
        if ($verification !== null) {
            $package->addJson('verification.json', ReportSigner::sign($verification));
        }

        return $package->build($about) + ['entries' => $total, 'high' => $high];
    }

    /**
     * @param  Filters  $filters
     * @return Generator<Entry>
     */
    private function entries(Reader $reader, array $filters): Generator
    {
        $left = config()->integer('audit.exports.max_entries');
        $cursor = null;
        do {
            $page = $this->query->page($reader, $filters, $cursor, min(1000, $left));
            yield from $this->presenter->present($page['rows'], $reader);
            $left -= count($page['rows']);
            $cursor = $page['next'];
        } while ($cursor !== null && $left > 0);
    }

    /**
     * @param  list<Entry>  $entries  the first ones
     * @param  Report|null  $verification
     * @param  Filters  $filters
     * @param  array<string, mixed>  $about
     */
    private function body(array $entries, int $total, ?array $verification, array $filters, array $about, bool $withEntries): string
    {
        $html = '<h2>'.e((string) __('audit.export.parameters')).'</h2><table><tbody>';
        foreach ($about + $filters as $name => $value) {
            $html .= '<tr><th scope="row">'.e((string) $name).'</th><td>'.e(is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE)).'</td></tr>';
        }
        $html .= '</tbody></table>';

        if ($verification !== null) {
            $html .= '<h2>'.e((string) __('audit.export.verification')).'</h2>'.self::verification($verification);
            /** @var array{from: string, before: string}|null $unchecked */
            $unchecked = $about['days_not_checked'] ?? null;
            if ($unchecked !== null) {
                $html .= '<p><strong>'.e((string) __('audit.verification.not_checked', $unchecked)).'</strong></p>';
            }
        }
        if ($withEntries) {
            $html .= '<h2>'.e((string) __('audit.export.entries', ['count' => $total])).'</h2>';
            if ($total > self::PDF_ENTRIES) {
                $html .= '<p>'.e((string) __('audit.export.cut', ['shown' => self::PDF_ENTRIES, 'count' => $total])).'</p>';
            }
            $html .= PdfDocument::table(
                array_map(static fn (string $c): string => (string) __('audit.export.columns.'.$c), ['time', 'actor', 'action', 'object', 'change', 'reason']),
                array_map(static fn (array $e): array => [
                    str_replace(['T', 'Z'], [' ', ''], substr($e['at'], 0, 19)),
                    ($e['actor']['label'] ?? (string) __('audit.actor.'.$e['actor']['type'])).($e['behalf'] !== null ? ' ('.__('audit.actor.for', ['name' => $e['behalf']['label'] ?? '?']).')' : ''),
                    $e['phrase'].' ['.$e['action'].']'.($e['high'] ? ' ◆' : ''),
                    trim($e['object']['type'].' '.($e['object']['name'] ?? $e['object']['label'] ?? $e['object']['id'] ?? '')),
                    self::changes($e, "\n"), $e['reason'],
                ], $entries),
            );
        }

        return $html;
    }

    /** @param Report $report */
    public static function verification(array $report): string
    {
        $html = '<p>'.e((string) __('audit.verification.summary.'.$report['status'], ['days' => count($report['days']), 'entries' => $report['entries_checked']])).'</p>';
        if ($report['anchors']['waiting'] > 0) {
            // FS-04: the delay is said in the artifact.
            $html .= '<p>'.e((string) __('audit.verification.anchors_waiting', ['count' => $report['anchors']['waiting']])).'</p>';
        }

        return $html.PdfDocument::table(
            array_map(static fn (string $c): string => (string) __('audit.verification.columns.'.$c), ['day', 'state', 'entries', 'removed', 'seal']),
            array_map(static fn (array $d): array => [
                $d['day'],
                __('audit.verification.state.'.$d['status']).($d['retroactive'] ? ' ('.__('audit.verification.retroactive').')' : '').($d['break'] !== null ? ': '.__('audit.verification.kind.'.$d['break']['kind']).($d['break']['position'] !== null ? ' #'.$d['break']['position'] : '') : ''),
                $d['entries'], $d['removed'], $d['seal_hash'] === null ? '-' : substr($d['seal_hash'], 0, 32).'…',
            ], $report['days']),
        );
    }

    /** @param Entry $entry */
    private static function changes(array $entry, string $glue): string
    {
        return implode($glue, array_map(static fn (array $c): string => $c['field'].': '.($c['had_old'] ? $c['old'] ?? '-' : '-').' → '.($c['has_new'] ? $c['new'] ?? '-' : '-'), $entry['changes']));
    }
}
