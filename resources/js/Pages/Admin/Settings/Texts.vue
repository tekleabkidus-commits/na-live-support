<script setup lang="ts">
// B6-S14 N01 to N08, N12, N13: the texts of one language. It opens on what is missing, the texts
// people met most often first. Two kinds never mix: the product's texts, which have a shipped
// original to go back to, and the company's own, which have not. One row is edited at a time,
// in its place, with the original beside it.
import { computed, nextTick, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AskDialog from '@/Components/Settings/AskDialog.vue';
import SettingsShell, { type MenuRow } from '@/Components/Settings/SettingsShell.vue';
import TextImport from '@/Components/Settings/TextImport.vue';
import TextSample from '@/Components/Settings/TextSample.vue';
import TextTabs from '@/Components/Settings/TextTabs.vue';
import { ask, choice, text, useWide, type Texts } from '@/Components/Settings/screens';

interface Line {
    key: string;
    namespace: string;
    customer: boolean;
    english: string;
    shipped: string | null;
    own: string | null;
    version: number;
    changed: string | null;
    missing: boolean;
    guarded: boolean;
    rich: boolean;
    count: number;
    seen: string | null;
    keep: string[];
}
interface Own {
    id: string;
    kind: string;
    name: string;
    where: string;
    text: string | null;
    shipped: string | null;
    before: string | null;
    changed: boolean;
    right: string;
    locked: boolean;
    href: string | null;
}
interface Name {
    code: string;
    own: string;
    name: string;
}
const props = defineProps<{
    copy: Texts;
    shell: Texts;
    can: Record<string, boolean>;
    menu: MenuRow[];
    language: Name;
    languages: Name[];
    show: 'shipped' | 'own';
    filter: {
        state: 'missing' | 'modified' | 'all';
        namespace: string | null;
        class: string | null;
        q: string | null;
    };
    namespaces: string[];
    table: {
        rows: Line[];
        next: string | null;
        counts: { missing: number; modified: number; all: number; found: number };
        reached: { gaps: number; times: number; below: number };
    } | null;
    operator: Own[] | null;
    orphans: { key: string; language: string; value: string; language_name: string }[];
}>();
const t = (path: string, vars: Record<string, string | number> = {}): string =>
    text(props.copy, path, vars);
const wide = useWide();
const may = computed(() => props.can['languages.manage'] === true && wide.value);
const number = (n: number): string => n.toLocaleString('en');

// ── where we are: every choice is in the address, so a page can be sent to a colleague ──
const q = ref(props.filter.q ?? '');
function go(change: Record<string, string | null>): void {
    const at: Record<string, string | null> = {
        language: props.language.code,
        show: props.show === 'own' ? 'own' : null,
        state: props.filter.state,
        namespace: props.filter.namespace,
        class: props.filter.class,
        q: q.value.trim() || null,
        ...change,
    };
    const query = Object.fromEntries(
        Object.entries(at).filter((e): e is [string, string] => e[1] !== null && e[1] !== ''),
    );
    router.get('/admin/settings/texts', query, {
        preserveState: 'errors',
        preserveScroll: 'after' in change ? true : 'errors',
        replace: 'q' in change,
    });
}
let timer: ReturnType<typeof setTimeout> | undefined;
function search(): void {
    clearTimeout(timer);
    timer = setTimeout(() => go({}), 350);
}
const exportUrl = computed(() => {
    const p = new URLSearchParams({ state: props.filter.state });
    if (props.filter.namespace) p.set('namespace', props.filter.namespace);
    if (props.filter.class) p.set('class', props.filter.class);
    if (props.filter.q) p.set('q', props.filter.q);
    return `/admin/settings/texts/${props.language.code}/export?${p.toString()}`;
});

// ── the one open row ──
const open = ref('');
const draft = ref('');
const problem = ref('');
const busy = ref(false);
const saved = ref<Record<string, Line>>({});
const note = ref('');
const row = (line: Line): Line => saved.value[line.key] ?? line;
const now = (line: Line): string => line.own ?? line.shipped ?? '';

async function edit(id: string, value: string): Promise<void> {
    open.value = id;
    draft.value = value;
    problem.value = note.value = '';
    await nextTick();
    document.querySelector<HTMLTextAreaElement>('[data-editor]')?.focus();
}
async function save(line: Line): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'PUT', `/admin/settings/texts/${props.language.code}/text`, {
        key: line.key,
        value: draft.value,
        version: row(line).version,
    });
    busy.value = false;
    problem.value = r.problem;
    if (r.json.row) saved.value[line.key] = r.json.row as Line;
    if (r.ok) {
        open.value = '';
        note.value = t('saved');
    }
}
async function reset(line: Line): Promise<void> {
    const r = await ask(props.shell, 'POST', `/admin/settings/texts/${props.language.code}/reset`, {
        key: line.key,
    });
    problem.value = r.problem;
    if (r.ok) {
        saved.value[line.key] = r.json.row as Line;
        note.value = t('table.reset_done');
        open.value = '';
    }
}
async function saveOwn(own: Own, value: string): Promise<void> {
    busy.value = true;
    const r = await ask(props.shell, 'PUT', `/admin/settings/texts/${props.language.code}/own`, {
        id: own.id,
        value,
    });
    busy.value = false;
    problem.value = r.problem;
    if (!r.ok) {
        open.value = own.id;
        return;
    }
    open.value = '';
    note.value = t('saved');
    router.reload({ only: ['operator'] });
}

