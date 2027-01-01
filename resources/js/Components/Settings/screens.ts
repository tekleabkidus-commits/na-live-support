// What the settings pages share: filling a sentence, choosing its form for a number, the door to
// the server, and "is this screen wide enough to edit on".
import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { door, tr } from '../Widgets/shared';

export { tr };

/** A tree of texts as the server sends it. */
export type Texts = { [key: string]: string | Texts };

/** text(copy, 'table.search'), and never a key on the screen: a missing one is empty. */
export function text(
    copy: Texts,
    path: string,
    vars: Record<string, string | number> = {},
): string {
    let at: string | Texts | undefined = copy;
    for (const step of path.split('.')) at = typeof at === 'object' ? at[step] : undefined;
    return typeof at === 'string' ? tr(at, vars) : '';
}

/** "{0} none|{1} one|[2,*] :count more": the same three shapes Laravel writes. */
export function choice(
    template: string,
    count: number,
    vars: Record<string, string | number> = {},
): string {
    const parts = template.split('|');
    const fits = parts.find((part) => {
        const exact = part.match(/^\s*\{(\d+)\}/);
        if (exact) return Number(exact[1]) === count;
        const range = part.match(/^\s*\[(\d+),(\d+|\*)\]/);
        return range
            ? count >= Number(range[1]) && (range[2] === '*' || count <= Number(range[2]))
            : false;
    });
    const chosen = fits ?? (parts.length > 1 && count !== 1 ? parts[1] : parts[0]) ?? '';
    return tr(chosen.replace(/^\s*(\{\d+\}|\[\d+,(\d+|\*)\])\s*/, ''), { count, ...vars });
}

export interface Answer {
    ok: boolean;
    status: number;
    json: Record<string, unknown>;
    /** What went wrong, in a sentence for the person; empty when it worked. */
    problem: string;
}

/** One call to a door. A dead network and a refusal both come back as a sentence, never as an exception. */
export async function ask(
    shell: Texts,
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<Answer> {
    try {
        const r = await door(method, url, body);
        const detail = typeof r.json.detail === 'string' ? r.json.detail : '';
        return { ...r, problem: r.ok ? '' : detail || text(shell, 'failed') };
    } catch {
        return { ok: false, status: 0, json: {}, problem: text(shell, 'offline') };
    }
}

/** Doc 16 §9: phones read, tablets and computers edit. */
export function useWide(from = 768): Ref<boolean> {
    const wide = ref(true);
    let query: MediaQueryList | null = null;
    const look = (e: MediaQueryListEvent | MediaQueryList): void => {
        wide.value = e.matches;
    };
    onMounted(() => {
        query = window.matchMedia(`(min-width: ${from}px)`);
        look(query);
        query.addEventListener('change', look);
    });
    onBeforeUnmount(() => query?.removeEventListener('change', look));
    return wide;
}

/**
 * A page that shows something that moves by itself reads that part again while somebody looks at it
 * (EC-06: what waits behind a switch, and how it drains). Never under an open question.
 */
export function useFresh(parts: string[], seconds: number, hold: () => boolean): void {
    let timer: ReturnType<typeof setInterval> | undefined;
    onMounted(() => {
        timer = setInterval(() => {
            if (!document.hidden && !hold()) router.reload({ only: parts });
        }, seconds * 1000);
    });
    onBeforeUnmount(() => clearInterval(timer));
}
