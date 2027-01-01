<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Support\Cast;
use App\Domain\Sms\Catalog\SendableEvent;
use Illuminate\Support\Facades\DB;

/**
 * One SMS (Doc 14 FR-20): its fate, price, delivery time and what kept it back. Everything is counted at the moment it
 * was handed to the gateway, so "delivered ÷ sent" always speaks of the same messages. Test sends give nothing (BR-02),
 * and no phone number leaves the row: only the country of its prefix.
 */
final class SmsFactSource implements FactSource
{
    public const TYPE = 'sms';

    /** The loop of Doc 05 FR-23: an SMS brings the customer back into the chat. */
    private const RETURN_HOURS = 72;

    public function __construct(private readonly EventTime $time) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM sms_messages WHERE tenant_id = ? AND NOT is_test';
    }

    public function within(): string
    {
        return " AND created_at < ?::timestamptz AND created_at >= ?::timestamptz - interval '7 days'";
    }

    public function facts(string $sourceId): array
    {
        /** @var object{ticket_id: ?string, conversation_id: ?string, event: string, template_id: ?string, gateway_id: ?string, broadcast_id: ?string, language: string, state: string, skip_reason: ?string, fail_reason: ?string, segments: int|string|null, cost: string|float|null, currency: ?string, raw_dlrs: string, us: int|string, sent_us: int|string|null, delivered_us: int|string|null, country: ?string, back: bool, overdue: bool}|null $row */
        $row = DB::selectOne('SELECT s.ticket_id, s.conversation_id, s.event, s.template_id, s.gateway_id, s.broadcast_id, s.language, s.state, s.skip_reason, s.fail_reason, s.segments,
                    coalesce(s.cost_corrected_amount, s.cost_amount) AS cost, s.cost_currency AS currency, s.raw_dlrs, '
            .EventTime::us('coalesce(s.sent_at, s.queued_at)').' AS us, '.EventTime::us('s.sent_at').' AS sent_us, '.EventTime::us('s.delivered_at')." AS delivered_us,
                    (SELECT r.code FROM ref_countries r WHERE ltrim(s.phone, '+') LIKE ltrim(r.dial_code, '+') || '%' ORDER BY length(r.dial_code) DESC, r.code LIMIT 1) AS country,
                    (s.state = 'expired' OR (s.state = 'sent' AND s.sent_at < clock_timestamp() - interval '24 hours')) AS overdue,
                    (s.sent_at IS NOT NULL AND EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = s.conversation_id AND m.direction = 'in' AND m.created_at > s.sent_at AND m.created_at <= s.sent_at + make_interval(hours => ?))) AS back
               FROM sms_messages s LEFT JOIN sms_gateways g ON g.id = s.gateway_id
              WHERE s.id = ? AND NOT s.is_test AND NOT coalesce(g.is_fixture, false)", [self::RETURN_HOURS, $sourceId]);
        if ($row === null) {
            return [];
        }
        $us = (int) $row->us;
        $life = $row->ticket_id === null ? null : TicketTimeline::load($row->ticket_id, $this->time);
        $of = $life?->dims($us);
        $dims = [
            'departmentId' => $of['departmentId'] ?? null, 'queueId' => $of['queueId'] ?? null, 'channel' => 'sms', 'language' => $row->language, 'priority' => $of['priority'] ?? null,
            'tags' => $of['tags'] ?? [], 'rg' => $life?->rg === true || $row->skip_reason === 'rg_flagged', 'ticketId' => $row->ticket_id, 'conversationId' => $row->conversation_id, 'refType' => 'sms', 'refId' => $sourceId,
        ];
        $own = ['gateway' => $row->gateway_id, 'country' => $row->country, 'template' => $row->template_id, 'event' => $row->event, 'campaign' => $row->broadcast_id];
        $facts = [];
        if (in_array($row->state, ['sent', 'delivered', 'undelivered', 'expired'], true)) {
            $facts[] = new Fact('sms.sent', $us, 1.0, ...$dims, dims: $own + ['state' => $row->state]);
            $facts[] = new Fact('sms.segments', $us, (float) Cast::int($row->segments), ...$dims, dims: $own);
            if ($row->overdue && Cast::strings($this->statuses($row->raw_dlrs)) === []) {
                $facts[] = new Fact('sms.receipt_missing', $us, 1.0, ...$dims, dims: $own); // Doc 14 FS-03
            }
            if ($row->event === SendableEvent::WindowReengagement->value) {
                $facts[] = new Fact('window.invited', $us, 1.0, ...$dims, dims: $own + ['back' => $row->back]);
            }
        }
        if ($row->cost !== null && (float) $row->cost > 0) {
            $facts[] = new Fact('sms.cost', $us, (float) $row->cost, ...$dims, dims: $own + ['currency' => $row->currency]);
        }
        if ($row->delivered_us !== null && $row->sent_us !== null) {
            $facts[] = new Fact('sms.latency', $us, round(max(0, (int) $row->delivered_us - (int) $row->sent_us) / 1_000_000), ...$dims, dims: $own);
        }
        if ($row->state === 'failed') {
            $facts[] = new Fact('sms.failed', $us, 1.0, ...$dims, dims: $own + ['reason' => $row->fail_reason ?? 'unknown']);
        }
        if ($row->state === 'skipped') {
            $facts[] = new Fact('sms.skipped', $us, 1.0, ...$dims, dims: $own + ['reason' => $row->skip_reason ?? 'unknown']);
        }
        if (str_contains($row->raw_dlrs, 'contradiction_')) {
            $facts[] = new Fact('sms.contradiction', $us, 1.0, ...$dims, dims: $own); // Doc 14 EC-04
        }

        return $facts;
    }

    /** @return list<mixed> */
    private function statuses(string $rawDlrs): array
    {
        $dlrs = json_decode($rawDlrs, true);

        return array_column(is_array($dlrs) ? $dlrs : [], 'status');
    }
}
