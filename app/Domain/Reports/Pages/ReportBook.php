<?php

declare(strict_types=1);

namespace App\Domain\Reports\Pages;

use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Registry\MetricRegistry;
use InvalidArgumentException;

/**
 * FR-07: what stands on each prebuilt report, as data. One anatomy for all of them (design B5-S05): the KPI row, the
 * primary chart, the breakdown table, then what else belongs to the family. The words are in reports.page.{family}.
 */
final class ReportBook
{
    /** The global filter bar, on every report. */
    public const FILTERS = ['department', 'queue', 'team', 'agent', 'channel', 'language', 'tag', 'priority'];

    /** @var array<string, array{filters: list<string>, head: string, kpis: list<string>, panels: array<string, array<string, mixed>>}> */
    private const PAGES = [
        'agent' => [
            'filters' => [],
            'head' => 'tickets.frt_bh.median',
            'kpis' => ['agent.handled', 'agent.resolved', 'agent.reopen_rate', 'tickets.frt_bh.median', 'csat.human.avg', 'agent.tickets_per_active_hour'],
            'panels' => [
                'frt' => ['type' => 'line', 'metrics' => ['tickets.frt_bh.median'], 'role' => 'primary'],
                'by_agent' => ['type' => 'table', 'metrics' => ['agent.handled', 'agent.resolved', 'agent.reopen_rate', 'tickets.frt_bh.median', 'agent.response_time.avg', 'tickets.resolution_time_bh.median', 'csat.human.avg', 'csat.human.count', 'agent.escalated', 'agent.active_time'], 'by' => ['agent'], 'role' => 'breakdown'],
                'by_team' => ['type' => 'table', 'metrics' => ['agent.handled', 'agent.resolved', 'agent.reopen_rate', 'tickets.frt_bh.median', 'tickets.resolution_time_bh.median', 'csat.human.avg'], 'by' => ['team'], 'role' => 'breakdown'],
                'resolution' => ['type' => 'line', 'metrics' => ['tickets.resolution_time_bh.median', 'tickets.resolution_time_bh.p90'], 'role' => 'extra'],
                'assist' => ['type' => 'line', 'metrics' => ['agent.ai_assist_rate'], 'role' => 'extra'],
                'macros' => ['type' => 'bar', 'metrics' => ['agent.macros_used'], 'by' => ['macro'], 'role' => 'extra', 'options' => ['limit' => 10]],
            ],
        ],
        'team' => [
            'filters' => [],
            'head' => 'tickets.backlog',
            'kpis' => ['queue.volume_in', 'queue.volume_out', 'tickets.backlog', 'sla.attainment', 'team.utilisation', 'queue.wait.p90'],
            'panels' => [
                'flow' => ['type' => 'line', 'metrics' => ['queue.volume_in', 'queue.volume_out'], 'role' => 'primary'],
                'by_queue' => ['type' => 'table', 'metrics' => ['queue.volume_in', 'queue.volume_out', 'tickets.backlog', 'sla.attainment', 'queue.wait.median', 'queue.wait.p90', 'queue.throughput'], 'by' => ['queue'], 'role' => 'breakdown'],
                'age' => ['type' => 'bar', 'metrics' => ['tickets.backlog_age'], 'by' => ['opened'], 'role' => 'extra', 'options' => ['draw' => 'steps', 'limit' => 100]],
                'backlog' => ['type' => 'line', 'metrics' => ['tickets.backlog'], 'by' => ['queue'], 'role' => 'extra'],
                'busy_hours' => ['type' => 'heatmap', 'metrics' => ['queue.volume_in'], 'role' => 'extra'],
                'stages' => ['type' => 'bar', 'metrics' => ['sla.attainment'], 'by' => ['stage'], 'role' => 'extra'],
                'balance' => ['type' => 'line', 'metrics' => ['team.balance'], 'role' => 'extra'],
                'utilisation' => ['type' => 'line', 'metrics' => ['team.utilisation'], 'role' => 'extra'],
                'rescues' => ['type' => 'bar', 'metrics' => ['tickets.rescued'], 'by' => ['reason'], 'role' => 'extra'],
                'rules' => ['type' => 'bar', 'metrics' => ['automation.runs'], 'by' => ['rule'], 'role' => 'extra', 'options' => ['limit' => 10]],
                'other' => ['type' => 'kpi_card', 'metrics' => ['queue.starved', 'queue.no_skill', 'tickets.transferred', 'tickets.merge_rate'], 'role' => 'extra'],
            ],
        ],
        'customer' => [
            'filters' => [],
            'head' => 'csat.avg',
            'kpis' => ['tickets.created', 'tickets.closed', 'customers.repeat_rate', 'csat.avg', 'kb.deflection_rate'],
            'panels' => [
                'repeat' => ['type' => 'line', 'metrics' => ['customers.repeat_rate'], 'role' => 'primary'],
                'intents' => ['type' => 'bar', 'metrics' => ['customers.intents'], 'by' => ['intent'], 'role' => 'breakdown'],
                'satisfaction' => ['type' => 'bar', 'metrics' => ['csat.distribution'], 'by' => ['score'], 'role' => 'extra', 'options' => ['draw' => 'steps']],
                'created' => ['type' => 'line', 'metrics' => ['tickets.created', 'tickets.closed'], 'role' => 'extra'],
                'sources' => ['type' => 'pie', 'metrics' => ['tickets.created'], 'by' => ['source'], 'role' => 'extra'],
                'articles' => ['type' => 'table', 'metrics' => ['kb.views', 'kb.inserts', 'kb.deflected', 'kb.deflection_rate', 'kb.helpful_rate', 'kb.vote_anomalies'], 'by' => ['article'], 'role' => 'extra', 'options' => ['limit' => 20]],
                'answers' => ['type' => 'kpi_card', 'metrics' => ['csat.answer_rate', 'customers.new', 'customers.merged', 'customers.repeats'], 'role' => 'extra'],
            ],
        ],
        'ai' => [
            'filters' => ['intent', 'endpoint'],
            'head' => 'ai.resolution_rate',
            'kpis' => ['ai.handoff_rate', 'ai.unanswered', 'ai.cost_per_resolution', 'ai.answer_time.median'],
            'panels' => [
                'triad' => ['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate', 'csat.human.avg'], 'role' => 'triad'],
                'over_time' => ['type' => 'line', 'metrics' => ['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate'], 'role' => 'primary'],
                'intents' => ['type' => 'table', 'metrics' => ['ai.contacts', 'ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate', 'ai.handoff_rate'], 'by' => ['channel'], 'role' => 'breakdown'],
                'handoffs' => ['type' => 'pie', 'metrics' => ['ai.handoffs'], 'by' => ['reason'], 'role' => 'extra'],
                'calibration' => ['type' => 'table', 'metrics' => ['ai.confidence', 'ai.confidence_claimed', 'ai.confidence_kept'], 'by' => ['step'], 'role' => 'extra', 'options' => ['draw' => 'steps']],
                'unanswered' => ['type' => 'bar', 'metrics' => ['ai.unanswered'], 'by' => ['intent'], 'role' => 'extra', 'options' => ['limit' => 10]],
                'cost' => ['type' => 'line', 'metrics' => ['ai.cost'], 'role' => 'extra'],
                'cost_by_task' => ['type' => 'table', 'metrics' => ['ai.cost', 'ai.tokens'], 'by' => ['task'], 'role' => 'extra'],
                'incidents' => ['type' => 'bar', 'metrics' => ['ai.provider_changes'], 'by' => ['provider', 'status'], 'role' => 'extra'],
            ],
        ],
        'telegram' => [
            'filters' => ['connection', 'endpoint'],
            'head' => 'telegram.delivery_rate',
            'kpis' => ['telegram.messages_in', 'telegram.messages_out', 'telegram.delivery_rate', 'telegram.media', 'telegram.windows_expired', 'telegram.reengagement_rate'],
            'panels' => [
                'traffic' => ['type' => 'line', 'metrics' => ['telegram.messages_in', 'telegram.messages_out'], 'role' => 'primary'],
                'by_connection' => ['type' => 'table', 'metrics' => ['telegram.messages_in', 'telegram.messages_out', 'telegram.delivery_rate', 'telegram.failures', 'telegram.active_chats', 'telegram.line_availability', 'telegram.windows_calibrated'], 'by' => ['connection'], 'role' => 'breakdown'],
                'health' => ['type' => 'line', 'metrics' => ['telegram.line_availability'], 'by' => ['connection'], 'filters' => ['line' => ['account']], 'role' => 'extra', 'options' => ['draw' => 'strip']],
                'bots' => ['type' => 'line', 'metrics' => ['telegram.line_availability'], 'by' => ['endpoint'], 'filters' => ['line' => ['bot']], 'role' => 'extra', 'options' => ['draw' => 'strip']],
                'failures' => ['type' => 'bar', 'metrics' => ['telegram.failures'], 'by' => ['reason'], 'role' => 'extra'],
                'media' => ['type' => 'pie', 'metrics' => ['telegram.media'], 'by' => ['kind'], 'role' => 'extra'],
                'active' => ['type' => 'line', 'metrics' => ['telegram.active_chats'], 'role' => 'extra'],
                'blocked' => ['type' => 'kpi_card', 'metrics' => ['telegram.blocked', 'telegram.windows_calibrated'], 'role' => 'extra'],
            ],
        ],
        'livechat' => [
            'filters' => ['endpoint'],
            'head' => 'livechat.chats_started',
            'kpis' => ['livechat.loads', 'livechat.opens', 'livechat.chats_started', 'livechat.ai_resolved', 'livechat.error_rate', 'livechat.proactive_rate'],
            'panels' => [
                'promise' => ['type' => 'bar', 'metrics' => ['livechat.wait_kept'], 'by' => ['band'], 'role' => 'primary', 'options' => ['draw' => 'steps']],
                'by_widget' => ['type' => 'table', 'metrics' => ['livechat.loads', 'livechat.opens', 'livechat.chats_started', 'livechat.ai_resolved', 'livechat.handoffs', 'livechat.error_rate', 'livechat.proactive_rate'], 'by' => ['endpoint'], 'role' => 'breakdown'],
                'chats' => ['type' => 'line', 'metrics' => ['livechat.opens', 'livechat.chats_started'], 'role' => 'extra'],
                'wait' => ['type' => 'line', 'metrics' => ['livechat.wait.median', 'livechat.wait.p90'], 'role' => 'extra'],
                'handoffs' => ['type' => 'pie', 'metrics' => ['livechat.handoffs'], 'by' => ['reason'], 'role' => 'extra'],
            ],
        ],
        'sms' => [
            'filters' => ['template', 'gateway', 'country', 'campaign'],
            'head' => 'sms.delivery_rate',
            'kpis' => ['sms.sent', 'sms.delivered', 'sms.delivery_rate', 'sms.optout_rate', 'sms.receipt_time.p90', 'sms.cost'],
            'panels' => [
                'delivery' => ['type' => 'line', 'metrics' => ['sms.sent', 'sms.delivered', 'sms.undelivered', 'sms.expired'], 'role' => 'primary'],
                'by_gateway' => ['type' => 'table', 'metrics' => ['sms.sent', 'sms.delivered', 'sms.undelivered', 'sms.expired', 'sms.receipts_missing', 'sms.contradictions', 'sms.cost'], 'by' => ['gateway', 'country'], 'role' => 'breakdown'],
                'by_template' => ['type' => 'table', 'metrics' => ['sms.sent', 'sms.delivery_rate', 'sms.segments', 'sms.cost', 'sms.cost_per_message'], 'by' => ['template'], 'role' => 'extra'],
                'skipped' => ['type' => 'bar', 'metrics' => ['sms.skipped'], 'by' => ['reason'], 'role' => 'extra'],
                'failed' => ['type' => 'bar', 'metrics' => ['sms.failed'], 'by' => ['reason'], 'role' => 'extra'],
                'receipts' => ['type' => 'line', 'metrics' => ['sms.receipt_time.median', 'sms.receipt_time.p90'], 'role' => 'extra'],
                'spend' => ['type' => 'line', 'metrics' => ['sms.cost'], 'role' => 'extra'],
            ],
        ],
        'sla' => [
            'filters' => ['policy', 'stage'],
            'head' => 'sla.attainment',
            'kpis' => ['sla.attainment', 'sla.breaches', 'sla.save_rate', 'sla.pause_share'],
            'panels' => [
                'attainment' => ['type' => 'line', 'metrics' => ['sla.attainment'], 'role' => 'primary'],
                'by_policy' => ['type' => 'table', 'metrics' => ['sla.attainment', 'sla.met', 'sla.breaches', 'sla.save_rate', 'sla.time_to_breach.median'], 'by' => ['policy', 'stage'], 'role' => 'breakdown'],
                'by_priority' => ['type' => 'bar', 'metrics' => ['sla.attainment'], 'by' => ['priority'], 'role' => 'extra'],
                'breaches' => ['type' => 'line', 'metrics' => ['sla.breaches'], 'by' => ['stage'], 'role' => 'extra'],
                'time_to_breach' => ['type' => 'table', 'metrics' => ['sla.breaches', 'sla.time_to_breach.median', 'sla.time_to_breach.p90'], 'by' => ['stage'], 'role' => 'extra'],
                'pauses' => ['type' => 'pie', 'metrics' => ['sla.pause_time'], 'by' => ['reason'], 'role' => 'extra'],
                'when' => ['type' => 'heatmap', 'metrics' => ['sla.breaches'], 'role' => 'extra'],
            ],
        ],
        'platform' => [
            'filters' => [],
            'head' => 'signin.failure_rate',
            'kpis' => ['signin.failure_rate', 'signin.failures', 'rights.high_risk', 'rights.denied', 'tokens.unused', 'exports.transcripts'],
            'panels' => [
                'signins' => ['type' => 'line', 'metrics' => ['signin.failures'], 'role' => 'primary'],
                'reasons' => ['type' => 'table', 'metrics' => ['signin.failures'], 'by' => ['reason'], 'role' => 'breakdown'],
                'rights' => ['type' => 'bar', 'metrics' => ['rights.high_risk'], 'by' => ['permission'], 'role' => 'extra'],
                'gateways' => ['type' => 'bar', 'metrics' => ['sms.gateway_changes'], 'by' => ['gateway', 'status'], 'role' => 'extra'],
                'upkeep' => ['type' => 'kpi_card', 'metrics' => ['audit.volume', 'retention.runs', 'automation.guarded', 'ai.anomalies'], 'role' => 'extra'],
            ],
        ],
    ];

    /** @return list<string> the eight families of FR-02, in the order of the design, and the platform's own page */
    public static function families(): array
    {
        return array_keys(self::PAGES);
    }

    public static function has(string $family): bool
    {
        return isset(self::PAGES[$family]);
    }

    /** The number a family card on the reports home shows (design B5-S04). */
    public function headline(string $family): string
    {
        return $this->page($family)['head'];
    }

    /**
     * The filter bar of a page: the global filters and the family's own. One that no number of the page can follow is not
     * offered, because it would only empty the page (a sign-in has no queue).
     *
     * @return list<string>
     */
    public function bar(string $family): array
    {
        $registry = app(MetricRegistry::class);
        $keys = array_merge($this->page($family)['kpis'], ...array_map(static fn (array $panel): array => $panel['spec']->metrics, array_values($this->panels($family))));

        return array_values(array_filter([...self::FILTERS, ...$this->filters($family)], static function (string $dimension) use ($registry, $keys): bool {
            foreach ($keys as $key) {
                if ($registry->find($key)?->allows($dimension) === true) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** @return list<string> the filters that belong to this family beside the global ones */
    public function filters(string $family): array
    {
        return $this->page($family)['filters'];
    }

    /**
     * The KPI row, one card per number, so that one that fails or is refused leaves the others alone (FS-05).
     *
     * @return array<string, PanelSpec>
     */
    public function kpis(string $family): array
    {
        $out = [];
        foreach ($this->page($family)['kpis'] as $key) {
            $companions = app(MetricRegistry::class)->find($key)->companions ?? [];
            $out['kpi:'.$key] = PanelSpec::read(['type' => 'kpi_card', 'metrics' => [$key, ...$companions]]);
        }

        return $out;
    }

    /** @return array<string, array{role: string, spec: PanelSpec}> */
    public function panels(string $family): array
    {
        return array_map(static fn (array $panel): array => ['role' => is_string($panel['role'] ?? null) ? $panel['role'] : 'extra', 'spec' => PanelSpec::read($panel)], $this->page($family)['panels']);
    }

    /** One panel by its name — also a KPI card. */
    public function panel(string $family, string $name): ?PanelSpec
    {
        return $this->kpis($family)[$name] ?? $this->panels($family)[$name]['spec'] ?? null;
    }

    /** @return array{filters: list<string>, head: string, kpis: list<string>, panels: array<string, array<string, mixed>>} */
    private function page(string $family): array
    {
        return self::PAGES[$family] ?? throw new InvalidArgumentException(sprintf('there is no report "%s"', $family));
    }
}
