<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The full list behind a number, without the cap of the screen (EC-07). The rows are those of DrillDown: the same conditions,
 * the same scope, the same "a ticket in Payments" where the reader may not open it (SEC-05), and no agent column for a
 * person without the right to people's figures (SEC-02).
 */
final class ListTables
{
    public function __construct(private readonly DrillDown $lists, private readonly ExportWords $words, private readonly ReportClock $clock, private readonly Names $names) {}

    public function of(Metric $metric, string $side, ReportAsk $ask, ReportViewer $viewer, User $user, string $language, ?int $most = null): FileTable
    {
        $people = $viewer->seesPeople || $viewer->scope === 'Own';
        $extra = array_values(array_filter($metric->dimensions, static fn (string $dimension): bool => isset(Dimensions::FAMILY[$dimension]) && ! in_array($dimension, ['opened', 'currency'], true)));
        $columns = [
            new FileColumn('at', $this->words->say('file.at'), 'datetime'),
            new FileColumn('ticket', $this->words->say('list.ticket')),
            new FileColumn('subject', $this->words->say('list.subject')),
            new FileColumn('customer', $this->words->say('list.customer')),
            new FileColumn('ticket_status', $this->words->say('list.status')),
            new FileColumn('priority', $this->words->dimension('priority')),
            new FileColumn('department', $this->words->dimension('department')),
            new FileColumn('queue', $this->words->dimension('queue')),
            ...($people ? [new FileColumn('agent', $this->words->dimension('agent'))] : []),
            new FileColumn('channel', $this->words->dimension('channel')),
            ...array_map(fn (string $dimension): FileColumn => new FileColumn($dimension, $this->words->dimension($dimension)), $extra),
            new FileColumn('phone', $this->words->say('list.phone')),
            new FileColumn('value', $this->words->say('list.value'), 'ratio'),
        ];
        $zone = new DateTimeZone($this->clock->timezone());
        $word = fn (string $dimension, ?string $value): ?string => $value === null ? null : $this->names->of($dimension, [$value], $viewer, $language)[$value]['label'];

        $said = fn (string $group, ?string $value): ?string => $value === null ? null : ($this->words->page("drill.{$group}.{$value}") ?? $value);

        return new FileTable($columns, function () use ($metric, $side, $ask, $viewer, $user, $language, $most, $people, $extra, $zone, $word, $said): iterable {
            $n = 0;
            foreach ($this->lists->all($metric->key, $side === 'of' || $side === 'per' ? $side : 'value', $ask->range, $ask->filters, $viewer, $user, $language) as $row) {
                if ($most !== null && $n++ >= $most) {
                    return;
                }
                $ticket = Cast::map($row['ticket'] ?? null);
                $chat = Cast::map($row['chat'] ?? null);
                $sms = Cast::map($row['sms'] ?? null);
                $department = Cast::str($row['department'] ?? null);
                $details = [];
                foreach (is_array($row['details'] ?? null) ? $row['details'] : [] as $detail) {
                    $detail = Cast::map($detail);
                    $details[Cast::str($detail['dimension'] ?? null) ?? ''] = Cast::str($detail['value'] ?? null);
                }
                $us = Cast::int($row['at_us'] ?? null);

                yield [
                    (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone($zone),
                    ($row['hidden'] ?? false) === true ? $this->words->say($department === null ? 'list.hidden_ticket' : 'list.hidden_ticket_in', ['department' => $department ?? '']) : (isset($ticket['number']) ? '#'.Cast::int($ticket['number']) : null),
                    Cast::str($ticket['subject'] ?? null),
                    Cast::str($ticket['customer'] ?? null) ?? Cast::str($chat['customer'] ?? null),
                    isset($ticket['status']) ? $said('status', Cast::str($ticket['status'])) : $said('sms_state', Cast::str($sms['state'] ?? null)),
                    $word('priority', Cast::str($ticket['priority'] ?? null)),
                    $department,
                    Cast::str($row['queue'] ?? null),
                    ...($people ? [Cast::str($row['agent'] ?? null)] : []),
                    $word('channel', Cast::str($row['channel'] ?? null)),
                    ...array_map(static fn (string $dimension): ?string => $details[$dimension] ?? null, $extra),
                    Cast::str($sms['phone'] ?? null),
                    Cast::number($row['value'] ?? null),
                ];
            }
        });
    }
}
