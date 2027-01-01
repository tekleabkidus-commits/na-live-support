<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import DeltaChip from '../DeltaChip.vue';
import FormulaButton from '../FormulaButton.vue';
import { localeOf, say } from '../format';
import type { ChartCopy, Drill, Panel, Row } from '../types';
import FigureValue from './FigureValue.vue';
import SpendMark from './SpendMark.vue';
import SparkLine from './SparkLine.vue';
import { dimensionName, nameOf, written } from './words';

// B5-A06, B5-A11: the breakdown table, and the table every bar and ring can be read as. The columns can be sorted, every
// column says how it is counted, and the names stay in sight while the numbers move sideways.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    drill?: boolean;
    tv?: boolean;
    /** On a phone: one line per row with the leading number (B5-F17). */
    list?: boolean;
    /** A leaderboard: the place in front of the name, and the order said above it (EC-12). */
    ranked?: boolean;
    /** How many rows stand there before "Show all". */
    first?: number;
}>();
defineEmits<{ drill: [payload: Drill]; clock: [payload: { key: string }] }>();

const NAME = '#name';
const id = useId();
const heads = computed(() => props.panel.metrics ?? []);
const rows = computed(() => props.panel.rows ?? []);
const lead = ref(props.panel.sorted_by ?? heads.value[0]?.key ?? NAME);
const down = ref(true);
const all = ref(false);
watch(
    () => props.panel,
    (now, before) => {
        // The same table with fresh numbers keeps the order somebody chose.
        if (now.metrics?.some((head) => head.key === lead.value) || lead.value === NAME) return;
        if (now !== before) lead.value = now.sorted_by ?? now.metrics?.[0]?.key ?? NAME;
    },
);
function sort(key: string): void {
    if (lead.value === key) down.value = !down.value;
    else {
        lead.value = key;
        down.value = key !== NAME;
    }
}

const nameOfRow = (row: Row): string => row.group.map((one) => one.label).join(' · ');
const groupOf = (row: Row): Record<string, string | null> =>
    Object.fromEntries(row.group.map((one) => [one.dimension, one.id]));
const keyOf = (row: Row): string => row.group.map((one) => one.id ?? '—').join('|');

const collator = computed(() => new Intl.Collator(localeOf(props.copy.locale)));
const sorted = computed(() => {
    const byName = (a: Row, b: Row): number => collator.value.compare(nameOfRow(a), nameOfRow(b));
    // Untouched, the order is the server's: value, then name (EC-12).
    if (props.ranked || (lead.value === props.panel.sorted_by && down.value)) return rows.value;
    return [...rows.value].sort((a, b) => {
        if (lead.value === NAME) return down.value ? byName(b, a) : byName(a, b);
        const x = a.cells[lead.value]?.value ?? null;
        const y = b.cells[lead.value]?.value ?? null;
        if (x === null || y === null) return x === y ? byName(a, b) : x === null ? 1 : -1;
        return (down.value ? y - x : x - y) || byName(a, b);
    });
});
const limit = computed(() => props.first ?? 10);
const shown = computed(() => (all.value ? sorted.value : sorted.value.slice(0, limit.value)));
const leading = computed(
    () => heads.value.find((head) => head.key === lead.value) ?? heads.value[0],
);
const rest = computed(() => heads.value.filter((head) => head.key !== leading.value?.key));

const title = computed(() =>
    props.panel.by.map((one) => dimensionName(one, props.copy)).join(' · '),
);
const compared = computed(() => heads.value.some((head) => head.before));
const ariaSort = (key: string): 'ascending' | 'descending' | 'none' =>
    lead.value !== key ? 'none' : down.value ? 'descending' : 'ascending';
const initials = (row: Row): string =>
    (row.group[0]?.label ?? '')
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => [...word][0] ?? '')
        .join('')
        .toLocaleUpperCase();
