<?php

declare(strict_types=1);

namespace App\Domain\Telegram;

use App\Domain\Telegram\Bots\BotRefused;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Support\Events\CausationTrace;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FR-05/FR-06: mode is HANDLING, not topology (one adapter, capability-
 * declared differences — a §2 non-negotiable). This class decides what a
 * bot's mode does with an arriving update, and validates the BR-06 redirect.
 *
 *  - direct: a business update that arrives is STORED but flagged
 *    `unconfigured_source` and admins are alerted (a misconfiguration signal).
 *  - business: a DIRECT message to the bot gets the per-language redirect
 *    template ("please contact @account") and the conversation is still
 *    stored. BR-06: the redirect MUST carry a tappable account link — a dead
 *    end is prohibited (validated on save; sabotage #14).
 *  - hybrid: both lines active; one customer, two conversations (Doc 08 seam).
 */
final class ModePolicy
{
    public function __construct(
        private readonly TemplateResolver $templates,
        private readonly EventPublisher $events,
        private readonly TenantContext $context,
    ) {}

    /** Whether an update of the given line (business|direct) is CONFIGURED for this mode. */
    public function classifyInbound(string $mode, string $line): string
    {
        return match ([$mode, $line]) {
            ['direct', 'business'] => 'unconfigured_source', // stored + admin alert
            ['business', 'direct'] => 'redirect',            // auto-reply + stored
            default => 'normal',
        };
    }

    /** direct-mode saw a business update: store-and-alert (FR-05). */
    public function flagUnconfiguredSource(string $botId, ?string $connectionId): void
    {
        Log::info('telegram unconfigured business update on a direct-mode bot', [
            'metric' => 'telegram.mode.unconfigured_source',
            'bot_id' => $botId,
            'connection_id' => $connectionId,
        ]);
        if ($connectionId === null) {
            return;
        }

        // The bell of the people who manage bots (notify.telegram.misconfigured_source), once a day
        // for each account: a busy account must not ring for every message. Two messages at the same
        // moment can ring twice.
        DB::transaction(function () use ($connectionId): void {
            $today = DB::selectOne("SELECT to_char(clock_timestamp(), 'YYYY-MM-DD') AS day");
            $day = CausationTrace::idFor('telegram-unconfigured-source', $connectionId, is_object($today) && is_string($today->day ?? null) ? $today->day : '');
            if (! CausationTrace::seen('telegram.connection.notified', $day)) {
                $this->events->publish('telegram.connection.notified', [
                    'tenant_id' => $this->context->tenantId(),
                    'connection_id' => $connectionId,
                    'state' => 'unconfigured_source',
                    'delivery' => 'immediate',
                ], $day);
            }
        });
    }

    /**
     * BR-06 GUARD: a redirect template must contain a tappable account link.
     * Called on template save; refusing here is what makes "dead ends
     * prohibited" physics, not a guideline. Returns void; throws on violation.
     */
    public function assertRedirectHasLink(string $body): void
    {
        // What Telegram makes tappable in plain text: t.me/name, an @name, an https address. Messages are sent
        // without a parse mode, so "[text](link)" is no link by itself, and "help@brand.com" names no account.
        $hasTme = preg_match('~\bt\.me/\w{4,}~i', $body) === 1;
        $hasAt = preg_match('/(?<![\w.])@[a-z]\w{3,31}\b/i', $body) === 1;
        $hasUrl = preg_match('~\bhttps?://\S+\.\S+~i', $body) === 1;

        if (! ($hasTme || $hasAt || $hasUrl)) {
            throw new DomainException('BR-06: the business-mode redirect must include a tappable account link — dead ends are prohibited.');
        }
    }

    /** Resolve the redirect reply for a direct message on a business-mode bot. */
    public function redirectReply(string $botId, string $language): ?string
    {
        $body = $this->templates->render($botId, $language, 'redirect', []);
        if ($body !== null) {
            $this->assertRedirectHasLink($body); // never send a dead-end redirect
        }

        return $body;
    }

    /**
     * FR-06: whether a change takes something away from accounts that are connected: what arrives through them is handled
     * differently from that moment. Leaving `business` does, and so does `direct`, which expects no account at all.
     */
    public static function needsTypedConfirmation(string $current, string $new, int $connections): bool
    {
        return $connections > 0 && $new !== $current && ($current === 'business' || $new === 'direct');
    }

    /**
     * FR-06: the change is immediate and is about HANDLING only: no connection is touched (disconnecting is its own
     * action) and Telegram is not asked. Two changes at once wait for each other on the bot's row.
     *
     * @return string the method the bot had before
     *
     * @throws BotRefused
     */
    public function changeMode(string $botId, string $newMode, bool $typedConfirmation): string
    {
        return DB::transaction(function () use ($botId, $newMode, $typedConfirmation): string {
            $current = DB::table('telegram_bots')->where('id', $botId)->where('status', 'active')->lockForUpdate()->value('mode');
            if (! is_string($current)) {
                throw new DomainException('no active bot with this id.'); // the doors look first; this is the archive that came between
            }

            if (! $typedConfirmation) {
                $connections = DB::table('telegram_business_connections')
                    ->where('bot_id', $botId)->whereIn('state', ['pending', 'active', 'paused'])->count();

                if (self::needsTypedConfirmation($current, $newMode, $connections)) {
                    throw new BotRefused(BotRefused::METHOD_CONFIRM, "changing {$current} to {$newMode} with {$connections} live connection(s) requires typed confirmation (FR-06); this does NOT disconnect them.");
                }
            }

            DB::table('telegram_bots')->where('id', $botId)->update(['mode' => $newMode, 'updated_at' => DB::raw('clock_timestamp()')]);

            return $current;
        });
    }
}