const cleaning = ref(false);
async function clean(): Promise<void> {
    const r = await ask(props.shell, 'POST', '/admin/settings/texts/orphans/remove');
    cleaning.value = false;
    note.value = r.ok ? t('orphans.done') : '';
    problem.value = r.problem;
    router.reload({ only: ['orphans'] });
}
const importing = ref(false);
const english = computed(() => props.language.code === 'en');
</script>

<template>
    <SettingsShell
        :shell="shell"
        :menu="menu"
        active="languages"
        :title="t('table.heading', { language: language.own })"
        chip="languages.manage"
        :narrow-title="t('narrow_title')"
        :narrow-body="t('narrow_body')"
        full
    >
        <template v-if="show === 'shipped' && may" #actions>
            <a class="set-btn" :href="exportUrl" download data-testid="export">{{
                t('file.export')
            }}</a>
            <button type="button" class="set-btn" data-testid="import" @click="importing = true">
                {{ t('file.import') }}
            </button>
        </template>
        <TextTabs :copy="copy" active="texts" />

        <div class="tx-bar">
            <label
                >{{ t('table.language') }}
                <select
                    class="set-in"
                    :value="language.code"
                    data-testid="text-language"
                    @change="go({ language: ($event.target as HTMLSelectElement).value })"
                >
                    <option v-for="l in languages" :key="l.code" :value="l.code">
                        {{ l.own }}
                    </option>
                </select></label
            >
            <div class="seg" role="group">
                <button
                    type="button"
                    :aria-pressed="show === 'shipped'"
                    :class="{ on: show === 'shipped' }"
                    data-testid="show-shipped"
                    @click="go({ show: null })"
                >
                    {{ t('table.shipped_tab') }}
                </button>
                <button
                    type="button"
                    :aria-pressed="show === 'own'"
                    :class="{ on: show === 'own' }"
                    data-testid="show-own"
                    @click="go({ show: 'own' })"
                >
                    {{ t('table.own_tab') }}
                </button>
            </div>
        </div>

        <p v-if="can['languages.manage'] !== true" class="set-note">{{ t('read_only') }}</p>
        <p v-if="note" class="set-good" role="status" data-testid="text-note">{{ note }}</p>
        <p v-if="problem && !open" class="set-bad" role="alert">{{ problem }}</p>

        <!-- ── the product's texts ── -->
        <template v-if="table">
            <div class="tx-bar">
                <input
                    v-model="q"
                    type="search"
                    class="set-in tx-q"
                    :placeholder="t('table.search')"
                    :aria-label="t('table.search')"
                    data-testid="text-search"
                    @input="search"
                />
                <div class="seg" role="group">
                    <button
                        v-for="s in ['missing', 'modified', 'all'] as const"
                        :key="s"
                        type="button"
                        :aria-pressed="filter.state === s"
                        :class="{ on: filter.state === s }"
                        :data-testid="'state-' + s"
                        @click="go({ state: s })"
                    >
                        {{ t('table.' + s) }} {{ number(table.counts[s]) }}
                    </button>
                </div>
                <label
                    >{{ t('table.namespace') }}
                    <select
                        class="set-in"
                        :value="filter.namespace ?? ''"
                        data-testid="text-namespace"
                        @change="
                            go({ namespace: ($event.target as HTMLSelectElement).value || null })
                        "
                    >
                        <option value="">{{ t('table.every_namespace') }}</option>
                        <option v-for="n in namespaces" :key="n" :value="n">{{ n }}</option>
                    </select></label
                >
                <label
                    >{{ t('table.class') }}
                    <select
                        class="set-in"
                        :value="filter.class ?? ''"
                        data-testid="text-class"
                        @change="go({ class: ($event.target as HTMLSelectElement).value || null })"
                    >
                        <option value="">{{ t('table.every_class') }}</option>
                        <option value="customer">{{ t('table.class_customer') }}</option>
                        <option value="team">{{ t('table.class_team') }}</option>
                    </select></label
                >
            </div>
            <p class="set-muted">
                {{ filter.state === 'missing' ? t('table.order_missing') : t('table.order_all') }}
            </p>

            <div v-if="!table.rows.length" class="set-card pad" data-testid="text-empty">
                <template v-if="filter.q || filter.namespace || filter.class">{{
                    t('table.none_found')
                }}</template>
                <template v-else-if="filter.state === 'modified'">{{
                    t('table.none_modified', { language: language.own })
                }}</template>
                <template v-else-if="english">{{ t('table.none_english') }}</template>
                <template v-else
                    ><b>{{ t('table.none_missing_title') }}</b
                    ><br />{{ t('table.none_missing_body', { language: language.own }) }}</template
                >
            </div>
            <div v-else class="set-card" data-testid="text-table">
                <div
                    v-for="line in table.rows"
                    :key="line.key"
                    class="tx"
                    :data-testid="'text-' + line.key"
                >
                    <div class="tx-k">
                        <code>{{ line.key }}</code>
                        <span>
                            <span class="set-chip">{{ line.namespace }}</span>
                            <span v-if="line.customer" class="set-chip">{{
                                t('table.class_customer')
                            }}</span>
                        </span>
                        <span class="set-muted">
                            {{ choice(t('table.times'), line.count)
                            }}<template v-if="line.seen">
                                · {{ t('table.ago', { time: line.seen }) }}</template
                            >
                        </span>
                    </div>
                    <div class="tx-v" lang="en">
                        <span class="set-muted">{{ t('table.col_english') }}</span>
                        <p>{{ line.english }}</p>
                    </div>
                    <div class="tx-v">
                        <span class="set-muted">
                            {{ language.own }}
                            <span
                                v-if="row(line).own !== null"
                                class="set-chip warn"
                                data-testid="modified"
                                >{{ t('table.modified') }}</span
                            >
                        </span>
                        <template v-if="open === line.key">
                            <textarea
                                v-model="draft"
                                data-editor
                                class="set-in"
                                rows="3"
                                :lang="language.code"
                                :aria-label="t('table.edit_key', { key: line.key })"
                                :aria-invalid="problem !== ''"
                                data-testid="text-editor"
                                @keydown.esc="open = ''"
                                @keydown.ctrl.enter="save(line)"
                                @keydown.meta.enter="save(line)"
                            />
                            <p
                                v-if="problem"
                                class="set-bad"
                                role="alert"
                                data-testid="text-problem"
                            >
                                ! {{ problem }}
                            </p>
                            <TextSample
                                :title="t('table.sample')"
                                :value="draft"
                                :rich="line.rich"
                                :counted="line.english.includes('|')"
                                :language="language.code"
                            />
                            <p class="set-muted">
                                {{ line.rich ? t('table.rich') : t('table.plain') }}
                                <template v-if="line.keep.length">{{
                                    t('table.keep', { names: line.keep.join(', ') })
                                }}</template>
                                <template v-if="line.english.includes('|')">{{
                                    t('table.plural')
                                }}</template>
                                <template v-if="line.customer && !english">{{
                                    t('table.review')
                                }}</template>
                            </p>
                            <span class="set-acts">
                                <button
                                    type="button"
                                    class="set-btn sm p"
                                    :disabled="busy"
                                    data-testid="text-save"
                                    @click="save(line)"
                                >
                                    {{ busy ? t('saving') : t('save') }}
                                </button>
                                <button type="button" class="set-btn sm" @click="open = ''">
                                    {{ t('cancel') }}
                                </button>
                            </span>
                        </template>
                        <template v-else>
                            <p v-if="row(line).missing" class="tx-m">
                                <b>{{ t('table.missing') }}</b> {{ t('table.missing_note') }}
                            </p>
                            <p v-else :lang="language.code">{{ now(row(line)) }}</p>
                            <p
                                v-if="row(line).own !== null"
                                class="set-muted"
                                data-testid="shipped-original"
                            >
                                {{
                                    row(line).shipped !== null
                                        ? t('table.shipped_note', { text: row(line).shipped ?? '' })
                                        : t('table.not_shipped')
                                }}
                                <template v-if="row(line).changed"
                                    ><br />{{ row(line).changed }}</template
                                >
                            </p>
                            <p v-if="line.guarded" class="set-muted">🔒 {{ t('table.guarded') }}</p>
                            <span v-else-if="may" class="set-acts">
                                <button
                                    type="button"
                                    class="set-btn sm"
                                    :aria-label="t('table.edit_key', { key: line.key })"
                                    data-testid="text-edit"
                                    @click="edit(line.key, now(row(line)))"
                                >
                                    {{ t('table.edit') }}
                                </button>
                                <button
                                    v-if="row(line).own !== null"
                                    type="button"
                                    class="set-link"
                                    data-testid="text-reset"
                                    @click="reset(line)"
                                >
                                    {{ t('table.reset') }}
                                </button>
                            </span>
                        </template>
                    </div>
                </div>
            </div>
            <p
                v-if="table.next && filter.state === 'missing' && table.reached.below > 0"
                class="set-muted"
            >
                {{ t('table.below', { count: number(table.reached.below) }) }}
            </p>
            <button
                v-if="table.next"
                type="button"
                class="set-btn tx-more"
                data-testid="text-more"
                @click="go({ after: table.next })"
            >
                {{ t('table.more') }}
            </button>

            <div class="tx-notes">
                <div v-if="filter.state === 'missing' && table.counts.missing > 0" class="set-note">
                    <span
                        ><b>{{ t('table.why_title') }}</b
                        ><br />{{
                            choice(t('table.why_body'), table.reached.gaps, {
                                times: number(table.reached.times),
                            })
                        }}</span
                    >
                </div>
                <div class="set-note">
                    <span
                        ><b>{{ t('table.never_blank_title') }}</b
                        ><br />{{ t('table.never_blank_body') }}</span
                    >
                </div>
                <div class="set-note">
                    <span
                        ><b>{{ t('table.self_title') }}</b
                        ><br />{{ t('table.self_body') }}</span
                    >
                </div>
            </div>

            <section v-if="orphans.length" class="set-card pad orphans" data-testid="orphans">
                <h2>{{ choice(t('orphans.title'), orphans.length) }}</h2>
                <p>{{ t('orphans.body') }}</p>
                <ul>
                    <li v-for="o in orphans" :key="o.key + o.language">
                        <code>{{ o.key }}</code> <span class="set-chip">{{ o.language_name }}</span
                        ><br />{{ t('orphans.text', { text: o.value }) }}
                    </li>
                </ul>
                <button
                    v-if="may"
                    type="button"
                    class="set-btn"
                    data-testid="orphans-clean"
                    @click="cleaning = true"
                >
                    {{ choice(t('orphans.clean'), orphans.length) }}
                </button>
            </section>
        </template>

        <!-- ── the company's own texts ── -->
        <template v-if="operator">
            <div class="set-note">
                <span
                    ><b>{{ t('own.title') }}</b
                    ><br />{{ t('own.body') }}</span
                >
            </div>
            <div class="set-card" data-testid="own-table">
                <div
                    v-for="own in operator"
                    :key="own.id"
                    class="tx two"
                    :data-testid="'own-' + own.id"
                >
                    <div class="tx-k">
                        <b>{{ own.name }}</b>
                        <span class="set-muted">{{ own.where }}</span>
                        <span v-if="own.kind === 'rg'"
                            ><span class="set-chip bad">🔒 {{ t('own.regulated') }}</span></span
                        >
                    </div>
                    <div class="tx-v">
                        <template v-if="open === own.id">
                            <textarea
                                v-model="draft"
                                data-editor
                                class="set-in"
                                rows="4"
                                :lang="language.code"
                                :aria-label="t('table.edit_key', { key: own.name })"
                                :aria-invalid="problem !== ''"
                                data-testid="own-editor"
                                @keydown.esc="open = ''"
                            />
                            <p
                                v-if="problem"
                                class="set-bad"
                                role="alert"
                                data-testid="own-problem"
                            >
                                ! {{ problem }}
                            </p>
                            <TextSample
                                :title="t('table.sample')"
                                :value="draft"
                                :language="language.code"
                            />
                            <p class="set-muted">
                                <template v-if="own.kind === 'bot'">{{
                                    t('own.variables')
                                }}</template>
                                {{ t('own.propagates') }}
                            </p>
                            <span class="set-acts">
                                <button
                                    type="button"
                                    class="set-btn sm p"
                                    :disabled="busy"
                                    data-testid="own-save"
                                    @click="saveOwn(own, draft)"
                                >
                                    {{ busy ? t('saving') : t('save') }}
                                </button>
                                <button type="button" class="set-btn sm" @click="open = ''">
                                    {{ t('cancel') }}
                                </button>
                            </span>
                        </template>
                        <template v-else>
                            <p v-if="own.text === null" class="tx-m">
                                <b>{{ t('own.empty') }}</b>
                            </p>
                            <p v-else :lang="own.kind === 'sms' ? undefined : language.code">
                                {{ own.text }}
                                <span v-if="own.changed" class="set-chip warn">{{
                                    t('table.modified')
                                }}</span>
                            </p>
                            <p
                                v-if="own.changed && own.before && own.before !== own.text"
                                class="set-muted"
                            >
                                {{
                                    own.shipped
                                        ? t('table.shipped_note', { text: own.shipped })
                                        : t('own.before', { text: own.before })
                                }}
                                <button
                                    v-if="may && !own.locked"
                                    type="button"
                                    class="set-link"
                                    data-testid="own-back"
                                    @click="saveOwn(own, own.before)"
                                >
                                    {{ own.shipped ? t('table.reset') : t('own.put_back') }}
                                </button>
                            </p>
                            <a v-if="own.href && !own.locked" class="set-link" :href="own.href"
                                >{{ t('own.open_editor') }} ↗</a
                            >
                            <p v-else-if="own.locked" class="set-muted">
                                🔒
                                {{
                                    t(own.kind === 'rg' ? 'own.locked_rg' : 'own.locked', {
                                        right: own.right,
                                    })
                                }}
                            </p>
                            <button
                                v-else-if="may && !own.href"
                                type="button"
                                class="set-btn sm"
                                data-testid="own-edit"
                                @click="edit(own.id, own.text ?? '')"
                            >
                                {{ own.text === null ? t('own.write') : t('table.edit') }}
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </template>

        <TextImport
            v-if="importing"
            :copy="copy"
            :shell="shell"
            :language="language"
            @close="importing = false"
        />
        <AskDialog
            v-if="cleaning"
            :title="t('orphans.sure')"
            :yes="choice(t('orphans.clean'), orphans.length)"
            :no="t('cancel')"
            danger
            @no="cleaning = false"
            @yes="clean"
        />
    </SettingsShell>
