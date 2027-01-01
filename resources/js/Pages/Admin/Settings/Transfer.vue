<script setup lang="ts">
// B6-S15: the configuration as a file. The upload is a formality and the apply a consequence; the
// list in between is the page. A run goes on without this page, which only asks how far it is.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import PendingList, { type Pending } from '@/Components/Settings/PendingList.vue';
import TransferList from '@/Components/Settings/TransferList.vue';
import TransferResult from '@/Components/Settings/TransferResult.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';
import { canTick, type List, type Transfer } from '@/Components/Settings/transfer';

const props = defineProps<{
    copy: Texts;
    words: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    company: string;
    fourEyes: boolean;
    pending: Pending[];
    summary: Record<string, number> | null;
    recent: Transfer[];
    list: List | null;
    last: List | null;
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const wide = useWide();
const right = computed(() => props.can['settings.edit'] === true);
const may = computed(() => right.value && wide.value);

// The first page: a file out, a file in.
const included = computed(() => {
    const s = props.summary ?? {};
    const n = (key: string): number => s[key] ?? 0;
    return [
        choice(t('export.settings'), n('settings')),
        t('export.look', { count: n('look') }),
        choice(t('export.flags'), n('flags')),
        choice(t('export.languages'), n('languages')),
        choice(t('export.texts'), n('texts')),
        choice(t('export.calendars'), n('calendars'), { holidays: n('holidays') }),
        choice(t('export.notifications'), n('notifications')),
    ];
});
const LEFT_OUT = ['secrets', 'people', 'data', 'stops'];
const busy = ref(false);
const problem = ref('');
const done = ref('');
const over = ref(false);
const picker = ref<HTMLInputElement | null>(null);

async function take(): Promise<void> {
    busy.value = true;
    problem.value = done.value = '';
    try {
        const r = await fetch('/admin/settings/transfer/export', {
            headers: { Accept: 'application/json' },
        });
        if (!r.ok) throw new Error();
        const name =
            r.headers.get('content-disposition')?.match(/filename="([^"]+)"/)?.[1] ?? 'config.json';
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await r.blob());
        link.download = name;
        link.click();
        URL.revokeObjectURL(link.href);
        done.value = t('export.done', { file: name });
        router.reload({ only: ['recent'] });
    } catch {
        problem.value = text(props.shell, 'failed');
    } finally {
        busy.value = false;
    }
}
async function give(file: File | null | undefined): Promise<void> {
    if (!file || !may.value) return;
    busy.value = true;
    problem.value = done.value = '';
    const body = new FormData();
    body.append('file', file);
    try {
        const r = await fetch('/admin/settings/transfer', {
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
        if (r.ok) router.visit('/admin/settings/transfer/' + String(json.id));
        else problem.value = String(json.detail ?? text(props.shell, 'failed'));
    } catch {
        problem.value = text(props.shell, 'offline');
    } finally {
        busy.value = false;
        if (picker.value) picker.value.value = '';
    }
}
function dropped(e: DragEvent): void {
    over.value = false;
    void give(e.dataTransfer?.files[0]);
}
const outcome = (r: Transfer): string => {
    const vars = { ...r.counts };
    if (r.state === 'reviewing')
        return r.waits
            ? t('state.waits')
            : choice(t('state.reviewing'), r.counts.ready + r.counts.look + r.counts.blocked);
    if (r.state === 'finished')
        return t(r.counts.failed > 0 ? 'state.finished_failed' : 'state.finished', vars);
    return t('state.' + r.state, vars);
};

// The second page: one list.
const now = ref<Transfer | null>(props.list?.transfer ?? null);
watch(
    () => props.list,
    (list) => {
        now.value = list?.transfer ?? null;
        ticked.value = first();
    },
);
const rows = computed(() => props.list?.groups.flatMap((g) => g.rows) ?? []);
const first = (): Set<string> => new Set(rows.value.filter((r) => r.ticked).map((r) => r.id));
const ticked = ref(first());
const changes = computed(() => rows.value.filter((r) => r.verdict !== 'same'));
const blocked = computed(() => rows.value.filter((r) => r.verdict === 'blocked'));
const left = computed(() => rows.value.filter((r) => canTick(r) && !ticked.value.has(r.id)));
const look = computed(
    () =>
        props.list?.groups.some(
            (g) => g.group === 'branding' && g.rows.some((r) => ticked.value.has(r.id)),
        ) ?? false,
);
const asking = ref<'apply' | 'discard' | null>(null);
const base = computed(() => '/admin/settings/transfer/' + (now.value?.id ?? ''));

async function apply(): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'POST', base.value + '/apply', { rows: [...ticked.value] });
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    asking.value = null;
    now.value = r.json.transfer as Transfer;
    if (r.json.state === 'waiting') router.reload();
    else follow();
}
async function again(row: string | null): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'POST', base.value + '/again', { row });
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) return;
    now.value = r.json.transfer as Transfer;
    follow();
}
async function discard(): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'DELETE', base.value);
    busy.value = false;
    problem.value = r.problem;
    if (r.ok) router.visit('/admin/settings/transfer');
}

