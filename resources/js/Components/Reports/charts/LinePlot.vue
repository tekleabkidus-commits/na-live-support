<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import {
    formatBucket,
    formatDay,
    formatRange,
    formatTick,
    formatValue,
    say,
    zoneName,
} from '../format';
import type { Bucket, ChartCopy, Drill, Grain, Head, Range, Series } from '../types';
import { looksFor } from './look';
import { DASHES, markPath } from './marks';
import { usePoints, useWidth } from './points';
import PointTip, { type TipLine } from './PointTip.vue';
import { apart, scaleFor, spread } from './scale';
import SeriesMark from './SeriesMark.vue';
import { endNameOf, nameOf, written } from './words';

// B5-A03: one axis, one unit, one row of moments. A moment without data is a gap and never a zero; the earlier period lies
// dashed on the same axis, place by place (B5-S05 §A).
const props = defineProps<{
    heads: Head[];
    series: Series[];
    buckets: Bucket[];
    grain: Grain;
    copy: ChartCopy;
    timezone: string;
    dimension?: string;
    range?: Range;
    before?: Range | null;
    title: string;
    height?: number;
    brief?: boolean;
    big?: boolean;
    drill?: boolean;
}>();
const emit = defineEmits<{ drill: [payload: Drill] }>();

const root = ref<HTMLElement | null>(null);
const width = useWidth(root);

interface Drawn {
    series: Series;
    head: Head;
    slot: number;
    name: string;
    /** What stands at the end of the line. */
    short: string;
    dash: string;
    ink: string;
}
const drawn = computed<Drawn[]>(() => {
    const fallback = props.heads[0];
    if (!fallback) return [];
    const slots = props.dimension
        ? looksFor(
              props.dimension,
              props.series.map((one) => one.id),
          )
        : [];
    const compared = props.series.some((one) => one.earlier);
    return props.series.map((series, index) => {
        const at = Math.max(
            0,
            props.heads.findIndex((head) => head.key === series.metric),
        );
        const head = props.heads[at] ?? fallback;
        const slot = props.dimension ? (slots[index] ?? 0) : at % 6;
        return {
            series,
            head,
            slot,
            name: props.dimension ? series.label : nameOf(head, props.heads),
            short: props.dimension ? series.label : endNameOf(head, props.heads),
            dash: series.earlier ? '6 4' : compared ? '' : (DASHES[slot] ?? ''),
            ink: series.earlier ? 'var(--ds-chart-edge)' : `var(--ds-chart-${slot + 1})`,
        };
    });
});
const current = computed(() => drawn.value.filter((one) => !one.series.earlier));

const unit = computed(() => props.heads[0]?.unit ?? 'count');
const currency = computed(() => props.heads[0]?.currency);
const count = computed(() => props.buckets.length);
const scale = computed(() => {
    const values = props.series
        .flatMap((one) => one.values.slice(0, count.value))
        .filter((value): value is number => value !== null);
    // The small line of a phone has no axis: it shows the shape only, like every sparkline.
    if (props.brief && values.length > 1 && Math.min(...values) < Math.max(...values)) {
        return { min: Math.min(...values), max: Math.max(...values), ticks: [] };
    }
    return scaleFor(
        props.series.flatMap((one) => one.values.slice(0, count.value)),
        unit.value,
        props.brief ? 2 : 4,
    );
});
/** The bucket that is not over yet, unless the numbers are levels, which are as true at noon as at midnight. */
const partial = computed(() =>
    props.heads.every((head) => head.level)
        ? -1
        : props.buckets.slice(0, count.value).findIndex((one) => one.partial),
);
const axisText = (value: number): string =>
    formatValue(value, unit.value, {
        axis: true,
        currency: currency.value,
        locale: props.copy.locale,
    });

