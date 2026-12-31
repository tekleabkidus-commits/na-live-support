<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * The wording a new bot starts with (Doc 05 FR-28; frame E07: "shipped wording"). It lives with the other
 * translated copy, and a row in `telegram_templates` is an operator's own version of it. So a bot has words
 * from its first minute, "reset" is the removal of a row, and better shipped copy reaches everybody who
 * never changed it (ADR 0080).
 */
final class ShippedTemplates
{
    public function text(string $botId, string $language, string $key): ?string
    {
        $id = 'telegram.shipped.'.$key;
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

        $text = trans($id, ['account' => $account ?? ''], $language);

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