let timer: ReturnType<typeof setTimeout> | undefined;
function follow(): void {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        const r = await ask(props.shell, 'GET', base.value + '/state');
        if (r.ok) now.value = r.json.transfer as Transfer;
        if (now.value?.state === 'running') follow();
        else router.reload();
    }, 1000);
}
onMounted(() => {
    if (now.value?.state === 'running') follow();
});
onBeforeUnmount(() => clearTimeout(timer));
const reached = computed(() =>
    now.value ? now.value.counts.applied + now.value.counts.failed : 0,
);
const some = (list: { label: string }[]): string =>
    list
        .slice(0, 4)
        .map((r) => r.label)
        .join(' · ') + (list.length > 4 ? ' · ' + t('ask.more', { count: list.length - 4 }) : '');
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="transfer"
        :title="now ? t('list.title', { file: now.file }) : t('title')"
        :sub="now ? `${now.by} · ${now.at}` : ''"
        :narrow-title="t('narrow.title')"
        :narrow-body="t('narrow.body')"
        :full="now !== null"
    >
        <PendingList
            :pending="pending"
            :words="words"
            :shell="shell"
            base="/admin/settings/changes"
        />
        <p v-if="problem && asking === null" class="set-bad" role="alert">{{ problem }}</p>
        <p v-if="done" class="set-good" role="status">{{ done }}</p>
        <p v-if="!right" class="set-note">{{ t('import.no_right') }}</p>

        <!-- One list: looked at, running, or done -->
        <template v-if="list && now">
            <div v-if="now.other" class="set-note" data-testid="transfer-other">
                <span
                    ><b>{{ t('other.title') }}.</b>
                    {{ t('other.body', { source: now.source, company }) }}</span
                >
            </div>

            <section
                v-if="now.state === 'running'"
                class="set-card pad tp-run"
                data-testid="transfer-running"
            >
                <h2>{{ choice(t('run.title'), now.counts.ticked) }}</h2>
                <div
                    class="tp-bar"
                    role="progressbar"
                    :aria-valuenow="reached"
                    aria-valuemin="0"
                    :aria-valuemax="now.counts.ticked"
                    :aria-valuetext="t('run.of', { done: reached, all: now.counts.ticked })"
                >
                    <i :style="{ inlineSize: (100 * reached) / (now.counts.ticked || 1) + '%' }" />
                </div>
                <b>{{ t('run.of', { done: reached, all: now.counts.ticked }) }}</b>
                <p class="set-muted">{{ t('run.body') }}</p>
            </section>

            <template v-else-if="now.state === 'stopped' || now.state === 'finished'">
                <TransferResult
                    :copy="copy"
                    :list="list"
                    :may="may"
                    :busy="busy"
                    :branding="can['branding.edit'] === true"
                    @again="again"
                />
                <a class="set-link" href="/admin/settings/transfer">{{ t('result.back') }}</a>
            </template>

            <template v-else-if="now.state === 'reviewing'">
                <p v-if="now.waits" class="set-note warn">{{ t('waits') }}</p>
                <div class="tp-top">
                    <div class="tp-chips">
                        <span class="set-chip ok"
                            >✓ {{ t('list.ready', { count: now.counts.ready }) }}</span
                        >
                        <span v-if="now.counts.look" class="set-chip warn"
                            >⚠ {{ t('list.look', { count: now.counts.look }) }}</span
                        >
                        <span v-if="now.counts.blocked" class="set-chip bad"
                            >✕ {{ t('list.blocked', { count: now.counts.blocked }) }}</span
                        >
                    </div>
                    <template v-if="may && !now.waits">
                        <button
                            type="button"
                            class="set-btn"
                            data-testid="transfer-discard"
                            @click="asking = 'discard'"
                        >
                            {{ t('list.discard') }}
                        </button>
                        <button
                            v-if="changes.length > 0"
                            type="button"
                            class="set-btn p"
                            data-testid="transfer-apply"
                            :disabled="ticked.size === 0"
                            @click="asking = 'apply'"
                        >
                            {{ choice(t('list.apply'), ticked.size) }}
                        </button>
                    </template>
                </div>
                <p class="set-muted">
                    {{ changes.length === 0 ? choice(t('list.sub'), 0) : t('list.rule') }}
                    {{ t('list.stays') }}
                </p>
                <TransferList
                    v-model="ticked"
                    :copy="copy"
                    :groups="list.groups"
                    :may="may && !now.waits"
                />
            </template>
            <a v-else class="set-link" href="/admin/settings/transfer">{{ t('result.back') }}</a>
        </template>

        <!-- The first page -->
        <template v-else>
            <template v-if="wide">
                <section class="set-card pad" data-testid="transfer-export">
                    <h2 class="tp-h">{{ t('export.title') }}</h2>
                    <p class="set-muted">{{ t('export.lead') }}</p>
                    <div class="tp-two">
                        <div>
                            <h3>{{ t('export.in') }}</h3>
                            <ul class="tp-l ok">
                                <li v-for="line in included" :key="line">{{ line }}</li>
                            </ul>
                        </div>
                        <div>
                            <h3>{{ t('export.out') }}</h3>
                            <ul class="tp-l no">
                                <li v-for="k in LEFT_OUT" :key="k">
                                    <b>{{ t('export.no_' + k) }}</b>
                                    {{ t(`export.no_${k}_body`) }}
                                </li>
                            </ul>
                        </div>
                    </div>
                    <button
                        v-if="right"
                        type="button"
                        class="set-btn p"
                        :disabled="busy"
                        data-testid="transfer-take"
                        @click="take"
                    >
                        {{ t('export.do') }}
                    </button>
                </section>

                <section v-if="right" class="set-card pad" data-testid="transfer-import">
                    <h2 class="tp-h">{{ t('import.title') }}</h2>
                    <p class="set-muted">{{ t('import.lead') }}</p>
                    <div
                        class="tp-drop"
                        :class="{ over }"
                        @dragover.prevent="over = true"
                        @dragleave="over = false"
                        @drop.prevent="dropped"
                    >
                        <template v-if="busy">{{ t('import.reading') }}…</template>
                        <template v-else>
                            <span>{{ t('import.drop') }}</span>
                            <span class="set-muted">{{ t('import.or') }}</span>
                            <button type="button" class="set-btn" @click="picker?.click()">
                                {{ t('import.choose') }}
                            </button>
                        </template>
                        <input
                            ref="picker"
                            type="file"
                            accept=".json,application/json"
                            class="tp-file"
                            :aria-label="t('import.choose')"
                            tabindex="-1"
                            data-testid="transfer-file"
                            @change="give(($event.target as HTMLInputElement).files?.[0])"
                        />
                    </div>
                    <p class="set-note">
                        <span
                            ><b>{{ t('import.here_title') }}.</b>
                            {{ t('import.here_body', { company }) }}</span
                        >
                    </p>
                </section>
            </template>

            <template v-else-if="last">
                <h2 class="tp-h">{{ t('narrow.last') }} · {{ last.transfer.at }}</h2>
                <p class="set-muted">{{ last.transfer.file }} · {{ last.transfer.by }}</p>
                <TransferResult
                    :copy="copy"
                    :list="last"
                    :may="false"
                    :busy="false"
                    :branding="false"
                />
                <p v-if="last.transfer.state === 'stopped'" class="set-muted">
                    {{ t('narrow.actions') }}
                </p>
            </template>

            <section class="set-card" data-testid="transfer-recent">
                <div class="set-card-h">
                    <h2 class="tp-h">{{ t('recent.title') }}</h2>
                    <span class="set-muted">{{ t('recent.sub') }}</span>
                </div>
                <p v-if="recent.length === 0" class="set-muted tp-none">{{ t('recent.empty') }}</p>
                <ul v-else class="tp-recent">
                    <li v-for="r in recent" :key="r.id">
                        <span class="set-muted">{{ r.at }}</span>
                        <a
                            v-if="r.kind === 'import'"
                            class="set-link"
                            :href="'/admin/settings/transfer/' + r.id"
                            >{{ t('recent.import', { file: r.file }) }}</a
                        >
                        <span v-else>{{ t('recent.export', { file: r.file }) }}</span>
                        <span>{{ r.by }}</span>
                        <b>{{ outcome(r) }}</b>
                    </li>
                </ul>
            </section>
        </template>

        <AskDialog
            v-if="asking === 'apply'"
            :title="choice(t('ask.title'), ticked.size, { all: changes.length })"
            :yes="choice(t('ask.yes'), ticked.size)"
            :no="t('ask.no')"
            :busy="busy"
            :problem="problem"
            testid="transfer-ask"
            @yes="apply"
            @no="asking = null"
        >
            <p>{{ t('ask.body') }}</p>
            <p v-if="blocked.length">
                <b>✕ {{ choice(t('ask.blocked'), blocked.length) }}</b> {{ some(blocked) }}
            </p>
            <p v-if="left.length">
                <b>⚠ {{ choice(t('ask.unticked'), left.length) }}</b> {{ some(left) }}
            </p>
            <p v-if="blocked.length || left.length">{{ t('ask.kept') }}</p>
            <p v-if="look">{{ t('ask.look') }}</p>
            <p v-if="fourEyes">{{ t('ask.two') }}</p>
        </AskDialog>
        <AskDialog
            v-if="asking === 'discard'"
            :title="t('ask.discard_title')"
            :yes="t('ask.discard_yes')"
            :no="t('ask.no')"
            :busy="busy"
            :problem="problem"
            testid="transfer-ask-discard"
            @yes="discard"
            @no="asking = null"
        >
            <p>{{ t('ask.discard_body') }}</p>
        </AskDialog>
    </SettingsShell>
