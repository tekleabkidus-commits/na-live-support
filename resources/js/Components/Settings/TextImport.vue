<script setup lang="ts">
// B6-S14 N06: a translator's file. It is read first and every line gets its answer; nothing is
// stored until somebody presses "use". The refused lines can be taken back as a file with the
// reason in a column of its own.
import { computed, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { choice, text, type Texts } from './screens';

interface Line {
    row: number;
    key: string;
    verdict: 'ready' | 'same' | 'refused';
    text: string;
    reason: string;
}
const props = defineProps<{ copy: Texts; shell: Texts; language: { code: string; own: string } }>();
const emit = defineEmits<{ close: [] }>();
const f = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, 'file.' + path, vars);

const box = ref<HTMLDialogElement | null>(null);
onMounted(() => box.value?.showModal());
const file = ref<File | null>(null);
const seen = ref<{ counts: Record<string, number>; lines: Line[]; name: string } | null>(null);
const problem = ref('');
const done = ref('');
const busy = ref(false);

async function send(apply: boolean): Promise<Record<string, unknown> | null> {
    if (!file.value) return null;
    const body = new FormData();
    body.append('file', file.value);
    body.append('apply', apply ? '1' : '0');
    busy.value = true;
    problem.value = '';
    try {
        const r = await fetch(`/admin/settings/texts/${props.language.code}/import`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(
                    document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
                ),
            },
            body,
        });
        const json = (await r.json()) as Record<string, unknown>;
        if (r.ok) return json;
        problem.value = String(json.detail ?? text(props.shell, 'failed'));
    } catch {
        problem.value = text(props.shell, 'offline');
    } finally {
        busy.value = false;
    }
    return null;
}
async function pick(e: Event): Promise<void> {
    file.value = (e.target as HTMLInputElement).files?.[0] ?? null;
    seen.value = null;
    done.value = '';
    const json = await send(false);
    if (json) seen.value = json as unknown as typeof seen.value;
}
async function use(): Promise<void> {
    const json = await send(true);
    if (!json) return;
    done.value = choice(f('applied'), Number(json.applied));
    seen.value = null;
    router.reload();
}
const refused = computed(() => seen.value?.lines.filter((l) => l.verdict === 'refused') ?? []);
function rejects(): void {
    const cell = (s: string): string => '"' + s.replaceAll('"', '""') + '"';
    const rows = [
        ['key', props.language.code, f('reason')],
        ...refused.value.map((l) => [l.key, l.text, l.reason]),
    ];
    const url = URL.createObjectURL(
        new Blob(['\uFEFF' + rows.map((r) => r.map(cell).join(',')).join('\r\n')], {
            type: 'text/csv',
        }),
    );
    const a = document.createElement('a');
    a.href = url;
    a.download = `rejects-${props.language.code}.csv`;
    a.click();
    URL.revokeObjectURL(url);
}
const mark = { ready: '✓', same: '=', refused: '✕' } as const;
</script>

<template>
    <dialog
        ref="box"
        class="ask imp"
        :aria-label="f('import')"
        data-testid="text-import"
        @cancel.prevent="emit('close')"
    >
        <div class="ask-in">
            <h2 class="ask-t">{{ f('import') }} · {{ language.own }}</h2>
            <label class="ask-f">
                <span>{{ f('choose') }}</span>
                <input
                    type="file"
                    accept=".csv,text/csv"
                    data-testid="import-file"
                    @change="pick"
                />
            </label>
            <p v-if="busy" class="set-muted" role="status">{{ f('reading') }}</p>
            <p v-if="problem" class="ask-p" role="alert" data-testid="import-problem">
                ! {{ problem }}
            </p>
            <p v-if="done" class="set-good" role="status" data-testid="import-done">{{ done }}</p>
            <template v-if="seen">
                <p>
                    <b>{{ seen.name }}</b> · {{ choice(f('rows'), seen.counts.rows ?? 0) }}
                </p>
                <p class="imp-c" data-testid="import-counts">
                    <span class="set-chip ok"
                        >✓ {{ f('count_ready', { count: seen.counts.ready ?? 0 }) }}</span
                    >
                    <span class="set-chip">{{
                        f('count_same', { count: seen.counts.same ?? 0 })
                    }}</span>
                    <span class="set-chip bad">{{
                        f('count_refused', { count: seen.counts.refused ?? 0 })
                    }}</span>
                </p>
                <div class="imp-t">
                    <table class="log">
                        <thead>
                            <tr>
                                <th scope="col">{{ f('col_row') }}</th>
                                <th scope="col">{{ f('col_key') }}</th>
                                <th scope="col">{{ f('col_result') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in seen.lines" :key="l.row" :data-verdict="l.verdict">
                                <td>{{ l.row }}</td>
                                <td>
                                    <code>{{ l.key }}</code>
                                </td>
                                <td>{{ mark[l.verdict] }} {{ l.reason }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="set-muted">{{ f('explain') }} {{ f('first_only') }}</p>
            </template>
            <div class="ask-a">
                <button
                    v-if="refused.length"
                    type="button"
                    class="set-btn"
                    data-testid="import-rejects"
                    @click="rejects"
                >
                    {{ choice(f('rejects'), refused.length) }}
                </button>
                <button
                    type="button"
                    class="set-btn"
                    data-testid="import-close"
                    @click="emit('close')"
                >
                    {{ text(copy, 'cancel') }}
                </button>
                <button
                    v-if="seen && (seen.counts.ready ?? 0) > 0"
                    type="button"
                    class="set-btn p"
                    :disabled="busy"
                    data-testid="import-apply"
                    @click="use"
                >
                    {{ choice(f('apply'), seen.counts.ready ?? 0) }}
                </button>
            </div>
        </div>
    </dialog>
</template>

<style>
.ask.imp {
    width: min(760px, calc(100vw - 32px));
}
.imp p {
    margin: 0;
}
.imp-c {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.imp-t {
    max-height: 300px;
    overflow: auto;
}
</style>
