<script setup lang="ts">
// Doc 17 FR-08, section 8: the audit log. Newest first, a line for each day with its seal, and a
// row that opens to everything the entry holds. Nothing on this page can change an entry.
import { computed, onMounted, ref } from 'vue';
import ActorChip from '../../../Components/Audit/ActorChip.vue';
import AuditDialog from '../../../Components/Audit/AuditDialog.vue';
import AuditShell from '../../../Components/Audit/AuditShell.vue';
import AuditTime from '../../../Components/Audit/AuditTime.vue';
import EntryDetails from '../../../Components/Audit/EntryDetails.vue';
import FilterBar, { type Module } from '../../../Components/Audit/FilterBar.vue';
import SealBadge from '../../../Components/Audit/SealBadge.vue';
import TracePanel from '../../../Components/Audit/TracePanel.vue';
import VisibilityShield from '../../../Components/Audit/VisibilityShield.vue';
import {
    copy,
    door,
    fieldErrors,
    number,
    objectName,
    query,
    type DayState,
    type Entry,
    type Filters,
    type PageProps,
} from '../../../Components/Audit/audit';
import { day as dayName, utc } from '../../../Components/Audit/auditTime';
import { auditTabs } from '../../../Components/Audit/tabs';

const props = defineProps<
    PageProps & {
        filters: Filters;
        investigation: { id: string; name: string } | null;
        modules: Module[];
        objectTypes: Record<string, string>;
    }
>();
const l = copy(props.t, 'log');
const c = copy(props.t, 'common');
const i = copy(props.t, 'investigations');
const kind = (type: string): string => props.objectTypes[type] ?? type;

const filters = ref<Filters>({ ...props.filters });
const entries = ref<Entry[]>([]);
const days = ref<Record<string, DayState>>({});
const next = ref<string | null>(null);
const total = ref('');
const state = ref<'loading' | 'ready' | 'more' | 'error' | 'denied'>('loading');
const said = ref('');
const open = ref<Set<string>>(new Set());
const trace = ref<string | null>(null);
let asked = 0;

const filtered = computed(() => Object.keys(filters.value).length > 0);
/** The entries under their UTC day: the day is what a seal covers. */
const groups = computed(() => {
    const list: { day: string; seal: DayState | undefined; entries: Entry[] }[] = [];
    for (const entry of entries.value) {
        const at = entry.at.slice(0, 10);
        if (list.at(-1)?.day !== at) list.push({ day: at, seal: days.value[at], entries: [] });
        list.at(-1)!.entries.push(entry);
    }
    return list;
});

async function load(more = false): Promise<void> {
    const ask = ++asked;
    state.value = more ? 'more' : 'loading';
    const q = query(filters.value, more && next.value !== null ? { cursor: next.value } : {});
    if (!more) {
        total.value = '';
        void count(ask);
    }
    const answer = await door('GET', '/admin/audit/entries?' + q);
    if (ask !== asked) return; // the filters moved on meanwhile
    if (!answer.ok) {
        state.value = answer.status === 403 ? 'denied' : 'error';
        if (answer.status === 403) entries.value = [];
        said.value = Object.values(fieldErrors(answer))[0] ?? '';
        return;
    }
    const page = answer.json as unknown as {
        entries: Entry[];
        next: string | null;
        days: Record<string, DayState>;
    };
    entries.value = more ? [...entries.value, ...page.entries] : page.entries;
    days.value = more ? { ...days.value, ...page.days } : page.days;
    next.value = page.next;
    said.value = more ? l('loaded', { count: page.entries.length }) : '';
    state.value = 'ready';
}
async function count(ask: number): Promise<void> {
    const answer = await door('GET', '/admin/audit/entries/count?' + query(filters.value));
    if (ask !== asked || !answer.ok) return;
    const n = Number(answer.json.count);
    total.value = answer.json.capped ? l('count_capped', { count: number(n) }) : many(n);
}
const many = (n: number): string => (n === 1 ? l('count_one') : l('count', { count: number(n) }));
function change(value: Filters): void {
    filters.value = value;
    open.value = new Set();
    const q = query(value);
    window.history.replaceState(window.history.state, '', '/admin/audit/log' + (q ? '?' + q : ''));
    void load();
}
function toggle(id: string): void {
    const now = new Set(open.value);
    if (!now.delete(id)) now.add(id);
    open.value = now;
    said.value = now.has(id) ? l('expanded') : '';
}
onMounted(() => load());

