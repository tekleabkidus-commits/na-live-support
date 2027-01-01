<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Collects what a file will say. The numbers are what PanelReader answers for the same panel, range and filters on the page
 * (US-01) and the rows of DrillDown for a list; a live figure is left out and named (BR-03, AC-05).
 */
final class ExportContent
{
    /** A drawn list longer than this helps nobody; the file says that it was cut and where the rest is. */
    public const PDF_ROWS = 500;

    public function __construct(
        private readonly ExportPanels $panels,
        private readonly PanelReader $reader,
        private readonly PanelTables $tables,
        private readonly ListTables $lists,
        private readonly ExportWords $words,
        private readonly MetricRegistry $registry,
        private readonly FormulaCard $formula,
        private readonly ReportHealth $health,
        private readonly ReportClock $clock,
    ) {}

    /**
     * @param  array<string, string>  $swaps
     * @param  Closure(int, int): void  $step  how many of how many panels are done
     */
    public function collect(ExportTarget $target, ReportAsk $ask, ReportViewer $viewer, User $user, string $language, string $format, string $reference, array $swaps, bool $lastTry, Closure $step): FileContent
    {
        $sections = [];
        $skipped = [];
        /** @var array<string, Metric> $used */
        $used = [];
        if ($target->kind === 'list') {
            $metric = $this->registry->get($target->key);
            $used[$metric->key] = $metric;
            $cut = $format === 'pdf' ? self::PDF_ROWS : null;
            $title = $this->words->say('file.list_title', ['name' => $this->formula->fullLabel($metric)]);
            $sections[] = new FileSection($title, $this->lists->of($metric, $target->side, $ask, $viewer, $user, $language, $cut), null, $cut === null ? null : $this->words->say('file.list_cut', ['count' => $cut]));
            $step(1, 1);
        } else {
            ['title' => $title, 'panels' => $panels] = $this->panels->of($target, $user, $swaps);
            $cards = [];
            foreach ($panels as $i => $panel) {
                $spec = $panel['spec'];
                if ($spec === null) {
                    $skipped[] = ['title' => $panel['title'], 'reason' => 'needs_update', 'text' => $this->words->say('skipped.needs_update')];

                    continue;
                }
                // A dashboard's widget keeps its own comparison unless one is chosen for the whole dashboard, as on its page.
                $answer = $this->reader->read($spec, $ask->range, $ask->filters, $viewer, $language, $target->kind === 'dashboard' && $ask->compare === 'none' ? null : $ask->compare);
                $state = Cast::str($answer['state'] ?? null) ?? 'error';
                if ($state === 'error' && ! $lastTry) {
                    throw new RuntimeException('a panel could not be calculated: '.$panel['title']);
                }
                if (! in_array($state, ['ok', 'empty'], true)) {
                    $skipped[] = ['title' => $panel['title'], 'reason' => $state, 'text' => $this->why($state, $answer)];
                } else {
                    foreach ($spec->known($this->registry) as $metric) {
                        $used[$metric->key] = $metric;
                    }
                    if ($panel['card']) {
                        $cards[] = $answer; // the KPI row of a report is one table
                    } else {
                        $sections[] = new FileSection($panel['title'], $this->tables->of($answer), $answer, $this->note($answer, $state));
                    }
                }
                $step($i + 1, count($panels));
            }
            if ($cards !== []) {
                array_unshift($sections, new FileSection($this->words->say('file.key_figures'), $this->tables->cards($cards), ['type' => 'kpi_card', 'metrics' => array_merge(...array_map(static fn (array $card): array => is_array($card['metrics'] ?? null) ? array_values($card['metrics']) : [], $cards))]));
            }
        }

        $zone = new DateTimeZone($this->clock->timezone());
        $made = $this->local($this->clock->nowUs(), $zone);
        $name = Cast::str($user->getAttribute('name')) ?? $user->identifier();

        return new FileContent($title, $language, $name, $reference, $made, $this->facts($ask, $viewer, $language, $made, $name, $reference, $used, $zone), $sections, $skipped, array_values(array_map(fn (Metric $metric): array => [
            'key' => $metric->key, 'version' => $metric->version, 'label' => $this->formula->fullLabel($metric), 'sentence' => $this->sentence($metric),
        ], $used)));
    }