</template>

<style scoped>
.tp-h {
    margin: 0;
    font-size: 16px;
}
.tp-two {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
    gap: 8px 28px;
    margin-block: 10px 16px;
}
.tp-two h3 {
    margin: 0 0 6px;
    font-size: 13.5px;
}
.tp-l {
    display: grid;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.tp-l li {
    padding-inline-start: 20px;
    position: relative;
}
.tp-l li::before {
    position: absolute;
    inset-inline-start: 0;
    content: '✓' / '';
    color: var(--ds-success-text);
}
.tp-l.no li::before {
    content: '✕' / '';
    color: var(--ds-text-muted);
}
.tp-drop {
    display: grid;
    justify-items: center;
    gap: 6px;
    margin-block: 12px;
    padding: 26px 16px;
    border: 1.5px dashed var(--ds-border-strong);
    border-radius: 10px;
    text-align: center;
}
.tp-drop.over {
    border-color: var(--ds-accent);
    background: var(--ds-row-hover);
}
.tp-file {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
}
.tp-none {
    padding: 0 16px 14px;
}
.tp-recent {
    margin: 0;
    padding: 0;
    list-style: none;
}
.tp-recent li {
    display: grid;
    grid-template-columns: 150px 1fr 170px 1fr;
    gap: 4px 14px;
    align-items: center;
    padding: 10px 16px;
    border-block-start: 1px solid var(--ds-border-soft);
    overflow-wrap: anywhere;
}
.tp-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.tp-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-inline-end: auto;
}
.tp-run {
    display: grid;
    gap: 10px;
}
.tp-run h2,
.tp-run p {
    margin: 0;
}
.tp-run h2 {
    font-size: 16px;
}
.tp-bar {
    height: 8px;
    border-radius: 99px;
    background: var(--ds-border-soft);
    overflow: hidden;
}
.tp-bar i {
    display: block;
    height: 100%;
    background: var(--ds-accent);
}
@media (max-width: 767px) {
    .tp-recent li {
        grid-template-columns: 1fr;
    }
}
</style>