const people = computed(() => props.panel.by[0] === 'agent');
const lined = computed(() => props.ranked && rows.value.some((row) => row.spark?.length));
const sparkOf = (row: Row): (number | null)[] => (row.spark ?? []).map((point) => point.value);
const total = computed(() => props.panel.count ?? rows.value.length);
const things = computed(() => dimensionName(props.panel.by[0], props.copy, true));
</script>

<template>
    <div class="data-table" :class="{ 'is-tv': tv }">
        <p v-if="ranked && heads[0]" class="rule">
            {{ say(copy.tie_rule, { metric: nameOf(heads[0], heads) }) }}
        </p>

        <template v-if="list && leading">
            <div v-if="heads.length > 1 && !ranked" class="sorter">
                <label :for="`${id}-sort`">{{ copy.sort_by }}</label>
                <select :id="`${id}-sort`" v-model="lead">
                    <option v-for="head in heads" :key="head.key" :value="head.key">
                        {{ nameOf(head, heads) }}
                    </option>
                </select>
                <button
                    type="button"
                    class="rc-button"
                    :aria-label="down ? copy.sort_down : copy.sort_up"
                    @click="down = !down"
                >
                    <span aria-hidden="true">{{ down ? '▼' : '▲' }}</span>
                </button>
            </div>
            <ol class="lines">
                <li v-for="(row, place) in shown" :key="keyOf(row)">
                    <span v-if="ranked" class="rank rc-num">{{ place + 1 }}</span>
                    <span v-if="people" class="face" aria-hidden="true">{{ initials(row) }}</span>
                    <span class="who">
                        <span :class="{ 'is-none': row.group[0]?.id === null }"
                            >{{ nameOfRow(row) }}
                            <span v-if="row.group.some((one) => one.deleted)" class="rc-chip">{{
                                copy.deleted
                            }}</span></span
                        >
                        <small v-if="rest.length"
                            ><template v-for="(head, at) in rest.slice(0, 2)" :key="head.key"
                                ><template v-if="at"> · </template>{{ nameOf(head, heads) }}
                                {{ written(head, row.cells[head.key]?.value, copy) }}</template
                            ></small
                        >
                    </span>
                    <SparkLine v-if="lined" :values="sparkOf(row)" :width="44" />
                    <span class="rc-num big">
                        <FigureValue
                            :head="leading"
                            :cell="row.cells[leading.key]"
                            :copy="copy"
                            :drill="drill"
                            :group="groupOf(row)"
                            :of="nameOfRow(row)"
                            @drill="$emit('drill', $event)"
                        />
                        <DeltaChip :delta="row.cells[leading.key]?.delta" :copy="copy" plain />
                    </span>
                </li>
            </ol>
        </template>

        <div v-else class="scroll" tabindex="0" role="region" :aria-label="title">
            <table>
                <thead>
                    <tr>
                        <th v-if="ranked" scope="col" class="rank">
                            <span aria-hidden="true">#</span
                            ><span class="sr-only">{{ copy.rank }}</span>
                        </th>
                        <th
                            scope="col"
                            class="first"
                            :aria-sort="ranked ? undefined : ariaSort(NAME)"
                        >
                            <span v-if="ranked || tv">{{ title }}</span>
                            <button v-else type="button" class="sort" @click="sort(NAME)">
                                {{ title
                                }}<span v-if="lead === NAME" class="arrow" aria-hidden="true">{{
                                    down ? '▼' : '▲'
                                }}</span>
                            </button>
                        </th>
                        <th
                            v-for="head in heads"
                            :key="head.key"
                            scope="col"
                            :aria-sort="ranked ? undefined : ariaSort(head.key)"
                        >
                            <span class="column">
                                <SpendMark
                                    v-if="head.spend && head.unit === 'money'"
                                    :copy="copy"
                                />
                                <FormulaButton
                                    v-if="!tv"
                                    :formula="head.formula"
                                    :copy="copy"
                                    @clock="$emit('clock', $event)"
                                />
                                <span v-if="ranked || tv">{{ nameOf(head, heads) }}</span>
                                <button v-else type="button" class="sort" @click="sort(head.key)">
                                    {{ nameOf(head, heads)
                                    }}<span
                                        v-if="lead === head.key"
                                        class="arrow"
                                        aria-hidden="true"
                                        >{{ down ? '▼' : '▲' }}</span
                                    >
                                </button>
                            </span>
                        </th>
                        <th v-if="lined" scope="col" class="trend">{{ copy.trend }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, place) in shown" :key="keyOf(row)">
                        <td v-if="ranked" class="rank rc-num">{{ place + 1 }}</td>
                        <th scope="row" class="first">
                            <span class="named">
                                <span v-if="people" class="face" aria-hidden="true">{{
                                    initials(row)
                                }}</span>
                                <span :class="{ 'is-none': row.group[0]?.id === null }">{{
                                    nameOfRow(row)
                                }}</span>
                                <span v-if="row.group.some((one) => one.deleted)" class="rc-chip">{{
                                    copy.deleted
                                }}</span>
                            </span>
                        </th>
                        <td v-for="head in heads" :key="head.key" class="rc-num">
                            <FigureValue
                                :head="head"
                                :cell="row.cells[head.key]"
                                :copy="copy"
                                :drill="drill"
                                :group="groupOf(row)"
                                :of="nameOfRow(row)"
                                @drill="$emit('drill', $event)"
                            />
                            <span v-if="compared && row.cells[head.key]?.delta" class="under">
                                <DeltaChip :delta="row.cells[head.key]?.delta" :copy="copy" plain />
                            </span>
                        </td>
                        <td v-if="lined" class="trend" aria-hidden="true">
                            <SparkLine
                                :values="sparkOf(row)"
                                :width="tv ? 120 : 64"
                                :height="tv ? 30 : 16"
                            />
                        </td>
                    </tr>
                </tbody>
                <tfoot v-if="!ranked && rows.length > 1 && heads.some((head) => head.total)">
                    <tr>
                        <th scope="row" class="first">{{ copy.total }}</th>
                        <td v-for="head in heads" :key="head.key" class="rc-num">
                            <FigureValue
                                :head="head"
                                :cell="head.total"
                                :copy="copy"
                                :drill="drill"
                                @drill="$emit('drill', $event)"
                            />
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div v-if="sorted.length > limit || (panel.more ?? 0) > 0" class="foot">
            <span>{{ say(copy.showing_rows, { shown: shown.length, all: total }) }}</span>
            <button
                v-if="sorted.length > limit && !tv"
                type="button"
                class="more"
                :aria-expanded="all"
                @click="all = !all"
            >
                {{
                    all ? copy.show_less : `${say(copy.show_all, { all: sorted.length })} ${things}`
                }}
            </button>
            <span v-if="(panel.more ?? 0) > 0 && all">{{
                say(copy.rows_cut, { shown: rows.length, all: total })
            }}</span>
        </div>
    </div>
