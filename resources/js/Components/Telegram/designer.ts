// What the Telegram pages with an editor share: the 1024 px rule, words with values, times, and
// the browser's own question before unsaved work is lost.
import { onBeforeUnmount, onMounted, ref, type ComputedRef, type Ref } from 'vue';

export type BotChoice = { id: string; username: string; mode: 'direct' | 'business' | 'hybrid' };

/** Doc 05 §9 (owner ruling, frame E13): under 1024 px these pages are read, not edited. */
export function useWide(): Ref<boolean> {
    const wide = ref(true);
    let query: MediaQueryList | null = null;
    const follow = (e: MediaQueryListEvent | MediaQueryList): void => {
        wide.value = e.matches;
    };
    onMounted(() => {
        query = window.matchMedia('(min-width: 1024px)');
        follow(query);
        query.addEventListener('change', follow);
    });
    onBeforeUnmount(() => query?.removeEventListener('change', follow));

    return wide;
}

export function useLeaveGuard(unsaved: ComputedRef<boolean>): void {
    const ask = (e: BeforeUnloadEvent): void => {
        if (unsaved.value) e.preventDefault();
    };
    onMounted(() => window.addEventListener('beforeunload', ask));
    onBeforeUnmount(() => window.removeEventListener('beforeunload', ask));
}

export const fill = (
    template: string | undefined,
    values: Record<string, string | number>,
): string =>
    (template ?? '').replace(/:([a-z]+)/g, (whole, name: string) =>
        name in values ? String(values[name]) : whole,
    );

/** A database time ("2027-01-01 09:14:00.123+00") in the reader's own zone and language. */
export function when(time: string | null): string {
    const at = new Date((time ?? '').replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00'));
    if (Number.isNaN(at.getTime())) return '';
    return at.toLocaleString(document.documentElement.lang || undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}
