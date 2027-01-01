<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/** The sentences of a file, a dialog and a schedule about range, filters and scope: said the same way in all three. */
final class ExportWords
{
    public function __construct(private readonly Names $names, private readonly MetricRegistry $registry, private readonly FormulaCard $formula) {}

    /** @param array<string, string|int> $fill */
    public function say(string $key, array $fill = []): string
    {
        $text = __('reports_exports.'.$key, $fill);

        return is_string($text) ? $text : $key;
    }

    /** "1–31 July 2025", "28 July – 3 August 2025", "2 August 2025". */
    public function range(ReportRange $range, string $language, bool $short = false): string
    {
        $first = self::said($range->start, $language);
        $last = self::said($range->end->modify('-1 second'), $language);
        $month = $short ? 'MMM' : 'MMMM';

        return match (true) {
            $first->isSameDay($last) => $first->isoFormat("D {$month} YYYY"),
            $first->format('Y-m') === $last->format('Y-m') => $first->isoFormat('D').'–'.$last->isoFormat("D {$month} YYYY"),
            $first->year === $last->year => $first->isoFormat("D {$month}").' – '.$last->isoFormat("D {$month} YYYY"),
            default => $first->isoFormat("D {$month} YYYY").' – '.$last->isoFormat("D {$month} YYYY"),
        };
    }

    /** "2 August 2025, 09:14 EAT" */
    public function moment(DateTimeImmutable $at, string $language): string
    {
        return self::said($at, $language)->isoFormat('D MMM YYYY, HH:mm').' '.$this->zone($at);
    }

    public static function said(DateTimeImmutable $at, string $language): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->locale($language);

        return $local instanceof CarbonImmutable ? $local : CarbonImmutable::instance($at);
    }

    /** The short name of a zone where it has one ("EAT"), else its difference to UTC. */
    public function zone(DateTimeImmutable $at): string
    {
        $name = $at->format('T');

        return preg_match('/^[A-Z]{2,5}$/', $name) === 1 ? $name : 'UTC'.$at->format('P');
    }

    /**
     * The chosen filters, one line for each dimension: "Queue: Deposits, Withdrawals".
     *
     * @return list<array{dimension: string, label: string, values: string}>
     */
    public function filters(ReportFilters $filters, ReportViewer $viewer, string $language): array
    {
        $out = [];
        foreach ($filters->chosen as $dimension => $values) {
            $names = $this->names->chosen($dimension, $values, $viewer, $language);
            $written = array_map(fn (string $value): string => $names[$value]['label'].($names[$value]['deleted'] ? ' '.$this->say('file.deleted') : ''), $values);
            $out[] = ['dimension' => $dimension, 'label' => $this->heading($dimension), 'values' => implode(', ', $written)];
        }

        return $out;
    }

    public function dimension(string $dimension): string
    {
        $text = __('reports.dimension.'.$dimension);

        return is_string($text) && $text !== 'reports.dimension.'.$dimension ? $text : $dimension;
    }

    /** The same word where it begins: the head of a column, the front of a filter. */
    public function heading(string $dimension): string
    {
        $text = $this->dimension($dimension);

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /** Whose eyes: "all departments, individual agent figures included" (SEC-03, B5-I09). */
    public function scope(ReportViewer $viewer, string $language): string
    {
        $where = match ($viewer->scope) {
            'All' => $this->say('scope.all'),
            'Dept' => $this->say('scope.departments', ['names' => $this->list('department', $viewer->departmentIds, $viewer, $language)]),
            'Team' => $this->say('scope.teams', ['names' => $this->list('team', $viewer->teamIds, $viewer, $language)]),
            'Own' => $this->say('scope.own'),
            default => $this->say('scope.none'),
        };

        return $where.', '.$this->say($viewer->seesPeople ? 'scope.people' : 'scope.no_people');
    }

    /** Only where it reaches: "Payments", "all departments". */
    public function reach(ReportViewer $viewer, string $language): string
    {
        return match ($viewer->scope) {
            'All' => $this->say('scope.all'),
            'Dept' => $this->list('department', $viewer->departmentIds, $viewer, $language),
            'Team' => $this->list('team', $viewer->teamIds, $viewer, $language),
            'Own' => $this->say('scope.own'),
            default => $this->say('scope.none'),
        };
    }

    /** What a panel is called: its own title, the page's word for it, or the numbers in it. */
    public function panel(PanelSpec $spec, ?string $family = null, ?string $name = null): string
    {
        if ($spec->title !== null && trim($spec->title) !== '') {
            return $spec->title;
        }
        $title = $family === null || $name === null ? null : $this->page("page.{$family}.{$name}.title");
        if ($title !== null) {
            return $title;
        }
        $labels = array_map(fn ($metric): string => $this->formula->label($metric), $spec->known($this->registry));

        return $labels === [] ? $this->say('file.panel') : implode(', ', array_values(array_unique($labels)));
    }

    public function family(string $family): string
    {
        return $this->page("family.{$family}.title") ?? ucfirst($family);
    }

    /** What a target is called, without reading any number. */
    public function target(ExportTarget $target): string
    {
        return match ($target->kind) {
            'report' => $this->family($target->key),
            'list' => $this->say('file.list_title', ['name' => ($metric = $this->registry->find($target->key)) === null ? $target->key : $this->formula->fullLabel($metric)]),
            default => Cast::str(DB::table('report_dashboards')->where('id', $target->key)->value('name')) ?? $this->say('file.dashboard'),
        };
    }

    /**
     * The chips of the dialog, the list and the editor: range, comparison, filters.
     *
     * @return list<string>
     */
    public function chips(ReportAsk $ask, ReportViewer $viewer, string $language, DateTimeImmutable $now): array
    {
        $before = $ask->range->compared($ask->compare, $now);

        return [
            $this->range($ask->range, $language),
            ...($before === null ? [] : [$this->say('file.against', ['range' => $this->range($before, $language)])]),
            ...array_column($this->filters($ask->filters, $viewer, $language), 'values'),
        ];
    }

    /** A word of the report pages, so that a file calls a thing what the page calls it. */
    public function page(string $key): ?string
    {
        // Asked without the chain of languages: a tile has no title of its own, and that is no missing translation.
        $text = Lang::get('reports_pages.'.$key, [], null, false);

        return is_string($text) && $text !== 'reports_pages.'.$key ? $text : null;
    }

    /** @param list<string> $ids */
    private function list(string $dimension, array $ids, ReportViewer $viewer, string $language): string
    {
        return $ids === [] ? $this->say('scope.none') : implode(', ', array_column($this->names->of($dimension, $ids, $viewer, $language), 'label'));
    }
}