// ── where everything stands ──
const font = computed(() => (props.big ? 24 : 10));
const labelled = computed(() => !props.brief && width.value >= 520);
const labels = computed(() => {
    if (!labelled.value) return [];
    const compared = drawn.value.some((one) => one.series.earlier);
    const alone = props.heads.length === 1 && !props.dimension;
    return drawn.value
        .filter((one) => !one.series.earlier || alone)
        .map((one) => {
            const values = one.series.values.slice(0, count.value);
            const filled = values.flatMap((value, at) => (value === null ? [] : [at]));
            // The name at the end of a line stands at its last whole step: half a day is not a fall.
            const last = filled.filter((at) => at !== partial.value).pop() ?? filled.pop() ?? -1;
            // Compared periods are named by their days and carry the figure of the whole period, as the summary does.
            const period = one.series.earlier ? props.before : props.range;
            const whole = one.series.earlier ? one.head.before : one.head.total;
            const [name, value] =
                compared && alone && period
                    ? [formatRange(period, props.copy.locale), whole?.value ?? null]
                    : [one.short, values[last] ?? null];
            return { one, last, name, text: written(one.head, value, props.copy) };
        })
        .filter((label) => label.last >= 0);
});
const box = computed(() => {
    const letters = Math.max(0, ...scale.value.ticks.map((tick) => axisText(tick).length));
    const left = props.brief ? 6 : Math.ceil(letters * font.value * 0.62) + 14;
    const longest = Math.max(
        0,
        ...labels.value.map((one) => one.name.length + one.text.length + 1),
    );
    const right = labelled.value
        ? Math.min(props.big ? 420 : 190, width.value * 0.3, longest * font.value * 0.66 + 37)
        : 10;
    const days = props.grain === 'hour' && !props.brief;
    const tall = props.height ?? (props.brief ? 84 : 200);
    return {
        left,
        right,
        top: props.brief ? 8 : 20,
        bottom: (days ? 34 : 24) * (props.big ? 1.5 : 1),
        height: tall,
        days,
    };
});
const floor = computed(() => box.value.height - box.value.bottom);
const inner = computed(() => Math.max(10, width.value - box.value.left - box.value.right - 10));
function xOf(index: number): number {
    const lead = box.value.left + 6;
    return count.value < 2
        ? lead + inner.value / 2
        : lead + (index / (count.value - 1)) * inner.value;
}
function yOf(value: number): number {
    const { min, max } = scale.value;
    return floor.value - ((value - min) / (max - min || 1)) * (floor.value - box.value.top);
}

/** The line as pieces between gaps; a moment that stands alone gets a dot, or nobody would see it. */
const lines = computed(() =>
    drawn.value.map((one) => {
        const values = one.series.values.slice(0, count.value);
        const pieces: string[] = [];
        const dots = new Set<number>();
        let piece: string[] = [];
        const close = (at: number): void => {
            if (piece.length === 1) dots.add(at - 1);
            if (piece.length > 1) pieces.push(`M${piece.join('L')}`);
            piece = [];
        };
        let soFar = '';
        values.forEach((value, index) => {
            const spot = value === null ? '' : `${xOf(index).toFixed(1)},${yOf(value).toFixed(1)}`;
            if (index === partial.value && index > 0 && value !== null) {
                // What is still running hangs on the line by a thread and ends in an open mark.
                const from = piece[piece.length - 1];
                close(index);
                if (from) soFar = `M${from}L${spot}`;
            } else if (value === null) close(index);
            else piece.push(spot);
        });
        close(values.length);
        const open = partial.value > 0 ? (values[partial.value] ?? null) : null;
        if (!one.series.earlier && !props.brief) {
            for (const at of spread(values.length, values.length <= 14 ? 14 : 5)) {
                if ((values[at] ?? null) !== null) dots.add(at);
            }
        }
        dots.delete(partial.value);
        const marks = [...dots].map((at) =>
            markPath(one.slot, xOf(at), yOf(values[at] ?? 0), props.big ? 6 : 3.4),
        );
        return {
            one,
            path: pieces.join(''),
            marks: marks.join(''),
            soFar,
            open:
                open === null || props.brief
                    ? ''
                    : markPath(one.slot, xOf(partial.value), yOf(open), props.big ? 6 : 3.4),
        };
    }),
);

const placed = computed(() => {
    const high = font.value * 1.5;
    const spots = apart(
        labels.value.map((label) => yOf(label.one.series.values[label.last] ?? 0)),
        high,
        box.value.top,
        floor.value - 2,
    );
    return labels.value.map((label, index) => ({
        ...label,
        x: xOf(count.value - 1) + 12,
        y: (spots[index] ?? 0) - high / 2,
    }));
});

