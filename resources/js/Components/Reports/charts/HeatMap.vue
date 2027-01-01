<script setup lang="ts">
import { computed, ref } from 'vue';
import { formatValue, formatWeekday, say } from '../format';
import type { ChartCopy, Drill, HeatCell, Panel } from '../types';
import { hourSpan, written } from './words';

// B5-A04: a real table with real headers. Every cell carries its number, so the seven steps of ink are a second reading;
// the legend says which values each step stands for.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    /** Weekdays across and hours down: the form for a narrow place. */
    upright?: boolean;
    tv?: boolean;
    /** A cell opens the list of its weekday and hour (BR-06). On a phone the cells are too small to hit; there the table does it. */
    drill?: boolean;
}>();
const emit = defineEmits<{ drill: [payload: Drill] }>();

const STEPS = 7;
const head = computed(() => props.panel.metrics?.[0]);
const found = computed(() => {
    const map = new Map<string, HeatCell>();
    for (const cell of props.panel.cells ?? []) map.set(`${cell.weekday}|${cell.hour}`, cell);
    return map;
});
const days = [1, 2, 3, 4, 5, 6, 7];
const hours = Array.from({ length: 24 }, (_, hour) => hour);
const at = (weekday: number, hour: number): HeatCell | undefined =>
    found.value.get(`${weekday}|${hour}`);

const whole = computed(() => head.value?.unit === 'count' || head.value?.unit === 'tokens');
/** The upper ends of the bands. Whole things get whole numbers, and never more bands than there are numbers. */
const ends = computed<number[]>(() => {
    const values = (props.panel.cells ?? [])
        .map((cell) => cell.value)
        .filter((value): value is number => value !== null);
    if (!values.length) return [];
    const high = Math.max(...values);
    const low = whole.value ? 0 : Math.min(...values);
    if (high === low) return [high];
    const raw = Array.from(
        { length: STEPS },
        (_, step) => low + ((high - low) * (step + 1)) / STEPS,
    );
    if (!whole.value) return raw;
    return [...new Set(raw.map((end) => Math.round(end)))].filter((end) => end > 0);
});
/** The step (1…7) of a value; few bands are spread over the ramp, so the largest is always the darkest. */
function stepOf(value: number): number {
    const band = ends.value.findIndex((end) => value <= end + 1e-9);
    const place = band === -1 ? ends.value.length - 1 : band;
    if (whole.value && value === 0) return 1;
    return ends.value.length <= 1
        ? STEPS
        : 1 + Math.round((place * (STEPS - 1)) / (ends.value.length - 1));
}
const zero = computed(() => (props.panel.cells ?? []).some((cell) => cell.value === 0));
const legend = computed(() => {
    const metric = head.value;
    if (!metric) return [];
    return ends.value.map((end, index) => {
        const start =
            index === 0
                ? whole.value
                    ? Math.min(end, zero.value ? 0 : 1) // an empty cell has no ink, so the first band starts at one
                    : null
                : (ends.value[index - 1] ?? 0) + (whole.value ? 1 : 0);
        const last = written(metric, end, props.copy);
        const first = start === null ? null : written(metric, start, props.copy);
        return {
            step: stepOf(end),
            text:
                first === null
                    ? say(props.copy.band_upto, { value: last })
                    : first === last
                      ? last
                      : `${first}–${last}`,
        };
    });
});
const short = (cell: HeatCell | undefined): string => {
    const metric = head.value;
    if (!metric || cell === undefined || cell.value === null) return '·';
    return formatValue(cell.value, metric.unit, {
        axis: metric.unit !== 'score',
        currency: metric.currency,
        locale: props.copy.locale,
    });
};
const full = (cell: HeatCell | undefined): string =>
    head.value && cell && cell.value !== null
        ? formatValue(cell.value, head.value.unit, {
              exact: true,
              currency: head.value.currency,
              locale: props.copy.locale,
          })
        : (props.copy.no_value ?? '');
