<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Support\Cast;
use DateTimeImmutable;

/** One row of report_schedules, with its JSON read. `filters` holds {ask, zone, language, swaps?}. */
final readonly class ScheduleRow
{
    public const COLUMNS = 's.id, s.owner_id, s.name, s.target, s.filters::text AS filters, s.format, s.cadence, s.run_time, s.run_day, s.recipients::text AS recipients, s.owner_scope::text AS owner_scope, s.state, s.paused_reason, s.paused_detail::text AS paused_detail,
        s.next_run_at::text AS next_run_at, s.last_run_at::text AS last_run_at';

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{users: list<string>, roles: list<string>}  $recipients
     * @param  array<string, mixed>  $pausedDetail
     */
    private function __construct(
        public string $id,
        public string $ownerId,
        public string $name,
        public string $target,
        public array $filters,
        public string $format,
        public Cadence $cadence,
        public array $recipients,
        public ReportViewer $viewer,
        public string $state,
        public ?string $pausedReason,
        public array $pausedDetail,
        public ?DateTimeImmutable $next,
        public ?DateTimeImmutable $last,
    ) {}

    public static function from(object $row): self
    {
        $r = (array) $row;
        $moment = static fn (string $key): ?DateTimeImmutable => ($text = Cast::str($r[$key] ?? null)) === null ? null : new DateTimeImmutable($text);
        $to = Cast::map($r['recipients'] ?? null);

        return new self(
            Cast::str($r['id'] ?? null) ?? '', Cast::str($r['owner_id'] ?? null) ?? '', Cast::str($r['name'] ?? null) ?? '', Cast::str($r['target'] ?? null) ?? '', Cast::map($r['filters'] ?? null), Cast::str($r['format'] ?? null) ?? 'pdf',
            new Cadence(Cast::str($r['cadence'] ?? null) ?? '', Cast::str($r['run_time'] ?? null) ?? '', isset($r['run_day']) ? Cast::int($r['run_day']) : null),
            ['users' => Cast::strings($to['users'] ?? []), 'roles' => Cast::strings($to['roles'] ?? [])], ReportViewer::fromArray(Cast::map($r['owner_scope'] ?? null)),
            Cast::str($r['state'] ?? null) ?? '', Cast::str($r['paused_reason'] ?? null), Cast::map($r['paused_detail'] ?? null), $moment('next_run_at'), $moment('last_run_at'),
        );
    }

    public function target(): ExportTarget
    {
        return ExportTarget::read($this->target);
    }

    /** What is asked at a given due time: "last 7 days" are the seven days up to then, however late the run is. */
    public function ask(DateTimeImmutable $due, string $timezone): ReportAsk
    {
        $ask = Cast::map($this->filters['ask'] ?? null);

        return new ReportAsk(
            ReportRange::preset(Cast::str($ask['preset'] ?? null) ?? 'last_7_days', $timezone, $due, Cast::str($ask['from'] ?? null), Cast::str($ask['to'] ?? null)),
            Cast::str($ask['compare'] ?? null) ?? 'none',
            ReportFilters::from($ask['filters'] ?? []),
        );
    }

    /** @return array<string, string> */
    public function swaps(): array
    {
        return array_filter(Cast::map($this->filters['swaps'] ?? null), is_string(...));
    }

    public function language(): string
    {
        return Cast::str($this->filters['language'] ?? null) ?? 'en';
    }

    /** The company's time zone at the last planning: when it changes, the next time is planned again. */
    public function zone(): string
    {
        return Cast::str($this->filters['zone'] ?? null) ?? 'UTC';
    }
}
