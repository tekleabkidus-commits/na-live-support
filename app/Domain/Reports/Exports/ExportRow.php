<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Support\Cast;
use DateTimeImmutable;

/** One row of report_exports, with its JSON read. */
final readonly class ExportRow
{
    public const COLUMNS = 'id, requested_by, schedule_id, target, dashboard_id, format, params::text AS params, scope::text AS scope, written_scope::text AS written_scope, language, state, progress, attempts, path, file_name, bytes, row_count, skipped::text AS skipped,
        reference, failure, (extract(epoch from expires_at) * 1000000)::bigint AS expires_us, (extract(epoch from started_at) * 1000000)::bigint AS started_us, (extract(epoch from finished_at) * 1000000)::bigint AS finished_us,
        (extract(epoch from created_at) * 1000000)::bigint AS created_us, (path IS NOT NULL AND expires_at > clock_timestamp()) AS there';

    /**
     * @param  array<string, mixed>  $params
     * @param  ReportViewer  $viewer  what the asker might see when they asked; never changes
     * @param  ReportViewer  $writtenWith  whose eyes the finished file was written with: the same, or less
     * @param  list<array<string, mixed>>  $skipped
     */
    private function __construct(
        public string $id,
        public string $requestedBy,
        public ?string $scheduleId,
        public string $target,
        public string $format,
        public array $params,
        public ReportViewer $viewer,
        public ReportViewer $writtenWith,
        public string $language,
        public string $state,
        public int $progress,
        public int $attempts,
        public ?string $path,
        public ?string $fileName,
        public ?int $bytes,
        public ?int $rows,
        public array $skipped,
        public string $reference,
        public ?string $failure,
        public ?int $expiresUs,
        public ?int $startedUs,
        public ?int $finishedUs,
        public int $createdUs,
        public bool $there,
    ) {}

    public static function from(object $row): self
    {
        $r = (array) $row;
        $number = static fn (string $key): ?int => isset($r[$key]) ? Cast::int($r[$key]) : null;
        $skipped = json_decode(Cast::str($r['skipped'] ?? null) ?? '[]', true);

        return new self(
            Cast::str($r['id'] ?? null) ?? '', Cast::str($r['requested_by'] ?? null) ?? '', Cast::str($r['schedule_id'] ?? null), Cast::str($r['target'] ?? null) ?? '', Cast::str($r['format'] ?? null) ?? '',
            Cast::map($r['params'] ?? null), ReportViewer::fromArray(Cast::map($r['scope'] ?? null)), ReportViewer::fromArray(Cast::map($r['written_scope'] ?? $r['scope'] ?? null)), Cast::str($r['language'] ?? null) ?? 'en', Cast::str($r['state'] ?? null) ?? '', Cast::int($r['progress'] ?? 0), Cast::int($r['attempts'] ?? 0),
            Cast::str($r['path'] ?? null), Cast::str($r['file_name'] ?? null), $number('bytes'), $number('row_count'), array_values(array_map(Cast::map(...), is_array($skipped) ? $skipped : [])),
            Cast::str($r['reference'] ?? null) ?? '', Cast::str($r['failure'] ?? null), $number('expires_us'), $number('started_us'), $number('finished_us'), Cast::int($r['created_us'] ?? 0), ($r['there'] ?? false) === true,
        );
    }

    /**
     * Range and filters as they were meant when the file was asked for: "last 7 days" of a file asked for at 23:59 does not
     * move when it is written at 00:01, and a scheduled one is counted from its due time.
     */
    public function ask(string $timezone): ReportAsk
    {
        $ask = Cast::map($this->params['ask'] ?? null);

        return new ReportAsk(
            ReportRange::preset(Cast::str($ask['preset'] ?? null) ?? 'last_7_days', $timezone, new DateTimeImmutable(Cast::str($this->params['now'] ?? null) ?? 'now'), Cast::str($ask['from'] ?? null), Cast::str($ask['to'] ?? null)),
            Cast::str($ask['compare'] ?? null) ?? 'none',
            ReportFilters::from($ask['filters'] ?? []),
        );
    }

    /** @return array<string, string> */
    public function swaps(): array
    {
        return array_filter(Cast::map($this->params['swaps'] ?? null), is_string(...));
    }

    public function ended(): bool
    {
        return ! in_array($this->state, ['queued', 'running'], true);
    }
}
