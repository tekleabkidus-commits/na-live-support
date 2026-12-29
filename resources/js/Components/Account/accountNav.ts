// The account links' words, sent by the server with every staff page (ShareAccountNav).
import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';

export type AccountNav = {
    security_href: string;
    sign_in_href: string;
    label: string;
    security: string;
    sign_out: string;
    sign_out_failed: string;
    unsent_warning: string;
    stay_signed_in: string;
    sign_out_anyway: string;
    signed_out: string;
    sign_in_again: string;
    signed_out_hint: string;
};

export function useAccountNav(): ComputedRef<AccountNav | null> {
    const page = usePage<{ account_nav?: AccountNav | null }>();
    return computed(() => page.props.account_nav ?? null);
}