const look = (cell: HeatCell | undefined): string =>
    cell === undefined || cell.value === null ? 'is-empty' : `step-${stepOf(cell.value)}`;

// ── 168 cells are one stop of the Tab key; the arrows move inside (Doc 15 §13) ──
const opens = computed(() => props.drill === true && !props.upright && !props.tv);
const box = ref<HTMLElement | null>(null);
const active = ref<[number, number] | null>(null);
const openable = (cell: HeatCell | undefined): boolean =>
    opens.value && cell !== undefined && cell.value !== null && cell.n > 0;
const stop = computed<[number, number] | null>(() => {
    if (active.value && openable(at(...active.value))) return active.value;
    for (const day of days)
        for (const hour of hours) if (openable(at(day, hour))) return [day, hour];
    return null;
});
const MOVES: Record<string, [number, number]> = {
    ArrowUp: [-1, 0],
    ArrowDown: [1, 0],
    ArrowLeft: [0, -1],
    ArrowRight: [0, 1],
};
function move(event: KeyboardEvent, day: number, hour: number): void {
    const step = MOVES[event.key];
    if (!step) return;
    event.preventDefault();
    const [down, right] = step;
    for (let d = day + down, h = hour + right; d >= 1 && d <= 7 && h >= 0 && h <= 23;) {
        if (openable(at(d, h))) {
            active.value = [d, h];
            box.value?.querySelector<HTMLElement>(`[data-cell="${d}-${h}"]`)?.focus();
            return;
        }
        d += down;
        h += right;
    }
}
function open(day: number, hour: number): void {
    if (!head.value) return;
    active.value = [day, hour];
    emit('drill', {
        metric: head.value.key,
        side: 'value',
        group: { weekday: String(day), hour: String(hour) },
    });
}
const two = (hour: number): string => String(hour).padStart(2, '0');
</script>

