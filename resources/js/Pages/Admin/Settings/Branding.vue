<script setup lang="ts">
// Doc 16 §4.1, §8 (B7-S10 to B7-S21): the look of the company. The page itself keeps the platform's own
// colors: a draft nobody can read is repaired with a tool everybody can read. Phones read.
import { computed, nextTick, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import PendingList from '@/Components/Settings/PendingList.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';
import ColorsTab from '@/Components/Branding/ColorsTab.vue';
import EmailsTab, { type Email } from '@/Components/Branding/EmailsTab.vue';
import HistoryTab, { type Compared } from '@/Components/Branding/HistoryTab.vue';
import IdentityTab from '@/Components/Branding/IdentityTab.vue';
import InventoryTab, { type Tile } from '@/Components/Branding/InventoryTab.vue';
import LinksTab from '@/Components/Branding/LinksTab.vue';
import LoginTab from '@/Components/Branding/LoginTab.vue';
import PreviewPane from '@/Components/Branding/PreviewPane.vue';
import PublishDialog from '@/Components/Branding/PublishDialog.vue';
import SendersTab, { type Senders } from '@/Components/Branding/SendersTab.vue';
import { useDesk } from '@/Components/Branding/desk';
import type { Draft, Finding, Language, Report, Version } from '@/Components/Branding/types';

const props = defineProps<{
    copy: Texts;
    words: Texts;
    shell: Texts;
    menu: MenuRow[];
    can: Record<string, boolean>;
    tab: string;
    draft: Draft;
    live: Version | null;
    fresh: boolean;
    reach: { staff: number; widgets: number; sites: string[]; emails: number; languages: number };
    second: boolean;
    languages: Language[];
    limits: Record<string, number>;
    fonts: string[];
    standard: Record<string, string>;
    left: boolean;
    emails?: Email[];
    versions?: Version[];
    senders?: Senders;
    tiles?: Tile[];
    history?: Version[];
}>();
const TABS = ['identity', 'colors', 'login', 'emails', 'links', 'senders', 'inventory', 'history'];
const c = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const w = (path: string): string => text(props.words, path);
const table = (path: string): Record<string, string> =>
    (props.words[path] ?? {}) as Record<string, string>;
const wide = useWide();
const mayEdit = props.can['branding.edit'] === true;
const desk = useDesk(props.draft, mayEdit, wide, props.shell);
const now = desk.draft;
const live = ref(props.live);
const history = ref(props.history ?? []);

const locale = (usePage().props.locale as string | undefined) ?? document.documentElement.lang;
const first = computed(
    () => props.languages.find((l) => l.code === locale)?.code ?? props.languages[0]?.code ?? 'en',
);
const field = (path: string): string => w('field.' + path.replaceAll('.', '_'));
const nameOf = (path: string): string =>
    field(path) || field(path.split('.').slice(0, -1).join('.')) || w('field.other');

const failures = computed(() => now.report?.failures ?? []);
const contrastOf = (tab: string): Finding[] =>
    failures.value.filter((f) => f.group === 'contrast' && f.tab === tab);
const problemOf = (path: string): string =>
    failures.value.find((f) => f.field === path)?.title ?? '';
const problemsAt = (start: string): string[] =>
    failures.value.filter((f) => f.field.startsWith(start)).map((f) => f.title);
const badLanguages = (path: string): string[] =>
    failures.value
        .filter((f) => f.field.startsWith(path + '.'))
        .map((f) => f.field.slice(path.length + 1));
const PANE: Record<string, 'login' | 'chrome' | 'footer'> = {
    identity: 'login',
    colors: 'chrome',
    login: 'login',
    links: 'footer',
};
const said = computed(() => ({ am: w('specimen_am'), en: w('specimen_en') }));

function fix(change: { path: string; value: unknown }): void {
    desk.set(change.path, change.value);
    void desk.flush();
}

const publishing = ref(false);
const back = ref<{ version: Version; report: Report | null } | null>(null);
async function open(): Promise<void> {
    if (await desk.flush()) publishing.value = true;
}
async function again(): Promise<void> {
    const at = back.value;
    if (at) return void (await undo(at.version));
    const r = await ask(props.shell, 'PUT', '/admin/settings/branding/draft', {
        changes: { product_name: now.theme.product_name },
    });
    if (r.ok) desk.learn(r.json as unknown as Partial<Draft>);
}
async function undo(version: Version): Promise<void> {
    const r = await ask(props.shell, 'GET', `/admin/settings/branding/versions/${version.version}`);
    if (!r.ok) return;
    publishing.value = false;
    back.value = { version, report: r.json.report as Report | null };
    await nextTick();
    publishing.value = true;
}
function published(fresh: { history: Version[] } & Partial<Draft>): void {
    desk.learn(fresh);
    history.value = fresh.history;
    live.value = fresh.history[0] ?? null;
}
function goTo(finding: Finding): void {
    const href = '/admin/settings/branding/' + finding.tab;
    if (finding.tab === props.tab) {
        close();
        void nextTick(toField);
    } else window.location.assign(href + '#repair');
}
/** A refusal opens the field it speaks of (B7-S19 S13). */
function toField(): void {
    const field = document.querySelector<HTMLElement>(
        '.br-cols [aria-invalid], .br-cols .br-find.stop button',
    );
    field?.scrollIntoView({ block: 'center' });
    field?.focus({ preventScroll: true });
}
onMounted(() => {
    if (window.location.hash === '#repair') void nextTick(toField);
});
function close(): void {
    publishing.value = false;
    back.value = null;
}

const discarding = ref(false);
const problem = ref('');
async function discard(): Promise<void> {
    const r = await ask(props.shell, 'DELETE', '/admin/settings/branding/draft');
    problem.value = r.problem;
    if (!r.ok) return;
    discarding.value = false;
    window.location.reload();
}
async function preview(): Promise<void> {
    if (!(await desk.flush())) return;
    const r = await ask(props.shell, 'POST', '/admin/settings/branding/preview');
    if (r.ok) window.location.assign(String(r.json.href ?? '/'));
    else problem.value = r.problem;
}
const chip = computed(() =>
    now.desk.exists ? choice(c('draft_chip'), now.desk.changes.length) : '',
);
const blocked = computed(() => failures.value.length);
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="branding"
        :title="c('title')"
        :sub="c(tab + '.sub') && tab !== 'history' ? c(tab + '.sub') : ''"
        :chip="chip"
        :narrow-title="c('narrow_title')"
        :narrow-body="c('narrow_body')"
        full
    >
        <template v-if="mayEdit" #actions>
            <button
                v-if="now.desk.exists && desk.open.value"
                type="button"
                class="set-btn"
                data-testid="discard"
                @click="discarding = true"
            >
                {{ c('discard') }}
            </button>
            <button
                v-if="now.desk.exists"
                type="button"
                class="set-btn"
                data-testid="preview"
                @click="preview"
            >
                {{ c('preview_draft') }}
            </button>
            <button
                type="button"
                class="set-btn p"
                :disabled="now.desk.held || desk.lost.value || !now.desk.exists"
                data-testid="publish"
                @click="open"
            >
                {{ c('publish') }}
            </button>
        </template>

        <nav class="br-tabs" :aria-label="c('tabs')">
            <a
                v-for="t in TABS"
                :key="t"
                :href="'/admin/settings/branding/' + t"
                :aria-current="t === tab ? 'page' : undefined"
                :data-testid="'tab-' + t"
                >{{ c('tab.' + t) }}</a
            >
        </nav>
        <p class="br-state">
            <span v-if="live" data-testid="live-version"
                >{{ c('live', { version: live.version }) }},
                {{
                    live.by ? c('live_by', { time: live.at, person: live.by }) : c('live_seed')
                }}</span
            >
            <span role="status" data-testid="save-state">{{
                desk.saving.value
                    ? c('saving')
                    : now.desk.saved
                      ? c('saved', { time: now.desk.saved })
                      : c('no_draft')
            }}</span>
            <span v-if="blocked && now.desk.exists" class="set-chip warn"
                >⚠ {{ choice(c('dialog.blocked_body'), blocked) }}</span
            >
        </p>

        <p v-if="left" class="set-good" role="status">{{ c('left_preview') }}</p>
        <p v-if="!mayEdit" class="set-muted" data-testid="read-only">{{ c('read_only') }}</p>
        <div v-if="now.desk.held && mayEdit" class="br-find" role="status" data-testid="held">
            <p>
                ◈
                {{ c('held', { person: now.desk.holder ?? '', time: now.desk.since ?? '' }) }}
            </p>
            <button
                v-if="wide"
                type="button"
                class="set-btn sm"
                data-testid="take-over"
                @click="desk.take"
            >
                {{ c('take_over') }}
            </button>
        </div>
        <p v-if="desk.lost.value" class="set-bad" role="alert" data-testid="lost-hold">
            {{ c('lost_hold') }}
        </p>
        <div v-if="desk.failed.value" class="br-find stop" role="alert" data-testid="save-failed">
            <b>⚠ {{ c('save_failed', { field: nameOf(desk.failed.value.path) }) }}</b>
            <p>{{ desk.failed.value.problem }} {{ c('save_failed_body') }}</p>
            <button type="button" class="set-btn sm" @click="desk.retry">{{ c('retry') }}</button>
        </div>
        <p v-if="problem" class="set-bad" role="alert">{{ problem }}</p>
        <PendingList
            :pending="now.pending"
            :words="words"
            :shell="shell"
            base="/admin/settings/changes"
        />

        <div class="br-cols" :class="{ one: !PANE[tab] }">
            <div class="br-stack">
                <IdentityTab
                    v-if="tab === 'identity'"
                    :desk="desk"
                    :copy="copy"
                    :shell="shell"
                    :limits="limits"
                    :fresh="fresh"
                    :field="field"
                    :problem-of="problemOf"
                />
                <ColorsTab
                    v-else-if="tab === 'colors'"
                    :desk="desk"
                    :copy="copy"
                    :fonts="fonts"
                    :standard="standard"
                    :names="table('pair')"
                    :places="table('pair_place')"
                    :field="field"
                    :findings="contrastOf('colors')"
                    :said="said"
                    @fix="fix"
                />
                <LoginTab
                    v-else-if="tab === 'login'"
                    :desk="desk"
                    :copy="copy"
                    :shell="shell"
                    :languages="languages"
                    :limits="limits"
                    :regions="table('region')"
                    :screens="table('region_screen')"
                    :field="field"
                    :findings="contrastOf('login')"
                    :bad-languages="badLanguages"
                    @fix="fix"
                />
                <EmailsTab
                    v-else-if="tab === 'emails' && emails"
                    :desk="desk"
                    :emails="emails"
                    :versions="versions ?? []"
                    :copy="copy"
                    :names="table('field')"
                    :shell="shell"
                    :languages="languages"
                    :limits="limits"
                    :can="mayEdit && wide"
                    :bad-languages="badLanguages"
                />
                <LinksTab
                    v-else-if="tab === 'links'"
                    :desk="desk"
                    :copy="copy"
                    :languages="languages"
                    :limits="limits"
                    :field="field"
                    :problems-at="problemsAt"
                    :bad-languages="badLanguages"
                />
                <SendersTab
                    v-else-if="tab === 'senders' && senders"
                    :desk="desk"
                    :senders="senders"
                    :copy="copy"
                    :shell="shell"
                    :can="mayEdit"
                    :purposes="table('sender')"
                    :limits="limits"
                />
                <InventoryTab
                    v-else-if="tab === 'inventory' && tiles"
                    :draft="now"
                    :tiles="tiles"
                    :copy="copy"
                    :languages="languages"
                    :first="first"
                    :emails="emails ?? []"
                    :shell="shell"
                />
                <HistoryTab
                    v-else-if="tab === 'history'"
                    :history="history"
                    :copy="copy"
                    :shell="shell"
                    :languages="languages"
                    :first="first"
                    :can="mayEdit"
                    :wide="wide"
                    @back="
                        (seen: Compared, version: Version) => {
                            back = { version, report: seen.report };
                            publishing = true;
                        }
                    "
                />
            </div>
            <PreviewPane
                v-if="PANE[tab]"
                :draft="now"
                :show="PANE[tab]!"
                :copy="copy"
                :languages="languages"
                :first="first"
            />
        </div>

        <PublishDialog
            v-if="publishing"
            :back="back?.version ?? null"
            :report="back ? back.report : now.report"
            :draft="now"
            :live="live"
            :reach="reach"
            :second="second"
            :names="table('pair')"
            :places="table('pair_place')"
            :name="back ? (now.facts[first]?.product ?? '') : now.theme.product_name"
            :copy="copy"
            :shell="shell"
            :wide="wide"
            @close="close"
            @again="again"
            @go="goTo"
            @done="published"
            @undo="undo"
        />
        <AskDialog
            v-if="discarding"
            danger
            :title="c('discard_title')"
            :yes="c('discard_yes')"
            :no="c('keep')"
            testid="discard-ask"
            @no="discarding = false"
            @yes="discard"
        >
            <p>
                {{
                    choice(c('discard_body'), now.desk.changes.length, {
                        changes: now.changed,
                    })
                }}
            </p>
        </AskDialog>
    </SettingsShell>
</template>

<style>
@import '../../../../css/branding.css';
</style>
