<script setup lang="ts">
import { computed } from 'vue';
import type { ChartCopy, Drill, Head, Panel, Row } from '../types';
import FigureValue from './FigureValue.vue';
import { looksFor, slotsOf, SLOTS } from './look';
import SeriesMark from './SeriesMark.vue';
import { dimensionName, nameOf, written } from './words';

// B5-A03: bars lie down, so that a long name (and an Amharic one) can be read in full. It is a list of names and numbers
// that also has bars, which is what a screen reader gets.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    drill?: boolean;
    tv?: boolean;
}>();
defineEmits<{ drill: [payload: Drill] }>();

const NONE = '—';
const heads = computed(() => props.panel.metrics ?? []);
const split = computed(() => props.panel.by.length > 1);

function idOf(row: Row, place: number): string {
    return row.group[place]?.id ?? NONE;
}
interface Part {
    key: string;
    name: string;
    slot: number;
    head: Head;
    dimension?: string;
    id?: string;
}
/** What the bars of one row are told apart by: the second dimension, or the numbers themselves. */
const parts = computed<Part[]>(() => {
    if (split.value) {
        const names = new Map<string, string>();
        for (const row of props.panel.rows ?? [])
            names.set(idOf(row, 1), row.group[1]?.label ?? NONE);
        const ids = [...names.keys()].slice(0, SLOTS);
        const slots = looksFor(
            slotsOf({ by: props.panel.by.slice(1), metrics: props.panel.metrics }),
            ids,
        );
        const first = heads.value[0];
        return first
            ? ids.map((id, index) => ({
                  key: id,
                  name: names.get(id) ?? id,
                  slot: slots[index] ?? 0,
                  head: first,
                  dimension: props.panel.by[1],
                  id,
              }))
            : [];
    }
    return heads.value.map((head, index) => ({
        key: head.key,
        name: nameOf(head, heads.value),
        slot: index % SLOTS,
        head,
    }));
});

interface Bar {
    part: Part;
    slot: number;
    cell: { value: number | null; n: number };
    group: Record<string, string | null>;
}
const lines = computed(() => {
    const groups = new Map<string, { row: Row; bars: Bar[] }>();
    for (const row of props.panel.rows ?? []) {
        const id = idOf(row, 0);
        if (!groups.has(id) && groups.size >= SLOTS) continue;
        const line = groups.get(id) ?? { row, bars: [] };
        groups.set(id, line);
        for (const part of parts.value) {
            if (split.value && part.id !== idOf(row, 1)) continue;
            const cell = row.cells[part.head.key];
            line.bars.push({
                part,
                slot: part.slot,
                cell: { value: cell?.value ?? null, n: cell?.n ?? 0 },
                group: Object.fromEntries(row.group.map((one) => [one.dimension, one.id])),
            });
        }
    }
    const out = [...groups.values()];
    if (parts.value.length === 1) {
        // One bar per row: the row itself is the category and carries the look (B5-A01).
        const slots = looksFor(
            slotsOf(props.panel),
            out.map((one) => idOf(one.row, 0)),
        );
        out.forEach((one, index) => one.bars.forEach((bar) => (bar.slot = slots[index] ?? 0)));
    }
    return out;
});

const stacked = computed(() => props.panel.options.stacked === true && parts.value.length > 1);
const whole = computed(() => {
    if (heads.value.every((head) => head.unit === 'percent')) return 100;
    const ends = lines.value.map((line) => {
        const values = line.bars.map((bar) => bar.cell.value ?? 0);
        return stacked.value ? values.reduce((sum, one) => sum + one, 0) : Math.max(0, ...values);
    });
    return Math.max(...ends, 0) || 1;
});
const track = computed(() => heads.value.every((head) => head.unit === 'percent'));
const size = (value: number | null): string =>
    `${Math.max(0, ((value ?? 0) / whole.value) * 100)}%`;
/** The number stands right behind its bar, so the longest bar leaves room for it. */
const free = (value: number | null): string =>
    `calc((100% - 72px) * ${Math.max(0, (value ?? 0) / whole.value).toFixed(4)})`;
const total = computed(() => {
    const head = heads.value[0];
    return parts.value.length === 1 && head && ['count', 'money', 'tokens'].includes(head.unit)
        ? head
        : null;
});
</script>

