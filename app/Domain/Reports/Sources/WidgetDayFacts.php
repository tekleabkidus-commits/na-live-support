<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use Illuminate\Support\Facades\DB;

/**
 * The widget's own counters for one local day (Doc 13 T-08). They exist per day only, so every number made of them has
 * the day as its smallest grain. A widget in test mode gives nothing (BR-02). The source is "{widget id}@{day}".
 */
final class WidgetDayFacts implements FactSource
{
    public const TYPE = 'widget_day';

    private const COUNTERS = ['loads' => 'widget.loaded', 'opens' => 'widget.opened', 'errors' => 'widget.failed', 'mount_fail_csp' => 'widget.failed', 'proactive_shown' => 'widget.invited', 'proactive_accepted' => 'widget.invitation_taken'];

    public function __construct(private readonly ReportClock $clock) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return "SELECT widget_id::text || '@' || day::text FROM widget_health_counters WHERE tenant_id = ?";
    }

    public function within(): string
    {
        return ' AND day <= ?::timestamptz::date AND day >= ?::timestamptz::date - 1';
    }

    public function facts(string $sourceId): array
    {
        [$widgetId, $day] = [...explode('@', $sourceId, 2), ''];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return [];
        }
        /** @var object{loads: int|string, opens: int|string, errors: int|string, mount_fail_csp: int|string, proactive_shown: int|string, proactive_accepted: int|string, us: int|string}|null $row */
        $row = DB::selectOne('SELECT h.loads, h.opens, h.errors, h.mount_fail_csp, h.proactive_shown, h.proactive_accepted, '.EventTime::us('(h.day::timestamp AT TIME ZONE ?)').' AS us
               FROM widget_health_counters h JOIN widgets w ON w.id = h.widget_id WHERE h.widget_id = ? AND h.day = ?::date AND NOT w.test_mode', [$this->clock->timezone(), $widgetId, $day]);
        if ($row === null) {
            return [];
        }
        $facts = [];
        foreach (self::COUNTERS as $column => $fact) {
            $count = (int) $row->{$column};
            if ($count > 0) {
                $facts[] = new Fact($fact, (int) $row->us, (float) $count, dims: ['endpoint' => $widgetId, 'kind' => $column], refType: 'widget', refId: $widgetId);
            }
        }

        return $facts;
    }
}