const ticks = computed(() => {
    const zone = props.grain === 'hour' ? ` ${zoneName(props.timezone, props.buckets[0]?.at)}` : '';
    const room = Math.floor(inner.value / (font.value * (props.brief ? 12 : 8.2)));
    const chosen = spread(count.value, props.brief ? 2 : Math.max(2, Math.min(9, room)));
    // The hour that comes twice always has its letters under the axis, whatever else fits (EC-01).
    const doubled =
        props.grain === 'hour' && !props.brief
            ? props.buckets.findIndex((one) => one.twice === 'a')
            : -1;
    if (doubled > 0 && doubled + 1 < count.value - 1) {
        const near = (font.value * 5) / (inner.value / Math.max(1, count.value - 1));
        const kept = chosen.filter((at, place) =>
            place === 0 || place === chosen.length - 1 ? true : Math.abs(at - doubled - 0.5) > near,
        );
        chosen.splice(0, chosen.length, ...[...kept, doubled].sort((a, b) => a - b));
    }
    let day = '';
    return chosen.map((index, place) => {
        const bucket = props.buckets[index]!;
        const second = index === doubled ? props.buckets[index + 1] : undefined;
        const text = [bucket, second]
            .filter((one) => one !== undefined)
            .map((one) => formatTick(one, props.grain, props.timezone, props.copy.locale))
            .join('·');
        const its = formatTick({ at: bucket.at }, 'day', props.timezone, props.copy.locale);
        const under = box.value.days && its !== day ? its : '';
        day = its;
        const last = place === chosen.length - 1;
        return {
            x: second ? (xOf(index) + xOf(index + 1)) / 2 : xOf(index),
            text: props.brief && props.grain === 'hour' ? `${its}, ${text}` : text,
            zone: last ? zone : '',
            under,
            anchor: count.value === 1 ? 'middle' : place === 0 ? 'start' : last ? 'end' : 'middle',
        };
    });
});

// ── reading a point ──
const { index, pinned, move, leave, press, key, focus, close } = usePoints(
    root,
    count,
    (x) => Math.round(((x - box.value.left - 6) / inner.value) * Math.max(1, count.value - 1)),
    () => {
        if (props.drill)
            void nextTick(() => root.value?.querySelector<HTMLElement>('.rc-open')?.focus());
    },
);
watch(() => props.buckets, close);

/** "1 Jan", and "1 Jan, so far" while it is not over. */
function named(at: number): string {
    const bucket = props.buckets[at];
    if (!bucket) return '';
    const text = formatBucket(bucket, props.grain, props.timezone, props.copy.locale);
    return at === partial.value ? `${text}, ${props.copy.so_far}` : text;
}
/** The day of the earlier period that lies under this place; for longer steps "earlier" has to do. */
function earlierDay(at: number): string {
    if (!props.before || props.grain !== 'day') return '';
    const day = new Date(`${props.before.from}T12:00:00Z`);
    day.setUTCDate(day.getUTCDate() + at);
    return formatDay(day.toISOString().slice(0, 10), props.copy.locale);
}
const tip = computed(() => {
    const at = index.value;
    const bucket = at === null ? undefined : props.buckets[at];
    if (at === null || !bucket) return null;
    const tipLines: TipLine[] = drawn.value.map((one) => ({
        key: one.series.id,
        name: one.series.earlier
            ? props.heads.length > 1
                ? `${one.name}, ${props.copy.earlier}`
                : (props.copy.earlier ?? '')
            : one.name,
        note: one.series.earlier ? earlierDay(at) : undefined,
        head: one.head,
        cell: { value: one.series.values[at] ?? null, n: one.series.counts[at] ?? 0 },
        slot: one.slot,
        earlier: one.series.earlier,
        group:
            props.dimension && one.series.group !== undefined
                ? { [props.dimension]: one.series.group }
                : undefined,
        at: bucket.at,
    }));
    return {
        x: xOf(at),
        title: named(at),
        lines: tipLines,
    };
});
const spoken = computed(() => {
    const at = index.value ?? count.value - 1;
    if (!props.buckets[at]) return props.copy.no_value ?? '';
    const said = drawn.value.map((one) => {
        const value = one.series.values[at] ?? null;
        const name = one.series.earlier ? `${one.name}, ${props.copy.earlier}` : one.name;
        return `${name}: ${value === null ? props.copy.no_value : written(one.head, value, props.copy)}`;
    });
    return `${named(at)}. ${said.join('; ')}`;
});
const unitText = computed(() =>
    ['count', 'seconds', 'percent', 'money'].includes(unit.value)
        ? ''
        : (props.copy[`unit_${unit.value}`] ?? ''),
);
const legend = computed(() => (props.dimension && !labelled.value ? current.value : []));
</script>

