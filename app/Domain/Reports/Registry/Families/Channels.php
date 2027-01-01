<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/**
 * FR-02 Telegram, Live Chat and SMS. A channel family is the same counting with the channel fixed as a filter — data, not
 * a branch (N-20): a new channel is a new list of entries.
 */
final class Channels
{
    /** What a waiting customer can have been told (Doc 11 FR-13). */
    private const BANDS = ['short', 'medium', 'long'];

    public static function write(MetricBook $book): void
    {
        self::telegram($book);
        self::liveChat($book);
        self::sms($book);
    }

    private static function telegram(MetricBook $book): void
    {
        $on = ['channel' => 'telegram'];
        $by = ['department', 'queue', 'team', 'language', 'tag', 'priority', 'connection', 'endpoint'];

        $book->count('telegram.messages_in', 'telegram', 'message.in', $by, $on);
        $book->count('telegram.messages_out', 'telegram', 'message.out', [...$by, 'by'], $on, splits: 'by');
        $book->rate('telegram.delivery_rate', 'telegram', new Measure('message.delivered', where: $on), new Measure('message.out', where: $on), $by, 'up');
        $book->count('telegram.failures', 'telegram', 'message.failed', [...$by, 'reason'], $on, 'down', splits: 'reason');
        $book->count('telegram.media', 'telegram', 'message.media', [...$by, 'kind'], $on, splits: 'kind', op: 'sum');
        $book->count('telegram.active_chats', 'telegram', 'chat.active', ['language', 'connection', 'endpoint'], $on, notes: ['company_wide'], kind: 'per_day');
        $book->rate('telegram.line_availability', 'telegram', new Measure('line.down', 'sum'), new Measure('line.known', 'sum'), ['connection', 'endpoint', 'line'], 'up', notes: ['company_wide'], kind: 'rest');
        $book->count('telegram.windows_expired', 'telegram', 'window.expired', [], better: 'down', notes: ['company_wide']);
        $book->rate('telegram.reengagement_rate', 'telegram', new Measure('window.invited', where: ['back' => true]), new Measure('window.invited'), ['language', 'country', 'gateway', 'template'], 'up');
        $book->count('telegram.windows_calibrated', 'telegram', 'window.calibrated', ['connection'], notes: ['company_wide']);
        $book->count('telegram.blocked', 'telegram', 'bot.blocked', ['endpoint'], better: 'down', notes: ['company_wide']);
    }

    private static function liveChat(MetricBook $book): void
    {
        $on = ['channel' => 'webchat'];
        $by = ['department', 'queue', 'language', 'tag', 'priority', 'endpoint'];

        $book->count('livechat.loads', 'livechat', 'widget.loaded', ['endpoint'], notes: ['company_wide'], op: 'sum');
        $book->count('livechat.opens', 'livechat', 'widget.opened', ['endpoint'], notes: ['company_wide'], op: 'sum');
        $book->count('livechat.chats_started', 'livechat', 'chat.started', ['language', 'endpoint'], $on, 'up', notes: ['company_wide']);
        $book->count('livechat.ai_resolved', 'livechat', 'ai.resolved', [...$by, 'intent'], $on, 'up');
        $book->count('livechat.handoffs', 'livechat', 'ai.handoff', [...$by, 'reason'], $on, splits: 'reason');
        $book->duration('livechat.wait', 'livechat', 'queue.wait', ['department', 'queue', 'language', 'tag', 'priority'], ops: ['median', 'p90'], where: $on);
        $book->rate('livechat.wait_kept', 'livechat', new Measure('queue.wait', where: $on + ['band' => self::BANDS, 'kept' => true]), new Measure('queue.wait', where: $on + ['band' => self::BANDS]), ['department', 'queue', 'language', 'band'], 'up', notes: ['band']);
        $book->rate('livechat.error_rate', 'livechat', new Measure('widget.failed', 'sum'), new Measure('widget.loaded', 'sum'), ['endpoint'], 'down', notes: ['company_wide']);
        $book->rate('livechat.proactive_rate', 'livechat', new Measure('widget.invitation_taken', 'sum'), new Measure('widget.invited', 'sum'), ['endpoint'], 'up', notes: ['company_wide']);
    }

    private static function sms(MetricBook $book): void
    {
        $by = ['department', 'queue', 'language', 'gateway', 'country', 'template', 'event', 'campaign'];

        $book->count('sms.sent', 'sms', 'sms.sent', $by, splits: 'country');
        $book->count('sms.delivered', 'sms', 'sms.sent', $by, ['state' => 'delivered'], 'up');
        $book->count('sms.undelivered', 'sms', 'sms.sent', $by, ['state' => 'undelivered'], 'down');
        $book->count('sms.expired', 'sms', 'sms.sent', $by, ['state' => 'expired'], 'down');
        $book->count('sms.failed', 'sms', 'sms.failed', [...$by, 'reason'], better: 'down', splits: 'reason');
        $book->rate('sms.delivery_rate', 'sms', new Measure('sms.sent', where: ['state' => 'delivered']), new Measure('sms.sent'), $by, 'up');
        $book->count('sms.cost', 'sms', 'sms.cost', $by, better: 'down', splits: 'template', op: 'sum', unit: 'money', spend: true);
        $book->rate('sms.cost_per_message', 'sms', new Measure('sms.cost', 'sum'), new Measure('sms.sent'), $by, 'down', kind: 'ratio', unit: 'money', spend: true);
        $book->count('sms.segments', 'sms', 'sms.segments', $by, op: 'sum', spend: true);
        $book->rate('sms.optout_rate', 'sms', new Measure('sms.optout'), new Measure('sms.sent'), [], 'down', notes: ['company_wide']);
        $book->count('sms.skipped', 'sms', 'sms.skipped', [...$by, 'reason'], splits: 'reason');
        $book->duration('sms.receipt_time', 'sms', 'sms.latency', $by, ops: ['median', 'p90']);
        $book->rate('sms.receipts_missing', 'sms', new Measure('sms.receipt_missing'), new Measure('sms.sent'), $by, 'down', notes: ['one_day_late']);
        $book->count('sms.contradictions', 'sms', 'sms.contradiction', $by, better: 'down');
    }
}
