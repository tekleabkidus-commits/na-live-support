// B6-S11 J08, J09, J18: what a person chose stays on the page until they save; each key then gets its own
// answer, so one refusal never loses the others. What a change will do is asked for while it is still a
// choice. The group pages use it, and every screen that owns a setting of its own.
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import type { Panel, Row } from './SettingRow.vue';
import { ask, choice, type Texts } from './screens';

interface From {
    rows: () => Row[];
    shell: () => Texts;
    /** The words of `settings.screen`. */
    say: (key: string, vars?: Record<string, string | number>) => string;
    /** The parts of the page that are read again after a change. */
    reload: string[];
}

// eslint-disable-next-line @typescript-eslint/explicit-function-return-type -- the type is the list below
export function useSettingRows(from: From) {
    const t = from.say;
    const chosen = reactive<Record<string, unknown>>({});
    const panels = reactive<Record<string, Panel | null>>({});
    const problems = reactive<Record<string, string>>({});
    const waits = reactive<Record<string, string>>({});
    const failed = ref<string[]>([]);
    const note = ref('');
    const savedCount = ref(0);
    const busy = ref(false);
    const asking = ref(false);

    const free = computed(() => from.rows().filter((r) => r.editable));
    const held = computed(() => from.rows().filter((r) => !r.editable));
    const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b);
    const changes = computed(() => free.value.filter((r) => r.key in chosen));
    const risky = computed(() => changes.value.filter((r) => r.high_risk || r.typed));
    const word = computed(() => {
        const row = changes.value.find((r) => r.typed && stronger(r));
        return row?.typed ?? null;
    });
    function stronger(row: Row): boolean {
        const value = chosen[row.key];
        if (value === true) return true;
        const before = Array.isArray(row.value) ? (row.value as string[]) : [];
        return Array.isArray(value) && (value as string[]).some((v) => !before.includes(v));
    }

    const timers: Record<string, ReturnType<typeof setTimeout>> = {};
    function change(row: Row, value: unknown): void {
        note.value = '';
        delete problems[row.key];
        if (same(value, row.value) || (row.control === 'secret' && value === ''))
            delete chosen[row.key];
        else chosen[row.key] = value;
        if (!row.counts) return;
        clearTimeout(timers[row.key]);
        timers[row.key] = setTimeout(async () => {
            if (!(row.key in chosen)) return void delete panels[row.key];
            const asked = chosen[row.key];
            const r = await ask(from.shell(), 'POST', '/admin/settings/consequence', {
                key: row.key,
                value: asked,
            });
            if (same(asked, chosen[row.key]))
                panels[row.key] = r.ok ? (r.json.panel as Panel | null) : null;
        }, 250);
    }
    function discard(): void {
        for (const key of Object.keys(chosen)) delete chosen[key];
        for (const key of Object.keys(problems)) delete problems[key];
        failed.value = [];
    }
    function save(): void {
        if (risky.value.length > 0) asking.value = true;
        else void send();
    }
    async function send(typed = '', only: string[] | null = null): Promise<void> {
        busy.value = true;
        const rows = changes.value.filter((r) => only === null || only.includes(r.key));
        const answer = await ask(from.shell(), 'PUT', '/admin/settings/values', {
            changes: rows.map((r) => ({
                key: r.key,
                value: chosen[r.key],
                version: r.overridden ? r.version : 0,
                typed: r.typed ? typed : null,
            })),
        });
        busy.value = asking.value = false;
        if (!answer.ok) {
            note.value = '';
            failed.value = [];
            problems[rows[0]?.key ?? ''] = answer.problem;
            return;
        }
        const results = answer.json.results as {
            key: string;
            state: string;
            message: string | null;
        }[];
        failed.value = results
            .filter((r) => ['refused', 'conflict'].includes(r.state))
            .map((r) => r.key);
        for (const r of results) {
            delete problems[r.key];
            if (failed.value.includes(r.key)) problems[r.key] = r.message ?? '';
            else {
                delete chosen[r.key];
                delete panels[r.key];
                if (r.state === 'waiting') waits[r.key] = r.message ?? '';
            }
        }
        const saved = results.filter((r) => r.state === 'saved').length;
        savedCount.value = saved;
        note.value = saved > 0 ? choice(t('saved'), saved) : '';
        router.reload({ only: from.reload });
    }
    const partly = computed(() => {
        if (failed.value.length === 0) return '';
        const key = failed.value.join(', ');
        return savedCount.value > 0
            ? t('partly', { key, count: savedCount.value })
            : t('failed_one', { key });
    });
    async function reset(row: Row): Promise<void> {
        const r = await ask(from.shell(), 'DELETE', '/admin/settings/values/' + row.key);
        delete chosen[row.key];
        if (!r.ok) problems[row.key] = r.problem;
        else if (r.json.state === 'waiting') waits[row.key] = String(r.json.message ?? '');
        else note.value = t('reset_done');
        router.reload({ only: from.reload });
    }

    // A page left with unsaved choices asks first; nothing is lost by a wrong click.
    const leaving = (e: BeforeUnloadEvent): void => {
        if (changes.value.length > 0) e.preventDefault();
    };
    onMounted(() => window.addEventListener('beforeunload', leaving));
    onBeforeUnmount(() => window.removeEventListener('beforeunload', leaving));

    const say = (row: Row): string => {
        const value = chosen[row.key];
        if (row.control === 'secret') return '•••';
        if (typeof value === 'boolean') return value ? t('on') : t('off');
        if (Array.isArray(value)) return value.length ? value.join(', ') : t('none');
        if (value && typeof value === 'object') return Object.values(value).flat().join(' · ');
        return (
            row.choices?.find((c) => c.value === value)?.label ??
            `${String(value)}${row.unit ? ' ' + row.unit : ''}`
        );
    };

    return {
        chosen,
        panels,
        problems,
        waits,
        failed,
        note,
        busy,
        asking,
        free,
        held,
        changes,
        risky,
        word,
        partly,
        change,
        discard,
        save,
        send,
        reset,
        say,
    };
}
export type SettingDesk = ReturnType<typeof useSettingRows>;