<template>
    <div ref="root" class="line-plot" :class="{ 'is-big': big }" dir="ltr">
        <svg :width="width" :height="box.height" aria-hidden="true">
            <g v-if="!brief">
                <template v-for="tick in scale.ticks" :key="tick">
                    <line
                        :x1="box.left"
                        :x2="xOf(count - 1) + 6"
                        :y1="yOf(tick)"
                        :y2="yOf(tick)"
                        class="grid"
                    />
                    <text
                        :x="box.left - 8"
                        :y="yOf(tick) + font * 0.35"
                        text-anchor="end"
                        class="axis"
                        :font-size="font"
                    >
                        {{ axisText(tick) }}
                    </text>
                </template>
                <text v-if="unitText" x="0" :y="font - 1" class="unit" :font-size="font">
                    {{ unitText }}
                </text>
            </g>
            <text
                v-for="tick in ticks"
                :key="tick.x"
                :x="tick.x"
                :y="floor + font * 1.7"
                :text-anchor="tick.anchor"
                class="axis"
                :font-size="font"
            >
                {{ tick.text }}{{ tick.zone }}
                <tspan v-if="tick.under" :x="tick.x" :dy="font * 1.25" class="day">
                    {{ tick.under }}
                </tspan>
            </text>
            <line
                v-if="index !== null"
                :x1="xOf(index)"
                :x2="xOf(index)"
                :y1="box.top - 4"
                :y2="floor"
                class="cursor"
            />
            <g class="ink">
                <g v-for="line in lines" :key="line.one.series.id">
                    <!-- The pale steps of the ramp get a darker edge, so that they are seen on the panel (B5-A16). -->
                    <path
                        v-if="!line.one.series.earlier && line.one.slot > 2"
                        :d="line.path"
                        class="edge"
                        :stroke-dasharray="line.one.dash"
                    />
                    <path
                        :d="line.path"
                        class="line"
                        :class="{ 'is-earlier': line.one.series.earlier }"
                        :stroke="line.one.ink"
                        :stroke-dasharray="line.one.dash"
                    />
                    <path
                        :d="line.marks"
                        :fill="line.one.series.earlier ? 'var(--ds-panel-bg)' : line.one.ink"
                        :stroke="
                            line.one.slot > 2 || line.one.series.earlier
                                ? 'var(--ds-chart-edge)'
                                : line.one.ink
                        "
                    />
                    <path v-if="line.soFar" :d="line.soFar" class="so-far" :stroke="line.one.ink" />
                    <path
                        v-if="line.open"
                        :d="line.open"
                        fill="var(--ds-panel-bg)"
                        :stroke="line.one.ink"
                        stroke-width="1.4"
                    />
                </g>
            </g>
            <g v-if="tip && index !== null">
                <path
                    v-for="line in lines.filter(
                        (one) => (one.one.series.values[index!] ?? null) !== null,
                    )"
                    :key="line.one.series.id"
                    :d="
                        markPath(
                            line.one.slot,
                            xOf(index),
                            yOf(line.one.series.values[index] ?? 0),
                            big ? 7 : 4.6,
                        )
                    "
                    :fill="line.one.series.earlier ? 'var(--ds-panel-bg)' : line.one.ink"
                    stroke="var(--ds-chart-edge)"
                />
            </g>
        </svg>
        <span
            v-for="label in placed"
            :key="label.one.series.id"
            class="direct"
            :class="{ 'is-earlier': label.one.series.earlier }"
            :style="{
                left: `${label.x}px`,
                top: `${label.y}px`,
                width: `${Math.max(40, width - label.x)}px`,
                fontSize: `${big ? 24 : 10.5}px`,
            }"
            :title="`${label.name} ${label.text}`"
            aria-hidden="true"
        >
            <SeriesMark :slot-index="label.one.slot" :earlier="label.one.series.earlier" />
            <span class="name">{{ label.name }}</span>
            <span class="value">{{ label.text }}</span>
        </span>
        <div
            class="reader"
            role="slider"
            tabindex="0"
            :aria-label="`${title}. ${copy.read_points}`"
            :aria-description="copy.read_help"
            aria-valuemin="1"
            :aria-valuemax="Math.max(1, count)"
            :aria-valuenow="(index ?? count - 1) + 1"
            :aria-valuetext="spoken"
            :style="{ height: `${floor + 6}px` }"
            @pointermove="move"
            @pointerleave="leave"
            @click="press"
            @keydown="key"
            @focus="focus"
        ></div>
        <PointTip
            v-if="tip"
            :title="tip.title"
            :lines="tip.lines"
            :copy="copy"
            :x="tip.x"
            :width="width"
            :pinned="pinned"
            :drill="drill"
            @drill="emit('drill', $event)"
            @close="close"
            @keydown.esc.stop="
                root?.querySelector<HTMLElement>('.reader')?.focus();
                close();
            "
        />
        <ul v-if="legend.length" class="rc-legend">
            <li v-for="one in legend" :key="one.series.id">
                <SeriesMark :slot-index="one.slot" as="line" />{{ one.name }}
                <span v-if="one.series.deleted" class="rc-chip">{{ copy.deleted }}</span>
            </li>
        </ul>
        <p
            v-if="before && series.some((one) => one.earlier) && !(labelled && heads.length === 1)"
            class="rc-note earlier-note"
        >
            {{ say(copy.earlier_legend, { range: formatRange(before, copy.locale) }) }}
        </p>
    </div>
