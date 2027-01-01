<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Events that count as themselves and never change afterwards: one event, one fact. The table says which event gives
 * which fact and which parts of its payload are dimensions — identifiers and categories only, as the payload itself.
 */
final class EventFacts implements FactSource
{
    public const TYPE = 'event';

    /** @var array<string, array{fact: string, dims: array<string, string>, agent?: string}> */
    public const MAP = [
        'customer.created' => ['fact' => 'customer.created', 'dims' => ['source' => 'created_source']],
        'customer.merged' => ['fact' => 'customer.merged', 'dims' => []],
        'ticket.split' => ['fact' => 'ticket.split', 'dims' => []],
        'kb.article.viewed' => ['fact' => 'kb.viewed', 'dims' => ['article' => 'article_id', 'surface' => 'surface']],
        'kb.article.cited_by_ai' => ['fact' => 'kb.cited', 'dims' => ['article' => 'article_id']],
        'kb.article.inserted_by_agent' => ['fact' => 'kb.inserted', 'dims' => ['article' => 'article_id'], 'agent' => 'agent_id'],
        'kb.feedback.anomaly' => ['fact' => 'kb.vote_anomaly', 'dims' => ['article' => 'article_id']],
        'telegram.window.expired' => ['fact' => 'window.expired', 'dims' => []],
        'telegram.window.calibrated' => ['fact' => 'window.calibrated', 'dims' => ['connection' => 'connection_id']],
        'telegram.bot_blocked' => ['fact' => 'bot.blocked', 'dims' => ['endpoint' => 'bot_id']],
        'telegram.bot_unblocked' => ['fact' => 'bot.unblocked', 'dims' => ['endpoint' => 'bot_id']],
        'routing.no_skill_match' => ['fact' => 'queue.no_skill', 'dims' => ['language' => 'required_language']],
        'ai.anomaly.detected' => ['fact' => 'ai.anomaly', 'dims' => ['kind' => 'kind']],
        'ai.provider.health_changed' => ['fact' => 'ai.provider_change', 'dims' => ['provider' => 'provider', 'status' => 'status']],
        'ai.killswitch.changed' => ['fact' => 'ai.switched', 'dims' => ['surface' => 'surface', 'off' => 'is_off']],
        'automation.loop_guard.tripped' => ['fact' => 'automation.guarded', 'dims' => ['guard' => 'guard', 'rule' => 'rule_id']],
        'sms.optout.added' => ['fact' => 'sms.optout', 'dims' => ['source' => 'source']],
        'sms.gateway.health_changed' => ['fact' => 'sms.gateway_change', 'dims' => ['gateway' => 'gateway_id', 'status' => 'new_health']],
        'auth.login.failed' => ['fact' => 'signin.failed', 'dims' => ['reason' => 'reason']],
        'auth.login.succeeded' => ['fact' => 'signin.succeeded', 'dims' => []],
        'rbac.highrisk.granted' => ['fact' => 'rights.high_risk', 'dims' => ['permission' => 'permission']],
        'transcript.exported' => ['fact' => 'export.transcript', 'dims' => ['format' => 'format']],
        'retention.completed' => ['fact' => 'retention.ran', 'dims' => []],
    ];

    public function __construct(private readonly EventTime $time, private readonly TenantContext $context, private readonly Countable $countable) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return "SELECT id::text FROM events WHERE tenant_id = ? AND name IN ('".implode("', '", array_keys(self::MAP))."')";
    }

    public function within(): string
    {
        return ' AND occurred_at < ?::timestamptz AND occurred_at >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        /** @var object{name: string, payload: string, us: int|string}|null $event */
        $event = DB::selectOne('SELECT name, payload, '.EventTime::us('occurred_at').' AS us FROM events WHERE tenant_id = ? AND id = ?', [$this->context->tenantId(), $sourceId]);
        $entry = $event === null ? null : (self::MAP[$event->name] ?? null);
        if ($event === null || $entry === null) {
            return [];
        }
        $payload = Cast::map($event->payload);
        $dims = [];
        foreach ($entry['dims'] as $name => $key) {
            $value = $payload[$key] ?? null;
            $dims[$name] = is_scalar($value) ? (is_float($value) ? (string) $value : $value) : null;
        }
        $us = (int) $event->us;
        $agent = isset($entry['agent']) ? Cast::str($payload[$entry['agent']] ?? null) : null;
        $conversationId = Cast::str($payload['conversation_id'] ?? null);
        if ($conversationId !== null && ! $this->countable->chat($conversationId)) {
            return [];
        }
        $queueId = $event->name === 'routing.no_skill_match' ? Cast::str($payload['queue_id'] ?? null) : null;
        $channel = $conversationId === null ? null : Cast::str(DB::table('conversations')->where('id', $conversationId)->value('channel'));

        $rg = $this->time->rgQueue($queueId) || ($event->name === 'ai.anomaly.detected' && self::restsOnRg($payload));

        return [new Fact(
            $entry['fact'], $us, departmentId: $this->time->departmentOfQueue($queueId), queueId: $queueId, teamIds: $this->time->teamsOf($agent, $us), agentId: $agent, channel: $channel, rg: $rg,
            dims: $dims, conversationId: $conversationId, refType: $conversationId === null ? null : 'conversation', refId: $conversationId,
        )];
    }

    /**
     * An anomaly that only the rows about responsible gaming made says that there was such talk (Doc 08 BR-03). The scan
     * names the readers; an event from before that names the topic only.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private static function restsOnRg(array $payload): bool
    {
        return isset($payload['readers']) ? $payload['readers'] === 'with_rg_key' : ($payload['intent'] ?? null) === 'rg_risk';
    }
}
