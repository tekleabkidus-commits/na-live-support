<script setup lang="ts">
// F02, F03, F09, F17: the one filter bar of every report. Range and comparison first, then the chosen filters as chips
// with the value and the kind of thing it is, then what can be added. A family's own filters stand only on its own page.
// On a phone the bar is one line that says what is set and opens a sheet; nothing is missing there.
import { computed, ref, useId } from 'vue';
import type { Grain, Range } from '../types';
import type { Say } from '../shell/words';
import type { Ask, Chosen, Compare } from '../shell/ask';
import PopBox from '../shell/PopBox.vue';
import { useDialog } from '../shell/useDialog';
import RangeChoice from './RangeChoice.vue';
import ValueChoice from './ValueChoice.vue';

const props = defineProps<{
    ask: Ask;
    chosen: Chosen[];
    dimensions: string[];
    family: string;
    presets: string[];
    grain: Grain;
    /** The range in words for a custom one: "1–31 Jul 2026". */
    rangeText: string;
    kept: 'saved' | 'saving' | 'failed' | 'none';
    /** null = no number on this page has two clocks (F07). */
    clock: 'business' | 'calendar' | null;
    say: Say;
}>();
const emit = defineEmits<{
    range: [range: Range];
    compare: [compare: Compare];
    values: [dimension: string, values: Chosen[]];
    clock: [clock: 'business' | 'calendar'];
    reset: [];
}>();

const COMPARES: Compare[] = ['previous', 'year', 'none'];
const CLOCKS = ['business', 'calendar'] as const;
const id = useId();
const openOne = ref<string | null>(null); // which layer of the bar is open
const row = ref<string | null>(null); // which row of the sheet is open
const sheet = ref(false);
const sheetBox = ref<HTMLElement | null>(null);
useDialog(sheet, sheetBox, () => (sheet.value = false));

const nameOf = (dimension: string): string =>
    props.say(`filter.dim_family.${props.family}.${dimension}`) ||
    props.say('filter.dim.' + dimension);

const byDimension = computed(() => {
    const out = new Map<string, Chosen[]>();
    for (const dimension of props.dimensions) {
        const values = props.chosen.filter((one) => one.dimension === dimension);
        if (values.length > 0) out.set(dimension, values);
    }
    // A link may carry a filter this page has no button for: it holds all the same, so it is shown.
    for (const one of props.chosen) {
        if (!out.has(one.dimension)) {
            out.set(
                one.dimension,
                props.chosen.filter((other) => other.dimension === one.dimension),
            );
        }
    }
    return out;
});
const free = computed(() => props.dimensions.filter((one) => !byDimension.value.has(one)));

const names = (values: Chosen[]): string =>
    values.length <= 3
        ? values.map((one) => one.label).join(', ')
        : `${values
              .slice(0, 2)
              .map((one) => one.label)
              .join(', ')} +${values.length - 2}`;

const rangeLabel = computed(() =>
    props.ask.preset === 'custom' ? props.rangeText : props.say('range.' + props.ask.preset),
);
const sheetWords = computed(() =>
    [rangeLabel.value, ...[...byDimension.value.values()].map(names)].join(' · '),
);
const countLabel = computed(() => {
    const count = byDimension.value.size;
    if (count === 0) return props.say('filter.bar');
    return count === 1 ? props.say('filter.count_one') : props.say('filter.count', { count });
});
const keptLabel = computed(() =>
    props.kept === 'none'
        ? ''
        : props.say(
              { saved: 'filter.saved', saving: 'filter.saving', failed: 'filter.not_saved' }[
                  props.kept
              ],
          ),
);

function pickRange(range: Range): void {
    openOne.value = null;
    row.value = null;
    emit('range', range);
}
function pickCompare(compare: Compare): void {
    openOne.value = null;
    row.value = null;
    emit('compare', compare);
}
function pickValues(dimension: string, values: Chosen[]): void {
    openOne.value = null;
    row.value = null;
    emit('values', dimension, values);
}
</script>

