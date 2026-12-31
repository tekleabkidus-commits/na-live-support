<script setup lang="ts">
// B6-S11 J01 to J19: one group of settings. What a person chose stays on the page until they save;
// each key then gets its own answer, so one refusal never loses the others (J18). What a change
// will do is asked for while it is still a choice (J08, J09).
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import PendingList, { type Pending } from '@/Components/Settings/PendingList.vue';
import SettingRow, { type Panel, type Row } from '@/Components/Settings/SettingRow.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';

const props = defineProps<{
    copy: Texts;
    shell: Texts;
    words: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    group: string;
    title: string;
    help: string;
    fourEyes: boolean;
    page: { rows: Row[]; links: { label: string; body: string; href: string }[] };
    pending: Pending[];
    quotas: {
        mark: number;
        bars: {
            key: string;
            label: string;
            said: string | null;
            percent: number | null;
            state: string;
        }[];
    } | null;
    start: { key: string; label: string; done: boolean; href: string | null }[] | null;
}>();

const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const w = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.words, path, vars);
const wide = useWide();
const mayEdit = computed(() => props.can['settings.edit'] === true && wide.value);

const chosen = reactive<Record<string, unknown>>({});
const panels = reactive<Record<string, Panel | null>>({});
const problems = reactive<Record<string, string>>({});
const waits = reactive<Record<string, string>>({});
const failed = ref<string[]>([]);
const note = ref('');
const savedCount = ref(0);
const busy = ref(false);
const asking = ref(false);

