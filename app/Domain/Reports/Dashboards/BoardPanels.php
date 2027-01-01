<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use InvalidArgumentException;

/**
 * What each widget shows one viewer. The numbers and every refusal come from PanelReader, as on the report pages; a widget
 * that has grown old answers "needs update" here too, so a save-time rule is also a render-time rule (T-07, AC-08). Only a
 * live widget takes one more step: its value is on the live floor (BR-03).
 */
final class BoardPanels
{
    public function __construct(private readonly PanelReader $panels, private readonly LiveTier $live) {}

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  bool  $inPerson  the viewer sits at this screen as themselves: no wall, no preview as somebody else
     * @param  bool  $wall  a screen on the wall, read by whoever walks past
     * @return array<string, array<string, mixed>> by widget id
     */
    public function read(array $widgets, ReportAsk $ask, ReportViewer $viewer, string $language, bool $inPerson = false, bool $wall = false): array
    {
        $out = [];
        foreach ($widgets as $widget) {
            try {
                $out[$widget->id] = $this->one($widget->panel(), $ask, $viewer, $language, $inPerson, $wall);
            } catch (InvalidArgumentException $e) {
                $out[$widget->id] = ['type' => is_string($widget->spec['type'] ?? null) ? $widget->spec['type'] : '', 'by' => [], 'title' => is_string($widget->spec['title'] ?? null) ? $widget->spec['title'] : null, 'options' => (object) [],
                    'state' => 'needs_update', 'faults' => [['code' => 'filter_unknown', 'text' => $e->getMessage()]]];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function one(PanelSpec $spec, ReportAsk $ask, ReportViewer $viewer, string $language, bool $inPerson, bool $wall): array
    {
        // A comparison chosen for the whole dashboard goes before the widget's own.
        $panel = $this->panels->read($spec, $ask->range, $ask->filters, $viewer, $language, $ask->compare === 'none' ? null : $ask->compare);

        return $panel['state'] === 'live' ? $this->live->fill($panel, $spec, $viewer, $inPerson, $wall) : $panel;
    }
}
