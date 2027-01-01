<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The wording the product brings (Doc 05 FR-28; frame E07: "shipped wording"). It lives with the other translated
 * copy, and a row in `telegram_templates` is the company's own version of it (ADR 0080). Which of these words
 * are sent without such a row is TemplateResolver's answer.
 */
final class ShippedTemplates
{
    /**
     * At these two moments the platform already speaks: to the customer when a person takes over (Doc 09 FR-12),
     * to the agent when the window is closed (FR-23). The screen shows those very words.
     */
    private const PLATFORM_LINES = ['handoff' => 'ai.handoff.template', 'window_guidance' => 'inbox.composer.expired_hint'];

    public function text(string $botId, string $language, string $key): ?string
    {
        $id = self::PLATFORM_LINES[$key] ?? 'telegram.shipped.'.$key;
        if (! Lang::hasForLocale($id, $language)) {
            return null;
        }

        $account = null;
        if ($key === 'redirect') {
            // BR-06: this message is nothing without the account it leads to, so without one there is no shipped text.
            $account = $this->account($botId);
            if ($account === null) {
                return null;
            }
        }

        $text = trans($id, ['account' => $account ?? '', 'queue_wait' => '{{queue_wait}}'], $language);

        return is_string($text) ? $text : null;
    }

    private function account(string $botId): ?string
    {
        $username = DB::table('telegram_business_connections')->where('bot_id', $botId)->where('state', 'active')
            ->whereNotNull('account_username')->where('account_username', '<>', '')
            ->orderBy('created_at')->orderBy('id')->value('account_username');

        return is_string($username) ? $username : null;
    }
}
