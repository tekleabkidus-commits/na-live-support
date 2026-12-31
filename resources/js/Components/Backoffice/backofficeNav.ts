// Doc 16 FR-12, AC-10: what every Backoffice menu learns from the server: the rows whose module
// is off, the way to the settings, the stop button. One shared prop, so no page can forget it.
import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';

export interface BackofficeNav {
    off: string[];
    settings: { href: string; label: string } | null;
    stops: { href: string; label: string; active: number; active_label: string | null } | null;
}

/** A language by its own name, the way a person looks for it in a list. */
export function useLanguageName(): (code: string) => string {
    const page = usePage<{ language_names?: Record<string, string> }>();
    return (code) => page.props.language_names?.[code] ?? code;
}

const NOTHING: BackofficeNav = { off: [], settings: null, stops: null };

export function useBackofficeNav(): {
    nav: ComputedRef<BackofficeNav>;
    shows: (row: string) => boolean;
} {
    const page = usePage<{ backoffice_nav?: BackofficeNav | null }>();
    const nav = computed(() => page.props.backoffice_nav ?? NOTHING);
    return { nav, shows: (row) => !nav.value.off.includes(row) };
}
