<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Sources\AiContactFacts;
use App\Domain\Reports\Sources\AiDecisionFacts;
use App\Domain\Reports\Sources\LineDayFacts;
use App\Domain\Reports\Sources\PlatformDayFacts;
use App\Domain\Reports\Sources\SmsFactSource;
use App\Domain\Reports\Sources\TokenFacts;
use App\Domain\Reports\Sources\WidgetDayFacts;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Some numbers change because time passes and not because anything happened: a customer has been silent for a day, a
 * receipt is overdue, a line has worked one more hour. No event says so. Once an hour everything whose moment came since
 * the last look is named, and the projector counts it like anything else.
 */
final class Rhythm
{
    /** Two looks may overlap; naming a thing twice is naming it once. */
    private const OVERLAP_US = 3_600_000_000;

    public function __construct(private readonly TenantContext $context, private readonly Touches $touches, private readonly ReportState $state, private readonly ReportClock $clock, private readonly TouchPlan $plan) {}

    /** @return int how many objects wait to be derived because of it */
    public function look(): int
    {
        $tenantId = $this->context->tenantId();
        $now = $this->clock->nowUs();
        $last = Cast::int($this->state->get('looked')['at_us'] ?? 0);
        $since = $last === 0 ? $now - 3 * 86_400_000_000 : $last - self::OVERLAP_US;
        // The instant lies between the two looks, or did so a day ago.
        $instant = "'epoch'::timestamptz + ? * interval '1 microsecond'";
        $between = static fn (string $column): string => "{$column} > {$instant} AND {$column} <= {$instant}";
        $aDayOld = static fn (string $column): string => "{$column} > {$instant} - interval '24 hours' AND {$column} <= {$instant} - interval '24 hours'";

        // A customer who said nothing for a day has ended the contact; an article read a day ago can be judged.
        $n = $this->touches->addWhere(AiContactFacts::TYPE, "SELECT DISTINCT conversation_id::text FROM ai_decisions WHERE tenant_id = ? AND surface = 'chatbot' AND conversation_id IS NOT NULL AND ".$aDayOld('created_at')
            ." UNION SELECT DISTINCT payload->>'conversation_id' FROM events WHERE tenant_id = ? AND name IN ('kb.article.viewed', 'kb.article.cited_by_ai') AND payload->>'conversation_id' IS NOT NULL AND ".$aDayOld('occurred_at'),
            [$tenantId, $since, $now, $tenantId, $since, $now]);
        // What became of an AI text is written down without an event: an agent threw a draft away, Doc 09 noted a result later than we looked.
        $n += $this->touches->addWhere(AiDecisionFacts::TYPE, "SELECT id::text FROM ai_decisions WHERE tenant_id = ? AND outcome IS NOT NULL AND created_at > {$instant} - interval '100 days' AND ".$between('updated_at'), [$tenantId, $since, $since, $now]);
        // An SMS whose receipt has not come within a day.
        $n += $this->touches->addWhere(SmsFactSource::TYPE, "SELECT id::text FROM sms_messages WHERE tenant_id = ? AND NOT is_test AND state = 'sent' AND ".$aDayOld('sent_at'), [$tenantId, $since, $now]);
        // The hours a line has worked, the widget's and the platform's counters of the day: from the day of the last look on.
        $days = "generate_series(('epoch'::timestamptz + ? * interval '1 microsecond' - interval '1 day')::date, clock_timestamp()::date + 1, interval '1 day') d";
        $n += $this->touches->addWhere(LineDayFacts::TYPE, "SELECT l.ref || '@' || d::date::text FROM (SELECT tenant_id, 'account:' || connection_id AS ref FROM telegram_business_connections UNION ALL SELECT tenant_id, 'bot:' || id::text FROM telegram_bots) l, {$days}
             WHERE l.tenant_id = ? AND d <= clock_timestamp()", [$since, $tenantId]);
        $n += $this->touches->addWhere(WidgetDayFacts::TYPE, "SELECT widget_id::text || '@' || day::text FROM widget_health_counters WHERE tenant_id = ? AND day >= ('epoch'::timestamptz + ? * interval '1 microsecond' - interval '1 day')::date", [$tenantId, $since]);
        $n += $this->touches->addWhere(PlatformDayFacts::TYPE, "SELECT d::date::text FROM {$days} WHERE d <= clock_timestamp()", [$since]);
        // An API key becomes one that nobody uses, or its time is over. There are few of them.
        $n += $this->touches->addWhere(TokenFacts::TYPE, 'SELECT id::text FROM personal_access_tokens WHERE tenant_id = ?', [$tenantId]);
        $this->trials();
        $this->state->put('looked', ['at_us' => $now]);

        return $n;
    }

    /** A widget's test mode is switched without an event, and with it all that ever came through the widget counts or does not. */
    private function trials(): void
    {
        $now = Cast::strings(DB::table('widgets')->where('tenant_id', $this->context->tenantId())->where('test_mode', true)->orderBy('id')->pluck('id')->all());
        $last = $this->state->get('trials')['widgets'] ?? null;
        if ($last === $now) {
            return;
        }
        $known = is_array($last) ? Cast::strings($last) : $now; // never looked before: what is counted was counted as it is now
        foreach ([...array_diff($now, $known), ...array_diff($known, $now)] as $widgetId) {
            $this->plan->wholeWidget($widgetId);
        }
        $this->state->put('trials', ['widgets' => $now]);
    }
}