const free = computed(() => props.page.rows.filter((r) => r.editable));
const held = computed(() => props.page.rows.filter((r) => !r.editable));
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
        const r = await ask(props.shell, 'POST', '/admin/settings/consequence', {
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
    const answer = await ask(props.shell, 'PUT', '/admin/settings/values', {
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
    const results = answer.json.results as { key: string; state: string; message: string | null }[];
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
    router.reload({ only: ['page', 'pending', 'start', 'menu'] });
}
const partly = computed(() => {
    if (failed.value.length === 0) return '';
    const key = failed.value.join(', ');
    return savedCount.value > 0
        ? t('partly', { key, count: savedCount.value })
        : t('failed_one', { key });
});
async function reset(row: Row): Promise<void> {
    const r = await ask(props.shell, 'DELETE', '/admin/settings/values/' + row.key);
    delete chosen[row.key];
    if (!r.ok) problems[row.key] = r.problem;
    else if (r.json.state === 'waiting') waits[row.key] = String(r.json.message ?? '');
    else note.value = t('reset_done');
    router.reload({ only: ['page', 'pending'] });
}

// A page left with unsaved choices asks first; nothing is lost by a wrong click.
const leaving = (e: BeforeUnloadEvent): void => {
    if (changes.value.length > 0) e.preventDefault();
};
onMounted(() => window.addEventListener('beforeunload', leaving));
onBeforeUnmount(() => window.removeEventListener('beforeunload', leaving));

const startHidden = ref(false);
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
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        :active="group"
        :title="title"
        :sub="help"
        :chip="can['settings.edit'] ? 'settings.edit' : 'settings.view'"
    >
        <template v-if="mayEdit && changes.length > 0" #actions>
            <button type="button" class="set-btn" data-testid="discard" @click="discard">
                {{ t('discard') }}
            </button>
            <button
                type="button"
                class="set-btn p"
                :disabled="busy"
                data-testid="save"
                @click="save"
            >
                {{ busy ? t('saving') : choice(t('save'), changes.length) }}
            </button>
        </template>

        <p v-if="can['settings.edit'] !== true" class="set-note">{{ t('read_only') }}</p>
        <p v-if="partly" class="set-bad" role="alert" data-testid="partly">
            {{ partly }}
            <button type="button" class="set-link" data-testid="retry" @click="send('', failed)">
                {{ t('retry') }}
            </button>
        </p>
        <p v-else-if="note" class="set-good" role="status" data-testid="saved">{{ note }}</p>

        <PendingList
            :pending="pending"
            :words="words"
            :shell="shell"
            base="/admin/settings/changes"
        />

        <section v-if="start && !startHidden" class="set-card pad start" data-testid="start-list">
            <h2>{{ w('start.title') }}</h2>
            <p class="set-help">
                {{
                    w('start.body', {
                        company: String(
                            page.rows.find((r) => r.key === 'tenant.company_name')?.said ?? '',
                        ),
                    })
                }}
            </p>
            <ul>
                <li v-for="step in start" :key="step.key" :class="{ done: step.done }">
                    <span aria-hidden="true">{{ step.done ? '✓' : '○' }}</span>
                    <span>{{ step.label }}</span>
                    <span v-if="step.done" class="set-muted">{{ w('start.done') }}</span>
                    <a v-else-if="step.href" class="set-link" :href="step.href">{{
                        w('start.go')
                    }}</a>
                </li>
            </ul>
            <button type="button" class="set-link" @click="startHidden = true">
                {{ w('start.hide') }}
            </button>
        </section>

        <section v-if="quotas" class="set-card pad bars" data-testid="quota-bars">
            <h2>{{ w('quota.title') }}</h2>
            <div
                v-for="bar in quotas.bars"
                :key="bar.key"
                class="bar"
                :data-testid="'quota-' + bar.key"
            >
                <div class="bar-h">
                    <b>{{ bar.label }}</b
                    ><span>{{ bar.said ?? w('quota.unknown') }}</span>
                </div>
                <div
                    v-if="bar.percent !== null"
                    class="bar-b"
                    role="meter"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-valuenow="bar.percent"
                    :aria-label="bar.label"
                >
                    <span
                        class="bar-f"
                        :class="bar.state"
                        :style="{ inlineSize: bar.percent + '%' }"
                    />
                    <span class="bar-m" :style="{ insetInlineStart: quotas.mark + '%' }" />
                </div>
                <div v-if="bar.percent !== null" class="set-muted bar-h">
                    <span
                        >{{ w('quota.percent', { percent: bar.percent })
                        }}<template v-if="bar.state === 'past'"> · {{ w('quota.past') }}</template
                        ><template v-if="bar.state === 'full'">
                            · {{ w('quota.full') }}</template
                        ></span
                    ><span>▲ {{ w('quota.mark', { percent: quotas.mark }) }}</span>
                </div>
            </div>
            <p class="set-muted">{{ w('quota.explain', { percent: quotas.mark }) }}</p>
        </section>

        <section v-if="free.length" class="set-card" data-testid="setting-rows">
            <SettingRow
                v-for="row in free"
                :key="row.key"
                :row="row"
                :copy="copy"
                :model-value="row.key in chosen ? chosen[row.key] : row.value"
                :changed="row.key in chosen"
                :may="mayEdit"
                :panel="panels[row.key]"
                :counted="w('confirm.counted')"
                :problem="problems[row.key]"
                :waiting="waits[row.key]"
                @update:model-value="change(row, $event)"
                @reset="reset(row)"
            />
        </section>

        <a v-for="link in page.links" :key="link.href + link.label" :href="link.href" class="cross">
            <span
                ><b>{{ link.label }}</b
                ><br />{{ link.body }}</span
            ><span aria-hidden="true">↗</span>
        </a>

        <details v-if="held.length" class="set-card held" data-testid="held">
            <summary>{{ choice(t('held_title'), held.length) }}</summary>
            <p class="set-help">{{ t('held_body') }}</p>
            <SettingRow
                v-for="row in held"
                :key="row.key"
                :row="row"
                :copy="copy"
                :model-value="row.value"
                :changed="false"
                :may="false"
            />
        </details>

        <AskDialog
            v-if="asking"
            :title="
                changes.length === 1
                    ? w('confirm.title', { label: changes[0]?.label ?? '' })
                    : w('confirm.title_many', { count: changes.length })
            "
            :yes="w('confirm.save')"
            :no="w('confirm.cancel')"
            :busy="busy"
            :word="word"
            :word-label="word ? w('confirm.type', { word }) : ''"
            testid="settings-confirm"
            @no="asking = false"
            @yes="send($event.typed)"
        >
            <p v-for="row in changes" :key="row.key">
                {{ w('confirm.change', { label: row.label, old: row.said, new: say(row) }) }}
            </p>
            <template v-for="row in changes" :key="'p' + row.key">
                <ul v-if="panels[row.key]" class="ask-lines">
                    <li v-for="(line, i) in panels[row.key]!.lines" :key="i">
                        <span aria-hidden="true">{{
                            line.tone === 'ok' ? '✓' : line.tone === 'warn' ? '!' : '·'
                        }}</span>
                        {{ line.text }}
                    </li>
                </ul>
            </template>
            <p class="set-muted">
                {{ fourEyes && risky.length ? w('confirm.four_eyes') : w('confirm.recorded') }}
            </p>
        </AskDialog>
    </SettingsShell>
</template>

<style>
.cross {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border: 1px dashed var(--ds-border-strong);
    border-radius: 10px;
    color: var(--ds-text-secondary);
    text-decoration: none;
}
.cross b {
    color: var(--ds-text-primary);
}
.held > summary {
    padding: 12px 16px;
    font-weight: 600;
    cursor: pointer;
}
.held > .set-help {
    margin: 0;
    padding: 0 16px 12px;
}
.start,
.bars {
    display: grid;
    gap: 10px;
}
.start p,
.bars p {
    margin: 0;
}
.start ul,
.ask-lines {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 6px;
}
.start li {
    display: flex;
    gap: 10px;
    align-items: center;
    min-height: 30px;
}
.start li > :last-child {
    margin-inline-start: auto;
}
.start li.done {
    color: var(--ds-text-muted);
}
.start > .set-link {
    justify-self: start;
    font-weight: 400;
}
.bar {
    display: grid;
    gap: 4px;
}
.bar-h {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.bar-b {
    position: relative;
    height: 10px;
    border-radius: 5px;
    background: var(--ds-inset-bg);
    overflow: hidden;
}
.bar-f {
    position: absolute;
    inset-block: 0;
    inset-inline-start: 0;
    background: var(--ds-text-secondary);
}
.bar-f.past {
    background: var(--ds-warn-text);
}
.bar-f.full {
    background: var(--ds-danger-text);
}
.bar-m {
    position: absolute;
    inset-block: 0;
    width: 2px;
    background: var(--ds-text-primary);
}
</style>