    /**
     * @param  array<string, Metric>  $used
     * @return list<array{key: string, label: string, value: string}>
     */
    private function facts(ReportAsk $ask, ReportViewer $viewer, string $language, DateTimeImmutable $made, string $name, string $reference, array $used, DateTimeZone $zone): array
    {
        $before = $ask->range->compared($ask->compare, $made);
        $facts = ['range' => $this->words->range($ask->range, $language)];
        if ($before !== null) {
            $facts['compared'] = $this->words->range($before, $language);
        }
        $filters = $this->words->filters($ask->filters, $viewer, $language);
        $facts['filters'] = $filters === [] ? $this->words->say('file.no_filters') : implode(' · ', array_map(static fn (array $filter): string => $filter['label'].': '.$filter['values'], $filters));
        if (array_filter($used, static fn (Metric $metric): bool => $metric->clock === 'business') !== []) {
            $facts['clock'] = $this->words->say('file.business_hours');
        }
        $facts += [
            'zone' => $zone->getName().' ('.$this->words->zone($made).')',
            'scope' => $this->words->scope($viewer, $language),
            'excluded' => $this->words->say('file.excluded'),
            'checked' => $this->checked($language, $zone),
            'made' => $this->words->moment($made, $language),
            'by' => $name,
            'reference' => $reference,
        ];

        $out = [];
        foreach ($facts as $key => $value) {
            $out[] = ['key' => $key, 'label' => $this->words->say('fact.'.$key), 'value' => $value];
        }

        return $out;
    }

    /** "figures verified …" or, as plainly, that they were not (NFR-06). */
    private function checked(string $language, DateTimeZone $zone): string
    {
        $health = $this->health->now();
        $clean = $health['clean_at_us'] === null ? null : $this->words->moment($this->local($health['clean_at_us'], $zone), $language);
        $text = match ($health['state']) {
            'verified' => $this->words->say('health.verified', ['at' => $clean ?? '']),
            'drift' => $this->words->say($clean === null ? 'health.drift_never' : 'health.drift', ['at' => $clean ?? '']),
            'renewing' => $this->words->say('health.renewing'),
            default => $this->words->say('health.unchecked'),
        };

        return $health['lagging'] ? $text.' '.$this->words->say('health.lagging', ['minutes' => (int) ceil($health['lag_seconds'] / 60)]) : $text;
    }

    /** @param array<string, mixed> $answer */
    private function why(string $state, array $answer): string
    {
        if ($state === 'needs_update') {
            $fault = Cast::map(is_array($answer['faults'] ?? null) ? ($answer['faults'][0] ?? null) : null);

            return Cast::str($fault['text'] ?? null) ?? $this->words->say('skipped.needs_update');
        }
        if ($state === 'unavailable') {
            return $this->words->say('skipped.unavailable', ['dimension' => $this->words->dimension(Cast::str($answer['dimension'] ?? null) ?? '')]);
        }

        return $this->words->say('skipped.'.$state);
    }

    /**
     * The sentence under a table: nothing counted, a filter that names something deleted (EC-11), or rows that are not here.
     *
     * @param  array<string, mixed>  $answer
     */
    private function note(array $answer, string $state): ?string
    {
        $gone = [];
        foreach (is_array($answer['gone'] ?? null) ? $answer['gone'] : [] as $one) {
            $gone[] = Cast::str(Cast::map($one)['label'] ?? null) ?? '';
        }
        $said = array_filter([
            $gone === [] ? null : $this->words->say('file.gone_filter', ['names' => implode(', ', $gone)]),
            $state === 'empty' ? $this->words->say('file.empty') : $this->more($answer),
        ], static fn (?string $one): bool => $one !== null);

        return $said === [] ? null : implode(' ', $said);
    }

    /** @param array<string, mixed> $answer */
    private function more(array $answer): ?string
    {
        $more = Cast::int($answer['more'] ?? 0);

        return $more > 0 ? $this->words->say('file.more', ['count' => $more]) : null;
    }

    private function sentence(Metric $metric): string
    {
        $card = $this->formula->of($metric);

        return trim((Cast::str($card['sentence'] ?? null) ?? '').' '.(Cast::str($card['counts'] ?? null) ?? ''));
    }

    private function local(int $us, DateTimeZone $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone($zone);
    }
}