<template>
    <div class="bars" :class="{ 'is-tv': tv }">
        <ul v-if="split" class="rc-legend legend" :aria-label="dimensionName(panel.by[1], copy)">
            <li v-for="part in parts" :key="part.key">
                <SeriesMark :slot-index="part.slot" as="fill" />{{ part.name }}
            </li>
        </ul>
        <ul class="list">
            <li
                v-for="line in lines"
                :key="line.row.group[0]?.id ?? '—'"
                class="row"
                :class="{ 'is-many': line.bars.length > 1 }"
            >
                <span class="name">
                    <SeriesMark
                        v-if="line.bars.length === 1 && !split"
                        :slot-index="line.bars[0]!.slot"
                    />
                    <span
                        class="text"
                        :class="{ 'is-none': line.row.group[0]?.id === null }"
                        :title="line.row.group[0]?.label"
                        >{{ line.row.group[0]?.label }}</span
                    >
                    <span v-if="line.row.group[0]?.deleted" class="rc-chip">{{
                        copy.deleted
                    }}</span>
                </span>
                <span v-if="stacked" class="stack">
                    <span class="stack-bar" aria-hidden="true">
                        <span
                            v-for="bar in line.bars"
                            :key="bar.part.key"
                            :class="`rc-fill-${bar.slot}`"
                            :style="{ width: size(bar.cell.value) }"
                        ></span>
                    </span>
                    <span class="stack-text">
                        <span v-for="bar in line.bars" :key="bar.part.key"
                            ><SeriesMark :slot-index="bar.slot" /><span class="sr-only"
                                >{{ bar.part.name }}:</span
                            >
                            <span class="rc-num"
                                ><FigureValue
                                    :head="bar.part.head"
                                    :cell="bar.cell"
                                    :copy="copy"
                                    :drill="drill"
                                    :group="bar.group"
                                    :of="`${line.row.group[0]?.label}, ${bar.part.name}`"
                                    @drill="$emit('drill', $event)" /></span
                        ></span>
                    </span>
                </span>
                <span v-else class="group">
                    <span v-for="bar in line.bars" :key="bar.part.key" class="bar">
                        <span v-if="track" class="track" aria-hidden="true">
                            <span
                                class="fill"
                                :class="`rc-fill-${bar.slot}`"
                                :style="{ width: size(bar.cell.value) }"
                            ></span>
                        </span>
                        <span
                            v-else-if="bar.cell.value"
                            class="fill"
                            :class="`rc-fill-${bar.slot}`"
                            :style="{ width: free(bar.cell.value) }"
                            aria-hidden="true"
                        ></span>
                        <span v-if="line.bars.length > 1" class="sr-only"
                            >{{ bar.part.name }}:</span
                        >
                        <span class="rc-num figure"
                            ><FigureValue
                                :head="bar.part.head"
                                :cell="bar.cell"
                                :copy="copy"
                                :drill="drill"
                                :group="bar.group"
                                :of="
                                    line.bars.length > 1
                                        ? `${line.row.group[0]?.label}, ${bar.part.name}`
                                        : line.row.group[0]?.label
                                "
                                @drill="$emit('drill', $event)"
                        /></span>
                    </span>
                </span>
            </li>
        </ul>
        <p v-if="total" class="total">
            <span>{{ copy.total }}</span
            ><span class="rc-num">{{ written(total, total.total?.value, copy) }}</span>
        </p>
    </div>
</template>

<style scoped>
.list {
    display: grid;
    gap: 9px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.row {
    display: grid;
    grid-template-columns: minmax(84px, 32%) minmax(0, 1fr);
    align-items: center;
    gap: 10px;
    font-size: 11.5px;
}
.name {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
    color: var(--ds-text-secondary);
}
.text {
    min-width: 0;
    overflow-wrap: anywhere;
    line-height: 1.35;
}
.is-none {
    font-style: italic;
    color: var(--ds-text-muted);
}
.group {
    display: grid;
    gap: 3px;
    min-width: 0;
}
.bar {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}
.track {
    flex: 1;
    min-width: 0;
    height: 14px;
    border-radius: 3px;
    background: var(--ds-chart-track);
    overflow: hidden;
}
.fill {
    display: block;
    flex: none;
    height: 14px;
    min-width: 2px;
    border-radius: 2px;
}
.is-many .bar {
    min-height: 21px;
}
.is-many .fill {
    height: 10px;
}
.figure {
    flex: none;
    font-size: 11px;
    white-space: nowrap;
}
.track + .figure,
.track + .sr-only + .figure {
    min-width: 46px;
    text-align: end;
}
.stack {
    display: grid;
    gap: 3px;
    min-width: 0;
}
.stack-bar {
    display: flex;
    gap: 1px;
    height: 14px;
}
.stack-text {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 12px;
    font-size: 11px;
}
.stack-text > span {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}
.legend {
    margin: 0 0 10px;
}
.total {
    display: flex;
    justify-content: space-between;
    margin: 10px 0 0;
    padding-top: 9px;
    border-top: 1px solid var(--ds-border-soft);
    font-size: 11px;
    color: var(--ds-text-muted);
}
.is-tv .row,
.is-tv .total,
.is-tv .figure {
    font-size: 24px;
}
.is-tv .fill,
.is-tv .track {
    height: 28px;
}
</style>