</template>

<style scoped>
.data-table {
    min-width: 0;
    font-size: 12px;
}
.rule {
    margin: 0 0 8px;
    font-size: 11px;
    color: var(--ds-text-muted);
}
.scroll {
    position: relative; /* the hidden words of the table stay inside it */
    overflow-x: auto;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
}
.scroll:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 1px;
}
table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
}
th,
td {
    padding: 9px 10px;
    text-align: end;
    vertical-align: middle;
    white-space: nowrap;
    background: var(--ds-panel-bg);
    border-bottom: 1px solid var(--ds-border-soft);
}
/* room for the arrow of the order, which stands behind the heading */
th:last-child,
td:last-child {
    padding-inline-end: 14px;
}
tbody:last-child tr:last-child > *,
tfoot tr:last-child > * {
    border-bottom: 0;
}
thead th {
    padding-block: 7px;
    background: var(--ds-panel-soft);
    border-bottom-color: var(--ds-border);
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: 0.03em;
    color: var(--ds-text-label);
}
/* a narrow widget breaks its headings before it pushes a column out of sight */
thead th:not(.first) {
    min-width: 76px;
    white-space: normal;
}
thead th:lang(en) {
    text-transform: uppercase;
}
.first {
    position: sticky;
    inset-inline-start: 0;
    z-index: 1;
    text-align: start;
    min-width: 120px;
    max-width: 260px;
    white-space: normal;
    padding-inline-start: 12px;
}
tbody .first {
    font-weight: 600;
    color: var(--ds-text-primary);
    overflow-wrap: anywhere;
}
.scroll .first {
    box-shadow: 1px 0 0 var(--ds-border-soft);
}
tbody tr:hover > * {
    background: var(--ds-row-hover);
}
tfoot th,
tfoot td {
    background: var(--ds-panel-soft);
    border-top: 1px solid var(--ds-border);
    font-weight: 600;
    color: var(--ds-text-secondary);
}
.column {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.sort {
    position: relative;
    padding: 0;
    border: 0;
    border-radius: 3px;
    background: none;
    color: inherit;
    font: inherit;
    letter-spacing: inherit;
    text-transform: inherit;
    text-align: inherit;
    cursor: pointer;
}
.sort::after {
    content: '';
    position: absolute;
    inset: -7px -2px;
}
@media (pointer: coarse) {
    .sort::after {
        inset: calc(50% - max(50%, 22px));
    }
}
.sort:hover {
    color: var(--ds-text-primary);
}
.sort:focus-visible,
.more:focus-visible,
select:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
/* It hangs in the margin of its column: no heading grows, breaks or moves when the order changes. */
.arrow {
    position: absolute;
    inset-block-end: 0;
    inset-inline-start: 100%;
    margin-inline-start: 1px;
    font-size: 8px;
}
.trend {
    width: 84px;
}
.under {
    display: block;
    min-height: 14px;
    line-height: 1.2;
}
.rank {
    width: 34px;
    color: var(--ds-text-muted);
    text-align: center;
}
.named {
    display: flex;
    align-items: center;
    gap: 3px 8px;
}
.face {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--ds-inset-bg);
    color: var(--ds-text-secondary);
    font-size: 9.5px;
    font-weight: 600;
}
.is-none {
    font-style: italic;
    font-weight: 400;
    color: var(--ds-text-muted);
}
.foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 14px;
    margin-top: 8px;
    font-size: 11px;
    color: var(--ds-text-muted);
}
.more {
    min-height: 24px;
    padding: 0;
    border: 0;
    background: none;
    color: var(--ds-text-primary);
    font: inherit;
    font-weight: 600;
    cursor: pointer;
}
.more:hover {
    text-decoration: underline;
}

.lines {
    margin: 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid var(--ds-border-soft);
}
.lines li {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 48px;
    padding: 6px 0;
    border-bottom: 1px solid var(--ds-border-soft);
}
.lines .rank {
    width: 18px;
}
.who {
    flex: 1;
    min-width: 0;
    display: grid;
    gap: 1px;
    font-weight: 600;
    color: var(--ds-text-primary);
    overflow-wrap: anywhere;
}
.who small {
    font-size: 11px;
    font-weight: 400;
    color: var(--ds-text-muted);
}
.big {
    display: grid;
    justify-items: end;
    font-size: 12.5px;
}
.big :deep(.rc-open) {
    min-height: 32px;
    min-width: 40px;
    text-align: end;
}
.sorter {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 11px;
    color: var(--ds-text-muted);
}
select {
    flex: 1;
    min-width: 0;
    min-height: 44px;
    padding: 0 8px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 7px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
}
.is-tv {
    font-size: 28px;
}
.is-tv .rc-chip {
    font-size: 24px;
}
.is-tv .foot,
.is-tv .rule {
    font-size: 24px;
}
.is-tv thead th {
    font-size: 24px;
}
.is-tv .face {
    width: 42px;
    height: 42px;
    font-size: 24px;
}
</style>