<template>
    <section class="rp-bar" :aria-label="say('filter.bar')" data-testid="filter-bar">
        <!-- one line, below 768 px -->
        <button
            type="button"
            class="rp-bar-phone"
            :aria-expanded="sheet"
            :aria-label="say('filter.open') + ': ' + sheetWords"
            data-testid="filter-sheet-open"
            @click="sheet = true"
        >
            <b>{{ countLabel }}</b>
            <span>{{ sheetWords }}</span>
            <i aria-hidden="true">▾</i>
        </button>

        <div class="rp-bar-wide">
            <PopBox
                :open="openOne === 'range'"
                :label="say('range.label')"
                :width="430"
                @update:open="(is) => (openOne = is ? 'range' : null)"
            >
                <template #button="{ open, toggle }">
                    <button
                        type="button"
                        class="rp-chip main"
                        :aria-expanded="open"
                        :aria-label="say('range.label') + ': ' + rangeLabel"
                        data-testid="filter-range"
                        @click="toggle"
                    >
                        {{ rangeLabel }} <i aria-hidden="true">▾</i>
                    </button>
                </template>
                <RangeChoice
                    :range="ask"
                    :presets="presets"
                    :grain="grain"
                    :say="say"
                    @choose="pickRange"
                />
            </PopBox>
            <PopBox
                :open="openOne === 'compare'"
                :label="say('compare.label')"
                :width="250"
                @update:open="(is) => (openOne = is ? 'compare' : null)"
            >
                <template #button="{ open, toggle }">
                    <button
                        type="button"
                        class="rp-chip"
                        :aria-expanded="open"
                        :aria-label="say('compare.label') + ': ' + say('compare.' + ask.compare)"
                        data-testid="filter-compare"
                        @click="toggle"
                    >
                        {{ say('compare.vs_' + ask.compare) }} <i aria-hidden="true">▾</i>
                    </button>
                </template>
                <div class="rp-opts" role="group" :aria-label="say('compare.label')">
                    <button
                        v-for="one in COMPARES"
                        :key="one"
                        type="button"
                        class="rp-opt"
                        :class="{ on: ask.compare === one }"
                        :aria-pressed="ask.compare === one"
                        :data-testid="'compare-' + one"
                        @click="pickCompare(one)"
                    >
                        {{ say('compare.' + one) }}
                    </button>
                </div>
            </PopBox>
            <span
                v-if="byDimension.size || free.length"
                class="rp-bar-line"
                aria-hidden="true"
            ></span>

            <PopBox
                v-for="[dimension, values] in byDimension"
                :key="dimension"
                :open="openOne === dimension"
                :label="nameOf(dimension)"
                @update:open="(is) => (openOne = is ? dimension : null)"
            >
                <template #button="{ open, toggle }">
                    <span
                        class="rp-chip set"
                        :class="{ gone: values.some((one) => one.deleted) }"
                        :data-testid="'chip-' + dimension"
                    >
                        <button
                            type="button"
                            class="rp-chip-b"
                            :aria-expanded="open"
                            :aria-label="
                                say('filter.change', { name: nameOf(dimension) }) +
                                ': ' +
                                names(values)
                            "
                            @click="toggle"
                        >
                            <span v-if="values.some((one) => one.deleted)" aria-hidden="true"
                                >◷</span
                            >
                            <b>{{ names(values) }}</b>
                            <span>· {{ nameOf(dimension) }}</span>
                            <em v-if="values.some((one) => one.deleted)">{{
                                say('filter.gone')
                            }}</em>
                        </button>
                        <button
                            type="button"
                            class="rp-chip-x"
                            :aria-label="say('filter.remove', { name: nameOf(dimension) })"
                            :data-testid="'chip-remove-' + dimension"
                            @click="emit('values', dimension, [])"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                    </span>
                </template>
                <ValueChoice
                    :dimension="dimension"
                    :name="nameOf(dimension)"
                    :chosen="values"
                    :say="say"
                    @apply="(next) => pickValues(dimension, next)"
                />
            </PopBox>
            <PopBox
                v-for="dimension in free"
                :key="dimension"
                :open="openOne === dimension"
                :label="nameOf(dimension)"
                @update:open="(is) => (openOne = is ? dimension : null)"
            >
                <template #button="{ open, toggle }">
                    <button
                        type="button"
                        class="rp-chip add"
                        :aria-expanded="open"
                        :aria-label="say('filter.add', { name: nameOf(dimension) })"
                        :data-testid="'filter-add-' + dimension"
                        @click="toggle"
                    >
                        + {{ nameOf(dimension) }}
                    </button>
                </template>
                <ValueChoice
                    :dimension="dimension"
                    :name="nameOf(dimension)"
                    :chosen="[]"
                    :say="say"
                    @apply="(next) => pickValues(dimension, next)"
                />
            </PopBox>

            <div class="rp-bar-end">
                <div v-if="clock" class="rp-seg" role="group" :aria-label="say('clock.label')">
                    <button
                        v-for="one in CLOCKS"
                        :key="one"
                        type="button"
                        :class="{ on: clock === one }"
                        :aria-pressed="clock === one"
                        :data-testid="'clock-' + one"
                        @click="emit('clock', one)"
                    >
                        {{ say('clock.' + one) }}
                    </button>
                </div>
                <span class="rp-kept" role="status" data-testid="filters-kept">{{
                    keptLabel
                }}</span>
                <button
                    type="button"
                    class="rp-link plain"
                    data-testid="filters-reset"
                    @click="emit('reset')"
                >
                    {{ say('filter.reset') }}
                </button>
            </div>
        </div>

        <Teleport to="body">
            <div v-if="sheet" class="rp-veil sheet" @click.self="sheet = false">
                <div
                    ref="sheetBox"
                    class="rp-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-labelledby="id + 'sheet'"
                    tabindex="-1"
                    data-testid="filter-sheet"
                >
                    <div class="rp-sheet-h">
                        <h2 :id="id + 'sheet'">{{ say('filter.bar') }}</h2>
                        <button type="button" class="rp-btn" @click="emit('reset')">
                            {{ say('filter.reset') }}
                        </button>
                        <button
                            type="button"
                            class="rp-x"
                            :aria-label="say('shell.close')"
                            @click="sheet = false"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                    </div>
                    <div class="rp-sheet-l">
                        <div class="rp-sheet-r">
                            <button
                                type="button"
                                :aria-expanded="row === 'range'"
                                @click="row = row === 'range' ? null : 'range'"
                            >
                                <span>{{ say('range.label') }}</span>
                                <b>{{ rangeLabel }} <i aria-hidden="true">›</i></b>
                            </button>
                            <RangeChoice
                                v-if="row === 'range'"
                                :range="ask"
                                :presets="presets"
                                :grain="grain"
                                :say="say"
                                @choose="pickRange"
                            />
                        </div>
                        <div class="rp-sheet-r">
                            <button
                                type="button"
                                :aria-expanded="row === 'compare'"
                                @click="row = row === 'compare' ? null : 'compare'"
                            >
                                <span>{{ say('compare.label') }}</span>
                                <b
                                    >{{ say('compare.' + ask.compare) }}
                                    <i aria-hidden="true">›</i></b
                                >
                            </button>
                            <div
                                v-if="row === 'compare'"
                                class="rp-opts"
                                role="group"
                                :aria-label="say('compare.label')"
                            >
                                <button
                                    v-for="one in COMPARES"
                                    :key="one"
                                    type="button"
                                    class="rp-opt"
                                    :class="{ on: ask.compare === one }"
                                    :aria-pressed="ask.compare === one"
                                    @click="pickCompare(one)"
                                >
                                    {{ say('compare.' + one) }}
                                </button>
                            </div>
                        </div>
                        <div v-if="clock" class="rp-sheet-r">
                            <button
                                type="button"
                                :aria-expanded="row === 'clock'"
                                @click="row = row === 'clock' ? null : 'clock'"
                            >
                                <span>{{ say('clock.label') }}</span>
                                <b>{{ say('clock.' + clock) }} <i aria-hidden="true">›</i></b>
                            </button>
                            <div v-if="row === 'clock'" class="rp-opts" role="group">
                                <button
                                    v-for="one in CLOCKS"
                                    :key="one"
                                    type="button"
                                    class="rp-opt"
                                    :class="{ on: clock === one }"
                                    :aria-pressed="clock === one"
                                    @click="emit('clock', one)"
                                >
                                    {{ say('clock.' + one) }}
                                </button>
                            </div>
                        </div>
                        <div
                            v-for="dimension in [
                                ...new Set([...dimensions, ...byDimension.keys()]),
                            ]"
                            :key="dimension"
                            class="rp-sheet-r"
                        >
                            <button
                                type="button"
                                :aria-expanded="row === dimension"
                                :data-testid="'sheet-' + dimension"
                                @click="row = row === dimension ? null : dimension"
                            >
                                <span>{{ nameOf(dimension) }}</span>
                                <b :class="{ any: !byDimension.has(dimension) }"
                                    >{{
                                        names(byDimension.get(dimension) ?? []) || say('filter.any')
                                    }}
                                    <i aria-hidden="true">›</i></b
                                >
                            </button>
                            <ValueChoice
                                v-if="row === dimension"
                                :dimension="dimension"
                                :name="nameOf(dimension)"
                                :chosen="byDimension.get(dimension) ?? []"
                                :say="say"
                                @apply="(next) => pickValues(dimension, next)"
                            />
                        </div>
                    </div>
                    <div class="rp-sheet-f">
                        <span role="status">{{ keptLabel }}</span>
                        <button
                            type="button"
                            class="rp-btn p"
                            data-testid="filter-sheet-show"
                            @click="sheet = false"
                        >
                            {{ say('filter.show') }}
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>
    </section>
