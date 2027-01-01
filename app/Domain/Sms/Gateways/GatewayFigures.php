<?php

declare(strict_types=1);

namespace App\Domain\Sms\Gateways;

use Illuminate\Support\Facades\DB;

/**
 * Doc 14 §8 — the figures on a gateway's card: the last minute against the limit, today's sent / delivered / failed
 * with the hours of the day, and the cost of this month. Days and months are the company's own. Test messages never
 * count (N-14), and `delivered` is only what the gateway reported (NFR-04). Money is under reports.view (SEC-06).
 */
final class GatewayFigures
{
    /** @return array<string, array{last_minute: int, sent: int, delivered: int, failed: int, hours: list<int>, cost?: list<array{amount: string, currency: string}>}> */
    public function byGateway(bool $withCost): array
    {
        $out = [];
        /** @var list<object{gateway_id: string, hour: int, last_minute: int, sent: int, delivered: int, failed: int}> $rows */
        $rows = DB::select(<<<'SQL'
            WITH day AS (
                SELECT COALESCE(t.timezone_name, 'UTC') AS tz,
                       date_trunc('day', clock_timestamp() AT TIME ZONE COALESCE(t.timezone_name, 'UTC')) AT TIME ZONE COALESCE(t.timezone_name, 'UTC') AS start
                FROM tenants t WHERE t.id = current_setting('app.tenant_id')::uuid
            )
            SELECT m.gateway_id, EXTRACT(HOUR FROM COALESCE(m.sent_at, m.terminal_at) AT TIME ZONE day.tz)::int AS hour,
                   count(*) FILTER (WHERE m.sent_at > clock_timestamp() - interval '1 minute')::int AS last_minute,
                   count(*) FILTER (WHERE m.sent_at >= day.start)::int AS sent,
                   count(*) FILTER (WHERE m.sent_at >= day.start AND m.state = 'delivered')::int AS delivered,
                   count(*) FILTER (WHERE m.state IN ('failed', 'undelivered') AND COALESCE(m.sent_at, m.terminal_at) >= day.start)::int AS failed
            FROM sms_messages m CROSS JOIN day
            WHERE m.gateway_id IS NOT NULL AND m.is_test = false
              AND COALESCE(m.sent_at, m.terminal_at) >= LEAST(day.start, clock_timestamp() - interval '1 minute')
            GROUP BY 1, 2
        SQL);
        foreach ($rows as $row) {
            $card = $out[$row->gateway_id] ?? self::nothing();
            foreach (['last_minute', 'sent', 'delivered', 'failed'] as $figure) {
                $card[$figure] += $row->{$figure};
            }
            $card['hours'][$row->hour] += $row->sent;
            $card['hours'] = array_values($card['hours']);
            $out[$row->gateway_id] = $card;
        }

        return $withCost ? $this->withCost($out) : $out;
    }

    /**
     * @param  array<string, array{last_minute: int, sent: int, delivered: int, failed: int, hours: list<int>}>  $cards
     * @return array<string, array{last_minute: int, sent: int, delivered: int, failed: int, hours: list<int>, cost: list<array{amount: string, currency: string}>}>
     */
    private function withCost(array $cards): array
    {
        $out = array_map(static fn (array $card): array => $card + ['cost' => []], $cards);
        /** @var list<object{gateway_id: string, currency: string, amount: string}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT m.gateway_id, m.cost_currency AS currency, SUM(COALESCE(m.cost_corrected_amount, m.cost_amount))::text AS amount
            FROM sms_messages m JOIN tenants t ON t.id = m.tenant_id
            WHERE m.gateway_id IS NOT NULL AND m.is_test = false AND m.cost_currency IS NOT NULL
              AND m.sent_at >= date_trunc('month', clock_timestamp() AT TIME ZONE COALESCE(t.timezone_name, 'UTC')) AT TIME ZONE COALESCE(t.timezone_name, 'UTC')
            GROUP BY 1, 2 ORDER BY 2
        SQL);
        foreach ($rows as $row) {
            $card = $out[$row->gateway_id] ?? self::nothing() + ['cost' => []];
            $card['cost'][] = ['amount' => $row->amount, 'currency' => $row->currency];
            $out[$row->gateway_id] = $card;
        }

        return $out;
    }

    /** @return array{last_minute: int, sent: int, delivered: int, failed: int, hours: list<int>} */
    private static function nothing(): array
    {
        return ['last_minute' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'hours' => array_fill(0, 24, 0)];
    }
}