function changeLine(entry: Entry): string {
    const first = entry.changes[0];
    if (!first) return '';
    const value = (v: string | null): string => (v === null || v === '' ? c('empty_value') : v);
    const short = (v: string): string => (v.length > 40 ? v.slice(0, 39) + '…' : v);
    const was = first.had_old ? short(value(first.old)) + ' → ' : '';
    const line =
        first.kept === null
            ? `${first.field}: ${was}${first.has_new ? short(value(first.new)) : c('not_recorded')}`
            : `${first.field}: ${[first.old && '− ' + short(first.old), first.new && '+ ' + short(first.new)].filter(Boolean).join(' ')}`;
    return entry.changes.length === 1
        ? line
        : l('changes_more', { first: line, count: entry.changes.length - 1 });
}

// ── save as an investigation (FR-09) ──
const saving = ref(false);
const name = ref('');
const shared = ref(false);
const errors = ref<Record<string, string>>({});
const notice = ref('');
async function save(): Promise<void> {
    const answer = await door('POST', '/admin/audit/investigations', {
        name: name.value,
        filters: filters.value,
        shared: shared.value,
    });
    errors.value = answer.ok ? {} : { name: c('error'), ...fieldErrors(answer) };
    if (!answer.ok) return;
    notice.value = i('saved', { name: name.value });
    saving.value = false;
    name.value = '';
}
const exportLink = computed(
    () => '/admin/audit/exports?' + query(filters.value, { source: 'filters' }),
);
</script>