</template>

<style scoped>
.line-plot {
    position: relative;
    min-width: 0;
}
svg {
    display: block;
    overflow: visible;
}
.grid {
    stroke: var(--ds-chart-grid);
}
.axis,
.unit {
    fill: var(--ds-text-faint);
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}
.unit {
    font-family: inherit;
}
.day {
    fill: var(--ds-text-muted);
}
.line {
    fill: none;
    stroke-width: 2.2;
    stroke-linejoin: round;
}
.line.is-earlier {
    stroke-width: 1.8;
}
.so-far {
    fill: none;
    stroke-width: 1.6;
    stroke-dasharray: 1.5 4;
    stroke-linecap: round;
}
.edge {
    fill: none;
    stroke: var(--ds-chart-edge);
    stroke-width: 3.8;
    stroke-linejoin: round;
}
.is-big .line {
    stroke-width: 4;
}
.is-big .edge {
    stroke-width: 6;
}
.cursor {
    stroke: var(--ds-border-strong);
}
/* Drawn from left to right once; without motion it is simply there (addendum §C). */
.ink {
    animation: draw 0.6s ease-out;
}
@keyframes draw {
    from {
        clip-path: inset(-10px 100% -10px 0);
    }
    to {
        clip-path: inset(-10px 0 -10px 0);
    }
}
@media (prefers-reduced-motion: reduce), print {
    .ink {
        animation: none;
    }
}
.direct {
    position: absolute;
    display: flex;
    align-items: center;
    gap: 5px;
    font-weight: 600;
    line-height: 1.5;
    color: var(--ds-text-primary);
    white-space: nowrap;
}
.direct.is-earlier {
    color: var(--ds-text-muted);
}
.direct .name {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
}
.direct .value {
    margin-inline-start: 3px; /* a date at the end of the name never runs into the figure */
    font-variant-numeric: tabular-nums;
}
.reader {
    position: absolute;
    inset-inline: 0;
    top: 0;
    border-radius: 6px;
    cursor: crosshair;
    touch-action: pan-y;
}
.reader:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.earlier-note {
    margin-top: 4px;
}
.is-big .earlier-note {
    margin-top: 8px;
    font-size: 24px;
    line-height: 1.4;
}
</style>
