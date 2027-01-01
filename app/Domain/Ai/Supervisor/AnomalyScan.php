<?php

declare(strict_types=1);

namespace App\Domain\Ai\Supervisor;

use App\Domain\Ai\DecisionLog\DecisionLogScope;
use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * FR-17 anomaly_scan (hourly): volume / intent / sentiment DELTAS vs
 * baseline → alerts ("withdrawal complaints +240% since 14:00").
 *
 * FILED INTERPRETATION: the deltas are ARITHMETIC over the classification
 * rows (the decision log is the source, N-14: spam-classified rows are
 * excluded), never a model's opinion — the alert text is an i18n TEMPLATE
 * keyed by the numbers (N-03), so an alert can be reproduced from the
 * aggregates and costs nothing. Baseline = the same clock hour's mean over
 * the prior 7 days (shift-shaped traffic compared like with like). Gates:
 * a minimum current volume (noise floor) and a delta threshold, both
 * registered settings. Window boundaries are DB time (C-11).
 */
final class AnomalyScan
{
    /** The key in the decision row: the alerts for a reader without the RG key. */
    public const WITHOUT_RG = 'alerts_without_rg';

    public function __construct(
        private readonly SupervisorLog $log,
        private readonly SettingsRepository $settings,
        private readonly SupervisorGate $gate,
        private readonly EventPublisher $events,
        private readonly TenantContext $context,
        private readonly DecisionLogScope $scope,
    ) {}

    /**
     * @return array{paused: ?string, alerts: list<array<string, mixed>>, decision_id: ?string}
     */
    public function run(): array
    {
        if (($paused = $this->gate->paused('fast')) !== null) {
            $this->log->write('anomaly_scan', 'paused', ['reason' => $paused]);

            return ['paused' => $paused, 'alerts' => [], 'decision_id' => null];
        }

        $minVolume = $this->int('ai.supervisor.anomaly_min_volume', 5);
        $deltaPct = $this->int('ai.supervisor.anomaly_delta_pct', 200);

        $found = $this->scope->numbers(fn (): array => $this->look($minVolume, $deltaPct, withRg: true));
        $withoutRg = $this->scope->numbers(fn (): array => $this->look($minVolume, $deltaPct, withRg: false))['alerts'];
        $alerts = $found['alerts'];

        $decisionId = $this->log->write('anomaly_scan', 'anomaly_scan', [
            'since' => $found['since'], 'volume' => $found['volume'],
            'alerts' => $alerts, self::WITHOUT_RG => $withoutRg, 'thresholds' => ['min_volume' => $minVolume, 'delta_pct' => $deltaPct],
        ]);

        // FR-21 (amendment 7->9): one ai.anomaly.detected per alert — identifiers
        // + categories only; T-03: published inside a transaction.
        $name = static fn (array $alert): string => (is_string($alert['kind'] ?? null) ? $alert['kind'] : '').':'.(is_string($alert['intent'] ?? null) ? $alert['intent'] : 'all');
        $all = array_map($name, $alerts);
        $rest = array_map($name, $withoutRg);
        if ($alerts !== [] || $withoutRg !== []) {
            $tenantId = $this->context->tenantId();
            DB::transaction(function () use ($all, $rest, $decisionId, $tenantId): void {
                foreach (array_unique([...$all, ...$rest]) as $alert) {
                    [$kind, $intent] = explode(':', $alert, 2);
                    $this->events->publish('ai.anomaly.detected', [
                        'tenant_id' => $tenantId, 'decision_id' => $decisionId, 'kind' => $kind, 'intent' => $intent,
                        'readers' => ! in_array($alert, $rest, true) ? 'with_rg_key' : (in_array($alert, $all, true) ? 'all' : 'without_rg_key'),
                    ]);
                }
            });
        }

        return ['paused' => null, 'alerts' => $alerts, 'decision_id' => $decisionId];
    }