<template>
    <AuditShell
        :t="t"
        :tabs="auditTabs(t, can)"
        active="log"
        :title="
            investigation ? l('opened', { name: investigation.name }) : copy(t, 'shell')('tab_log')
        "
        :sub="l('sub')"
        :breaks="breaks"
    >
        <template #actions>
            <button
                type="button"
                class="bo-btn"
                :disabled="!filtered"
                data-testid="save-investigation"
                @click="saving = true"
            >
                {{ l('save') }}
            </button>
            <a
                v-if="can['audit.export']"
                class="bo-btn"
                :href="exportLink"
                data-testid="export-entries"
                >{{ l('export') }}</a
            >
        </template>

        <p v-if="notice" role="status" class="bo-readnote" data-testid="saved-notice">
            {{ notice }}
        </p>

        <FilterBar
            :model-value="filters"
            :t="t"
            :modules="modules"
            :object-types="objectTypes"
            :today="today"
            @update:model-value="change"
        />

        <p class="sr-only" role="status" aria-live="polite">{{ said }}</p>
        <div class="au-card" :aria-busy="state === 'loading'">
            <p class="au-pad au-muted" role="status" data-testid="entry-count">
                {{ state === 'loading' ? c('loading') : total }}
            </p>
            <div v-if="state === 'loading'" class="au-pad" aria-hidden="true">
                <span v-for="n in 6" :key="n" class="bo-sk au-gap"></span>
            </div>
            <p
                v-else-if="state === 'denied'"
                class="bo-empty"
                role="alert"
                data-testid="audit-denied"
            >
                <b>{{ c('denied') }}</b>
            </p>
            <div
                v-else-if="state === 'error'"
                class="bo-empty"
                role="alert"
                data-testid="audit-error"
            >
                <b>{{ said || c('error') }}</b>
                <button type="button" class="bo-btn" @click="load()">{{ c('retry') }}</button>
            </div>
            <div v-else-if="entries.length === 0" class="bo-empty" data-testid="audit-empty">
                <b>{{ filtered ? l('no_match') : l('empty') }}</b>
                <span>{{ filtered ? l('no_match_hint') : l('empty_hint') }}</span>
            </div>
            <div v-else class="au-scroll">
                <table class="au-table" data-testid="audit-table">
                    <caption class="sr-only">
                        {{
                            l('table')
                        }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">
                                <span class="sr-only">{{ l('details') }}</span>
                            </th>
                            <th scope="col">{{ l('time') }}</th>
                            <th scope="col">{{ l('actor') }}</th>
                            <th scope="col">{{ l('what') }}</th>
                            <th scope="col">{{ l('where') }}</th>
                            <th scope="col">{{ l('change') }}</th>
                        </tr>
                    </thead>
                    <tbody v-for="group in groups" :key="group.day">
                        <tr class="day" :data-day="group.day">
                            <th colspan="6" scope="rowgroup">
                                <span>
                                    {{ dayName(group.day) }} (UTC)
                                    <template v-if="group.seal">
                                        <SealBadge :state="group.seal.state" :t="t" />
                                        <span class="au-muted au-plain">
                                            <template v-if="group.seal.state === 'mismatch'">{{
                                                l('day_break', {
                                                    position: group.seal.position ?? '?',
                                                })
                                            }}</template>
                                            <template v-else-if="group.seal.state === 'pending'">{{
                                                l('day_pending')
                                            }}</template>
                                            <template v-else>
                                                {{
                                                    group.seal.retroactive
                                                        ? l('day_adopted')
                                                        : l('day_sealed', {
                                                              time: c('utc', {
                                                                  time: utc(
                                                                      group.seal.sealed_at ?? '',
                                                                  ),
                                                              }),
                                                              entries: many(
                                                                  group.seal.entries ?? 0,
                                                              ),
                                                          })
                                                }}<template v-if="group.seal.removed > 0">
                                                    ·
                                                    {{
                                                        l('day_removed', {
                                                            count: number(group.seal.removed),
                                                        })
                                                    }}</template
                                                >
                                            </template>
                                        </span>
                                    </template>
                                </span>
                            </th>
                        </tr>
                        <template v-for="entry in group.entries" :key="entry.id">
                            <tr
                                class="entry"
                                :class="{ open: open.has(entry.id) }"
                                :data-entry="entry.action"
                            >
                                <td>
                                    <button
                                        type="button"
                                        class="au-toggle"
                                        :aria-expanded="open.has(entry.id)"
                                        :aria-label="
                                            (open.has(entry.id) ? l('collapse') : l('expand')) +
                                            ': ' +
                                            entry.phrase
                                        "
                                        @click="toggle(entry.id)"
                                    >
                                        <span aria-hidden="true">{{
                                            open.has(entry.id) ? '▾' : '▸'
                                        }}</span>
                                    </button>
                                </td>
                                <td>
                                    <AuditTime
                                        :at="entry.at"
                                        :timezone="timezone"
                                        :label="c('utc')"
                                    />
                                </td>
                                <td>
                                    <ActorChip :actor="entry.actor" :behalf="entry.behalf" :t="t" />
                                </td>
                                <td>
                                    {{ entry.phrase }}
                                    <VisibilityShield v-if="entry.high" :t="t" />
                                </td>
                                <td>
                                    <span class="au-muted">{{ kind(entry.object.type) }}</span
                                    >{{ ' ' }}
                                    <a v-if="entry.object.href" :href="entry.object.href">{{
                                        objectName(entry.object) || c('open_object')
                                    }}</a
                                    ><template v-else>{{
                                        entry.object.name ?? entry.object.label ?? ''
                                    }}</template>
                                </td>
                                <td>{{ changeLine(entry) || entry.reason }}</td>
                            </tr>
                            <tr v-if="open.has(entry.id)" class="open">
                                <td></td>
                                <td colspan="5">
                                    <EntryDetails
                                        :entry="entry"
                                        :t="t"
                                        traceable
                                        @trace="trace = $event"
                                    />
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <p v-if="next !== null && (state === 'ready' || state === 'more')" class="au-pad">
                <button
                    type="button"
                    class="bo-btn"
                    :disabled="state === 'more'"
                    data-testid="load-more"
                    @click="load(true)"
                >
                    {{ state === 'more' ? c('loading') : c('more') }}
                </button>
            </p>
        </div>

        <TracePanel
            v-if="trace !== null"
            :url="'/admin/audit/traces/' + trace"
            :t="t"
            :timezone="timezone"
            @close="trace = null"
        />
        <AuditDialog
            v-if="saving"
            :title="i('save_title')"
            :close-label="c('cancel')"
            @close="saving = false"
        >
            <form class="au-form" @submit.prevent="save">
                <label class="au-field">
                    <span>{{ i('name') }}</span>
                    <input
                        v-model="name"
                        type="text"
                        required
                        minlength="2"
                        maxlength="120"
                        :placeholder="i('name_hint')"
                        :aria-invalid="errors.name !== undefined"
                        data-testid="investigation-name"
                    />
                    <span v-if="errors.name" class="au-error" role="alert">{{ errors.name }}</span>
                </label>
                <label class="au-check"
                    ><input v-model="shared" type="checkbox" data-testid="investigation-shared" />{{
                        i('share_label')
                    }}</label
                >
                <footer>
                    <button type="submit" class="bo-btn p" data-testid="investigation-save">
                        {{ c('save') }}
                    </button>
                </footer>
            </form>
        </AuditDialog>
    </AuditShell>
</template>