</template>

<style scoped>
.tx-bar {
    display: flex;
    gap: 12px;
    align-items: end;
    flex-wrap: wrap;
}
.tx-bar label {
    display: grid;
    gap: 3px;
    font-size: 11.5px;
    color: var(--ds-text-muted);
}
.tx-q {
    flex: 1;
    min-width: 220px;
    max-width: 360px;
}
.seg button {
    padding: 0 12px;
    min-height: 34px;
    border: 0;
    border-inline-start: 1px solid var(--ds-border);
    background: var(--ds-panel-bg);
    color: var(--ds-text-secondary);
    font: inherit;
    font-size: 12.5px;
    cursor: pointer;
}
.seg button:first-child {
    border-inline-start: 0;
}
.seg button.on {
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.tx {
    display: grid;
    grid-template-columns: minmax(180px, 1fr) minmax(0, 1.3fr) minmax(0, 1.5fr);
    gap: 16px;
    padding: 12px 16px;
    border-block-start: 1px solid var(--ds-border-soft);
}
.tx.two {
    grid-template-columns: minmax(180px, 1fr) minmax(0, 2.4fr);
}
.tx:first-child {
    border-block-start: 0;
}
.tx p {
    margin: 0;
    overflow-wrap: anywhere;
    white-space: pre-line;
}
.tx-k,
.tx-v {
    display: grid;
    gap: 5px;
    align-content: start;
    justify-items: start;
    min-width: 0;
}
.tx-v textarea {
    width: 100%;
}
.tx-m {
    color: var(--ds-warn-text);
}
.tx-more {
    justify-self: start;
    align-self: start;
}
.tx-notes {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
    gap: 12px;
}
.orphans {
    display: grid;
    gap: 8px;
    justify-items: start;
}
.orphans p,
.orphans ul {
    margin: 0;
}
.orphans ul {
    padding-inline-start: 18px;
    display: grid;
    gap: 6px;
}
@media (max-width: 1023px) {
    .tx,
    .tx.two {
        grid-template-columns: 1fr;
        gap: 8px;
    }
}
@media (max-width: 767px) {
    .seg button {
        min-height: 44px;
    }
}
</style>
