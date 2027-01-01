<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatBucket, formatRange, formatWeekday, say } from '../format';
import type { ChartCopy, Drill, Head, Panel } from '../types';
import FigureValue from './FigureValue.vue';
import { hourSpan, nameOf } from './words';

// B5-A11: a line and a heatmap as the table they were drawn from. The same numbers, no other ones.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    timezone: string;
    title: string;
    drill?: boolean;
}>();
defineEmits<{ drill: [payload: Drill] }>();

interface Line {
    key: string;
    name: string;
    cells: {
        key: string;
        head: Head;
        cell: { value: number | null; n: number };
        group?: Record<string, string | null>;
        at?: string;
        opens: boolean;
        of: string;
    }[];
}
const heads = computed(() => props.panel.metrics ?? []);
const heat = computed(() => props.panel.type === 'heatmap');
const columns = computed(() => {
    if (heat.value) {
        return [1, 2, 3, 4, 5, 6, 7].map((day) => formatWeekday(day, props.copy.locale, 'long'));
    }
    return (props.panel.series ?? []).map((one) => {
        const head = heads.value.find((metric) => metric.key === one.metric);
        const name = props.panel.by.length
            ? one.label
            : head
              ? nameOf(head, heads.value)
              : one.label;
        if (!one.earlier) return name;
        const period = props.panel.before ? formatRange(props.panel.before, props.copy.locale) : '';
        return `${name}, ${props.copy.earlier}${period ? ` (${period})` : ''}`;
    });
});
const lines = computed<Line[]>(() => {
    const first = heads.value[0];
    if (!first) return [];
    if (heat.value) {
        const found = new Map(
            (props.panel.cells ?? []).map((cell) => [`${cell.weekday}|${cell.hour}`, cell]),
        );
        return Array.from({ length: 24 }, (_, hour) => ({
            key: String(hour),
            name: hourSpan(hour),
            cells: [1, 2, 3, 4, 5, 6, 7].map((day) => {
                const cell = found.get(`${day}|${hour}`);
                return {
                    key: String(day),
                    head: first,
                    cell: { value: cell?.value ?? null, n: cell?.n ?? 0 },
                    group: { weekday: String(day), hour: String(hour) },
                    opens: (cell?.n ?? 0) > 0,
                    of: `${formatWeekday(day, props.copy.locale, 'long')}, ${hourSpan(hour)}`,
                };
            }),
        }));
    }
    const dimension = props.panel.by[0];
    return (props.panel.buckets ?? []).map((bucket, at) => {
        const name = formatBucket(
            bucket,
            props.panel.grain ?? 'day',
            props.timezone,
            props.copy.locale,
        );
        return {
            key: `${bucket.at}${bucket.twice ?? ''}`,
            name,
            cells: (props.panel.series ?? []).map((one, index) => ({
                key: one.id,
                head: heads.value.find((metric) => metric.key === one.metric) ?? first,
                cell: { value: one.values[at] ?? null, n: one.counts[at] ?? 0 },
                group:
                    dimension && one.group !== undefined ? { [dimension]: one.group } : undefined,
                at: bucket.at,
                opens: !one.earlier,
                of: `${columns.value[index]}, ${name}`,
            })),
        };
    });
});
const all = ref(false);
const FIRST = 31;
const shown = computed(() => (all.value ? lines.value : lines.value.slice(0, FIRST)));
</script>

<template>
    <div class="series-table">
        <div class="scroll" tabindex="0" role="region" :aria-label="title">
            <table>
                <caption class="sr-only">
                    {{
                        title
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col" class="first">{{ heat ? copy.hour : copy.time }}</th>
                        <th v-for="column in columns" :key="column" scope="col">{{ column }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="line in shown" :key="line.key">
                        <th scope="row" class="first">{{ line.name }}</th>
                        <td v-for="cell in line.cells" :key="cell.key" class="rc-num">
                            <FigureValue
                                :head="cell.head"
                                :cell="cell.cell"
                                :copy="copy"
                                :drill="drill && cell.opens"
                                :group="cell.group"
                                :at="cell.at"
                                :of="cell.of"
                                @drill="$emit('drill', $event)"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <button
            v-if="lines.length > FIRST"
            type="button"
            class="rc-button more"
            @click="all = !all"
        >
            {{ all ? copy.show_less : say(copy.show_all, { all: lines.length }) }}
        </button>
    </div>
</template>

<style scoped>
.scroll {
    max-height: 420px;
    overflow: auto;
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
    font-size: 11.5px;
}
th,
td {
    padding: 6px 10px;
    text-align: end;
    white-space: nowrap;
    border-bottom: 1px solid var(--ds-border-soft);
    background: var(--ds-panel-bg);
}
tr:last-child > * {
    border-bottom: 0;
}
thead th {
    position: sticky;
    top: 0;
    z-index: 1;
    background: var(--ds-panel-soft);
    border-bottom: 1px solid var(--ds-border);
    font-size: 10.5px;
    font-weight: 600;
    color: var(--ds-text-label);
}
.first {
    position: sticky;
    inset-inline-start: 0;
    text-align: start;
    font-weight: 500;
    color: var(--ds-text-secondary);
}
thead .first {
    z-index: 2;
}
.more {
    margin-top: 8px;
}
/* a row is as high as a finger */
@media (pointer: coarse) {
    td {
        height: 44px;
    }
}
</style>