<template>
    <div v-if="head" ref="box" class="heat" :class="{ 'is-upright': upright, 'is-tv': tv }">
        <table>
            <caption class="sr-only">
                {{
                    say(copy.heat_table, { metric: head.full_label })
                }}
            </caption>
            <thead>
                <tr v-if="upright">
                    <td></td>
                    <th v-for="day in days" :key="day" scope="col">
                        <abbr :title="formatWeekday(day, copy.locale, 'long')">{{
                            formatWeekday(day, copy.locale)
                        }}</abbr>
                    </th>
                </tr>
                <tr v-else>
                    <td></td>
                    <th v-for="hour in hours" :key="hour" scope="col">
                        <span aria-hidden="true">{{ two(hour) }}</span
                        ><span class="sr-only">{{ hourSpan(hour) }}</span>
                    </th>
                </tr>
            </thead>
            <tbody v-if="upright">
                <tr v-for="hour in hours" :key="hour">
                    <th scope="row">
                        <span aria-hidden="true">{{ two(hour) }}–{{ two(hour + 1) }}</span
                        ><span class="sr-only">{{ hourSpan(hour) }}</span>
                    </th>
                    <td
                        v-for="day in days"
                        :key="day"
                        :class="look(at(day, hour))"
                        :title="`${formatWeekday(day, copy.locale, 'long')}, ${hourSpan(hour)}: ${full(at(day, hour))}`"
                    >
                        <span :aria-hidden="look(at(day, hour)) === 'is-empty'">{{
                            short(at(day, hour))
                        }}</span
                        ><span v-if="look(at(day, hour)) === 'is-empty'" class="sr-only">{{
                            copy.no_value
                        }}</span>
                    </td>
                </tr>
            </tbody>
            <tbody v-else>
                <tr v-for="day in days" :key="day">
                    <th scope="row">
                        <abbr :title="formatWeekday(day, copy.locale, 'long')">{{
                            formatWeekday(day, copy.locale)
                        }}</abbr>
                    </th>
                    <td
                        v-for="hour in hours"
                        :key="hour"
                        :class="look(at(day, hour))"
                        :title="`${formatWeekday(day, copy.locale, 'long')}, ${hourSpan(hour)}: ${full(at(day, hour))}`"
                    >
                        <button
                            v-if="openable(at(day, hour))"
                            type="button"
                            class="cell"
                            :data-cell="`${day}-${hour}`"
                            :tabindex="stop?.[0] === day && stop[1] === hour ? 0 : -1"
                            :aria-label="
                                say(copy.open_list, {
                                    metric: `${formatWeekday(day, copy.locale, 'long')}, ${hourSpan(hour)}, ${head.full_label}`,
                                    value: full(at(day, hour)),
                                })
                            "
                            @click="open(day, hour)"
                            @keydown="move($event, day, hour)"
                        >
                            {{ short(at(day, hour)) }}
                        </button>
                        <span v-else :aria-hidden="look(at(day, hour)) === 'is-empty'">{{
                            short(at(day, hour))
                        }}</span
                        ><span v-if="look(at(day, hour)) === 'is-empty'" class="sr-only">{{
                            copy.no_value
                        }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
        <ul class="bands" :aria-label="copy.bands">
            <li v-for="band in legend" :key="band.step">
                <span :class="`step-${band.step}`" class="swatch" aria-hidden="true"></span
                >{{ band.text }}
            </li>
        </ul>
    </div>
</template>

<style scoped>
table {
    width: 100%;
    table-layout: fixed;
    border-collapse: separate;
    border-spacing: 2px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    font-variant-numeric: tabular-nums;
}
.is-upright table {
    border-spacing: 3px;
}
th {
    padding: 0;
    font-weight: 400;
    color: var(--ds-text-faint);
    white-space: nowrap;
}
thead td,
thead th:first-child {
    width: 48px;
}
tbody th {
    width: 48px;
    text-align: start;
}
abbr {
    text-decoration: none;
}
tbody td {
    height: 26px;
    padding: 0;
    text-align: center;
    border-radius: 2px;
    overflow: hidden;
    white-space: nowrap;
}
.is-upright tbody td {
    height: 21px;
}
.cell {
    display: block;
    width: 100%;
    height: 100%;
    padding: 0;
    border: 0;
    border-radius: 2px;
    background: none;
    color: inherit;
    font: inherit;
    cursor: pointer;
}
.cell:hover {
    box-shadow: inset 0 0 0 1.5px currentColor;
}
.cell:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}
.is-tv table {
    font-size: 22px;
}
.is-tv tbody td {
    height: 50px;
}
.is-tv thead td,
.is-tv thead th:first-child,
.is-tv tbody th {
    width: 84px;
}
.is-tv .bands {
    font-size: 24px;
}
.is-empty {
    color: var(--ds-text-faint);
    box-shadow: inset 0 0 0 1px var(--ds-border-soft);
}
.step-1 {
    background: var(--ds-heat-1);
    color: var(--ds-heat-ink-1);
}
.step-2 {
    background: var(--ds-heat-2);
    color: var(--ds-heat-ink-2);
}
.step-3 {
    background: var(--ds-heat-3);
    color: var(--ds-heat-ink-3);
}
.step-4 {
    background: var(--ds-heat-4);
    color: var(--ds-heat-ink-4);
}
.step-5 {
    background: var(--ds-heat-5);
    color: var(--ds-heat-ink-5);
}
.step-6 {
    background: var(--ds-heat-6);
    color: var(--ds-heat-ink-6);
}
.step-7 {
    background: var(--ds-heat-7);
    color: var(--ds-heat-ink-7);
}
.bands {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 12px;
    margin: 9px 0 0;
    padding: 0;
    list-style: none;
    font-size: 10.5px;
    color: var(--ds-text-muted);
    font-variant-numeric: tabular-nums;
}
.bands li {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.swatch {
    width: 14px;
    height: 10px;
    border-radius: 2px;
    box-shadow: inset 0 0 0 1px var(--ds-border-strong);
}
</style>
