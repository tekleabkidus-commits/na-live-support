// Doc 05 §8: the Backoffice menu's Telegram row, for the three places that draw that menu.
// The server sends the finished link, or null for a person without a Telegram permission.
import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';

export type TelegramNavLink = { href: string; label: string };

export function useTelegramNav(): ComputedRef<TelegramNavLink | null> {
    const page = usePage<{ telegram_nav?: TelegramNavLink | null }>();
    return computed(() => page.props.telegram_nav ?? null);
}
