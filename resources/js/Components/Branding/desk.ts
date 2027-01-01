// The draft in the browser (Doc 16 FR-03, EC-07; B7-S10 J06, J07). A field is on the screen at once and
// with the server half a second later. What the server answers never overwrites a field that was
// typed in the meantime, a save that fails keeps what was typed and says which field it was, and a
// second admin who takes the draft over turns this page into a page to read.
import { computed, onBeforeUnmount, onMounted, reactive, ref, type Ref } from 'vue';
import { ask, type Texts } from '../Settings/screens';
import type { Desk, Draft, Theme } from './types';

const BASE = '/admin/settings/branding';
const PAUSE = 500;
const HERE_EVERY = 60_000;

export interface Editor {
    draft: Draft;
    /** May this person type here now? */
    open: Ref<boolean>;
    saving: Ref<boolean>;
    failed: Ref<{ path: string; problem: string } | null>;
    lost: Ref<boolean>;
    set: (path: string, value: unknown) => void;
    flush: () => Promise<boolean>;
    retry: () => Promise<boolean>;
    take: () => Promise<void>;
    learn: (fresh: Partial<Draft>) => void;
}

/** set(theme, 'colors.primary', x): the same short names the server uses. */
export function put(theme: Theme, path: string, value: unknown): void {
    const steps = path.split('.');
    const last = steps.pop() as string;
    let at = theme as unknown as Record<string, unknown>;
    for (const step of steps) at = at[step] as Record<string, unknown>;
    at[last] = value;
}

export function useDesk(first: Draft, can: boolean, wide: Ref<boolean>, shell: Texts): Editor {
    const draft = reactive(JSON.parse(JSON.stringify(first)) as Draft);
    const waiting = new Map<string, unknown>();
    let flying: Promise<boolean> | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let beat: ReturnType<typeof setInterval> | undefined;
    const saving = ref(false);
    const failed = ref<{ path: string; problem: string } | null>(null);
    const lost = ref(false);
    const open = computed(() => can && wide.value && !draft.desk.held && !lost.value);

    function learn(fresh: Partial<Draft>): void {
        const mine = new Map(waiting);
        Object.assign(draft, fresh);
        for (const [path, value] of mine) put(draft.theme, path, value);
    }
    function set(path: string, value: unknown): void {
        if (!open.value) return;
        put(draft.theme, path, value);
        waiting.set(path, value);
        clearTimeout(timer);
        timer = setTimeout(() => void flush(), PAUSE);
    }
    async function flush(): Promise<boolean> {
        clearTimeout(timer);
        if (flying) await flying;
        if (waiting.size === 0) return true;
        const batch = Object.fromEntries(waiting);
        waiting.clear();
        saving.value = true;
        flying = (async () => {
            const r = await ask(shell, 'PUT', BASE + '/draft', { changes: batch });
            if (!r.ok) {
                // Kept for the next try, under anything typed since.
                for (const [path, value] of Object.entries(batch))
                    if (!waiting.has(path)) waiting.set(path, value);
                failed.value = { path: Object.keys(batch)[0] ?? '', problem: r.problem };
                if (r.json.refusal_code === 'held') await look();
                return false;
            }
            failed.value = null;
            learn(r.json as unknown as Partial<Draft>);
            return true;
        })();
        const ok = await flying;
        flying = null;
        saving.value = false;
        return ok;
    }
    async function look(): Promise<void> {
        const mine = draft.desk.mine;
        const r = await ask(shell, 'POST', BASE + '/draft/here');
        if (!r.ok) return;
        const desk = r.json.desk as Desk;
        if (mine && desk.held) lost.value = true;
        draft.desk = desk;
    }
    async function take(): Promise<void> {
        const r = await ask(shell, 'POST', BASE + '/draft/take-over');
        failed.value = r.ok ? null : { path: '', problem: r.problem };
        if (r.ok) {
            waiting.clear();
            lost.value = false;
            learn(r.json as unknown as Partial<Draft>);
        }
    }
    const leaving = (e: BeforeUnloadEvent): void => {
        if (waiting.size > 0 && open.value) {
            void flush();
            e.preventDefault();
        }
    };
    onMounted(() => {
        if (!can) return;
        beat = setInterval(() => void look(), HERE_EVERY);
        window.addEventListener('beforeunload', leaving);
    });
    onBeforeUnmount(() => {
        clearInterval(beat);
        clearTimeout(timer);
        window.removeEventListener('beforeunload', leaving);
    });

    return { draft, open, saving, failed, lost, set, flush, retry: flush, take, learn };
}