</template>

<style>
.rp-bar {
    background: var(--ds-panel-bg);
    border-block: 1px solid var(--ds-border);
    margin-block-end: 14px;
}
.rp-bar-phone {
    display: none;
}
.rp-bar-wide {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 7px;
    padding: 10px 18px;
}
.rp-bar-line {
    width: 1px;
    height: 20px;
    margin-inline: 2px;
    background: var(--ds-border);
}
.rp-bar-end {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-inline-start: auto;
    min-height: 32px;
}
.rp-chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 32px;
    padding: 0 11px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 12.5px;
    cursor: pointer;
}
.rp-chip i {
    font-style: normal;
    font-size: 11px;
}
.rp-chip:hover {
    background: var(--ds-row-hover);
}
.rp-chip.main {
    border-color: var(--ds-accent);
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-chip.set {
    padding: 0;
    background: var(--ds-panel-soft);
    cursor: default;
}
.rp-chip.gone {
    border-color: var(--ds-warn-border);
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.rp-chip.gone .rp-chip-b span,
.rp-chip.gone em {
    color: inherit;
}
.rp-chip em {
    font-style: normal;
    font-size: 11px;
    text-decoration: underline;
}
.rp-chip-b,
.rp-chip-x {
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    cursor: pointer;
}
.rp-chip-b {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    min-height: 30px;
    max-width: 340px;
    padding: 0 2px 0 11px;
    padding-inline: 11px 2px;
    text-align: start;
}
.rp-chip-b b {
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.rp-chip-b span {
    color: var(--ds-text-muted);
    white-space: nowrap;
}
.rp-chip-x {
    min-width: 30px;
    min-height: 30px;
    font-size: 11px;
}
.rp-chip.add {
    border-style: dashed;
    color: var(--ds-text-muted);
}
.rp-kept {
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.rp-link.plain {
    min-height: 32px;
    padding-inline: 4px;
    text-decoration: none;
    font-size: 12px;
}
.rp-link.plain:hover {
    text-decoration: underline;
}
.rp-seg {
    display: inline-flex;
    padding: 2px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    background: var(--ds-panel-soft);
}
.rp-seg button {
    min-height: 26px;
    padding: 0 9px;
    border: 0;
    border-radius: 6px;
    background: none;
    color: var(--ds-text-secondary);
    font: inherit;
    font-size: 11.5px;
    cursor: pointer;
}
.rp-seg .on {
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.rp-opts {
    display: grid;
    gap: 6px;
}
.rp-opts .rp-opt {
    text-align: start;
}
.rp-veil.sheet {
    display: flex;
    align-items: flex-end;
}
.rp-sheet {
    display: flex;
    flex-direction: column;
    width: 100%;
    max-height: 92vh;
    max-height: 92dvh;
    border-radius: 16px 16px 0 0;
    background: var(--ds-panel-bg);
    outline: none;
}
.rp-sheet-h {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 10px 8px 10px 14px;
    padding-inline: 14px 8px;
}
.rp-sheet-h h2 {
    margin: 0;
    margin-inline-end: auto;
    font-size: 14px;
    font-weight: 600;
}
.rp-sheet-l {
    overflow-y: auto;
}
.rp-sheet-r {
    border-block-start: 1px solid var(--ds-border-soft);
}
.rp-sheet-r > button {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    width: 100%;
    min-height: 52px;
    padding: 6px 14px;
    border: 0;
    background: none;
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 13px;
    text-align: start;
    cursor: pointer;
}
.rp-sheet-r > button b {
    min-width: 0;
    font-weight: 600;
    text-align: end;
    overflow-wrap: anywhere;
}
.rp-sheet-r > button b.any {
    color: var(--ds-text-muted);
    font-weight: 400;
}
.rp-sheet-r i {
    display: inline-block;
    font-style: normal;
}
.rp-sheet-r > button[aria-expanded='true'] i {
    transform: rotate(90deg);
}
.rp-sheet-r > :not(button) {
    padding: 2px 14px 14px;
}
.rp-sheet-f {
    padding: 10px 14px 14px;
    border-block-start: 1px solid var(--ds-border);
    background: var(--ds-panel-soft);
}
.rp-sheet-f span {
    display: block;
    min-height: 18px;
    margin-block-end: 6px;
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.rp-sheet-f .rp-btn {
    width: 100%;
    min-height: 48px;
    font-size: 13px;
}
@media (max-width: 767px) {
    .rp-bar {
        margin-block-end: 0;
        border-block-start: 0;
    }
    .rp-bar-wide {
        display: none;
    }
    .rp-bar-phone {
        display: flex;
        align-items: center;
        gap: 8px;
        width: 100%;
        min-height: 48px;
        padding: 6px 12px;
        border: 0;
        background: none;
        color: var(--ds-text-primary);
        font: inherit;
        text-align: start;
        cursor: pointer;
    }
    .rp-bar-phone b {
        flex: none;
        padding: 2px 9px;
        border-radius: 999px;
        background: var(--ds-accent);
        color: var(--ds-accent-contrast);
        font-size: 11px;
        font-weight: 600;
    }
    .rp-bar-phone span {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .rp-bar-phone i {
        margin-inline-start: auto;
        font-style: normal;
    }
}
</style>