    /**
     * The same look twice: with every row, and as a reader without the RG key may know it (Doc 08 BR-03).
     *
     * @return array{since: string, volume: array{current: int, baseline: float}, alerts: list<array<string, mixed>>}
     */
    private function look(int $minVolume, int $deltaPct, bool $withRg): array
    {
        // FR-18: the conversations of a switched-off channel or bot are left out — now and in the comparison.
        $seen = KillSwitches::notStopped('supervisor', 'ai_decisions.conversation_id').($withRg ? '' : ' AND '.$this->scope->rgAbsent('ai_decisions', static fn (string $row): string => "{$row}.created_at >= (SELECT clock_timestamp() - interval '8 days')"));

        /** @var list<object{intent: string, current: int|string, baseline: string|float|null}> $rows */
        $rows = DB::select(<<<SQL
            WITH win AS (
                SELECT date_trunc('hour', clock_timestamp()) - interval '1 hour' AS start_at,
                       date_trunc('hour', clock_timestamp()) AS end_at
            ),
            cur AS (
                SELECT intent, count(*) AS n
                  FROM ai_decisions, win
                 WHERE task = 'classify_message' AND intent IS NOT NULL AND intent <> 'spam' AND {$seen}
                   AND created_at >= win.start_at AND created_at < win.end_at
                 GROUP BY intent
            ),
            base AS (
                SELECT intent, count(*) / 7.0 AS n
                  FROM ai_decisions, win
                 WHERE task = 'classify_message' AND intent IS NOT NULL AND intent <> 'spam' AND {$seen}
                   AND created_at >= win.start_at - interval '7 days' AND created_at < win.start_at
                   AND extract(hour from created_at) = extract(hour from win.start_at)
                 GROUP BY intent
            )
            SELECT coalesce(cur.intent, base.intent) AS intent, coalesce(cur.n, 0) AS current, coalesce(base.n, 0) AS baseline
              FROM cur FULL OUTER JOIN base ON base.intent = cur.intent
        SQL);

        $sentiment = DB::selectOne(<<<SQL
            WITH win AS (
                SELECT date_trunc('hour', clock_timestamp()) - interval '1 hour' AS start_at,
                       date_trunc('hour', clock_timestamp()) AS end_at
            )
            SELECT avg((response_payload->'classification'->>'sentiment')::numeric) FILTER (WHERE created_at >= win.start_at AND created_at < win.end_at) AS current,
                   avg((response_payload->'classification'->>'sentiment')::numeric) FILTER (WHERE created_at >= win.start_at - interval '7 days' AND created_at < win.start_at) AS baseline,
                   to_char(win.start_at AT TIME ZONE 'UTC', 'HH24:MI') AS since
              FROM ai_decisions, win
             WHERE task = 'classify_message' AND intent <> 'spam' AND {$seen} AND jsonb_exists(response_payload, 'classification')
             GROUP BY win.start_at
        SQL);

        $since = is_object($sentiment) && is_string($sentiment->since ?? null) ? $sentiment->since : '00:00';
        $alerts = [];
        $volumeCurrent = 0;
        $volumeBaseline = 0.0;
        foreach ($rows as $row) {
            $current = (int) $row->current;
            $baseline = (float) ($row->baseline ?? 0);
            $volumeCurrent += $current;
            $volumeBaseline += $baseline;
            if ($current < $minVolume) {
                continue;
            }
            $pct = $baseline <= 0 ? null : (int) round((($current - $baseline) / $baseline) * 100);
            if ($pct === null || $pct >= $deltaPct) {
                $alerts[] = ['kind' => 'intent', 'intent' => $row->intent, 'current' => $current, 'baseline' => round($baseline, 1), 'delta_pct' => $pct, 'since' => $since,
                    'i18n' => ['key' => $pct === null ? 'ai.supervisor.anomaly.intent_new' : 'ai.supervisor.anomaly.intent_delta', 'params' => ['intent' => $row->intent, 'pct' => $pct, 'since' => $since]]];
            }
        }
        if ($volumeCurrent >= $minVolume && $volumeBaseline > 0) {
            $pct = (int) round((($volumeCurrent - $volumeBaseline) / $volumeBaseline) * 100);
            if ($pct >= $deltaPct) {
                $alerts[] = ['kind' => 'volume', 'current' => $volumeCurrent, 'baseline' => round($volumeBaseline, 1), 'delta_pct' => $pct, 'since' => $since,
                    'i18n' => ['key' => 'ai.supervisor.anomaly.volume_delta', 'params' => ['pct' => $pct, 'since' => $since]]];
            }
        }
        if (is_object($sentiment) && is_numeric($sentiment->current ?? null) && is_numeric($sentiment->baseline ?? null) && $volumeCurrent >= $minVolume) {
            $drop = (float) $sentiment->baseline - (float) $sentiment->current;
            if ($drop >= 1.0) { // a full point on the −2..+2 scale
                $alerts[] = ['kind' => 'sentiment', 'current' => round((float) $sentiment->current, 2), 'baseline' => round((float) $sentiment->baseline, 2), 'since' => $since,
                    'i18n' => ['key' => 'ai.supervisor.anomaly.sentiment_drop', 'params' => ['drop' => round($drop, 1), 'since' => $since]]];
            }
        }

        return ['since' => $since, 'volume' => ['current' => $volumeCurrent, 'baseline' => round($volumeBaseline, 1)], 'alerts' => $alerts];
    }

    /**
     * The alerts of a stored scan that this reader may know. A scan from before the second list has no such list: then
     * the alerts about one ordinary topic count, and the sums over all rows (volume, sentiment) do not.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<array<array-key, mixed>>
     */
    public static function alertsFor(array $payload, bool $seesRgSums): array
    {
        $second = array_key_exists(self::WITHOUT_RG, $payload);
        $alerts = $payload[$seesRgSums || ! $second ? 'alerts' : self::WITHOUT_RG] ?? null;
        $alerts = array_values(array_filter(is_array($alerts) ? $alerts : [], 'is_array'));

        return $seesRgSums || $second ? $alerts : array_values(array_filter($alerts, static fn (array $a): bool => ($a['kind'] ?? null) === 'intent' && ($a['intent'] ?? null) !== 'rg_risk'));
    }

    private function int(string $key, int $default): int
    {
        $raw = $this->settings->get($key);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }
}
