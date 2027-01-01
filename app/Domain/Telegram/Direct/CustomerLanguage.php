<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Customers\Profile\CustomerProfile;
use App\Models\Conversation;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

/**
 * In which language does the bot speak to this customer? C-08: the customer's language → the
 * company's default → English. The customer's language is what the profile holds (`/language`
 * writes it there, staff may too), else what the customer writes in.
 *
 * What the self-service took does not count as writing: "/start" is Latin letters for everybody.
 */
final class CustomerLanguage
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly CustomerProfile $profiles,
    ) {}

    /**
     * @param  string|null  $asked  the language of the message that is being answered, when the caller knows it
     * @return non-empty-list<string>
     */
    public function chain(Conversation $conversation, ?string $asked = null): array
    {
        $profile = DB::table('customers')->where('id', $conversation->customer_id)->value('language');
        $default = $this->settings->get('tenant.default_language');

        $chain = [];
        foreach ([$profile, $asked ?? $this->written($conversation), $default, 'en'] as $language) {
            if (is_string($language) && $language !== '' && ! in_array($language, $chain, true)) {
                $chain[] = $language;
            }
        }

        return $chain === [] ? ['en'] : $chain;
    }

    public function of(Conversation $conversation): string
    {
        return $this->chain($conversation)[0];
    }

    public function choose(Conversation $conversation, string $language): void
    {
        $this->profiles->chosenByCustomer($conversation->customer_id, $language);
    }

    private function written(Conversation $conversation): mixed
    {
        return DB::table('messages')
            ->where('conversation_id', $conversation->identifier())
            ->where('direction', 'in')->where('author_type', 'customer')
            ->whereNotNull('language')
            ->whereRaw("channel_meta->'self_service' IS NULL")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->value('language');
    }
}
