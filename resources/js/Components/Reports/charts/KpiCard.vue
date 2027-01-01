<script setup lang="ts">
import { computed } from 'vue';
import DeltaChip from '../DeltaChip.vue';
import FormulaButton from '../FormulaButton.vue';
import { formatValue, say, wholeMinutes } from '../format';
import LiveMark from '../LiveMark.vue';
import type { ChartCopy, Drill, Head, TargetBand } from '../types';
import FigureValue from './FigureValue.vue';
import SparkLine from './SparkLine.vue';
import SpendMark from './SpendMark.vue';
import { nameOf, written } from './words';

// B5-A05: one number with its difference, its line and, where somebody set them, the bands it is measured against. A band
// is always also a sentence.
const props = defineProps<{
    head: Head;
    copy: ChartCopy;
    label?: string;
    targets?: TargetBand[];
    /** A number that is read against this one: "against 4.7 · people". */
    beside?: Head;
    /** What stands in place of the number when nothing was counted. */
    missing?: string;
    live?: boolean;
    /** A filter that names something deleted: it is said, or the number would look like everybody's (EC-11). */
    gone?: string;
    compact?: boolean;
    tv?: boolean;
    drill?: boolean;
}>();
defineEmits<{ drill: [payload: Drill]; clock: [payload: { key: string }] }>();

const cell = computed(() => {
    const total = props.head.total;
    return props.live && total?.value != null && props.head.unit === 'seconds'
        ? { ...total, value: wholeMinutes(total.value) }
        : total;
});
const value = computed(() => cell.value?.value ?? null);
const text = (one: number): string => written(props.head, one, props.copy);

/** An average or a rate of a few things is worth less than one of many: the count is said for scores and for small ones. */
const counted = computed(() => {
    const n = props.head.total?.n ?? 0;
    if (props.live || value.value === null || n <= 0) return '';
    const calculated = !['count', 'money', 'tokens'].includes(props.head.unit);
    return props.head.unit === 'score' || (calculated && n < 30)
        ? say(props.copy.n, { count: formatValue(n, 'count', { locale: props.copy.locale }) })
        : '';
});

const bands = computed(() =>
    [...(props.targets ?? [])].sort((a, b) => (a.upto ?? Infinity) - (b.upto ?? Infinity)),
);
const band = computed(() => {
    const now = value.value;
    if (now === null || !bands.value.length) return null;
    const index = bands.value.findIndex((one) => one.upto === null || now <= one.upto);
    const hit = bands.value[index];
    if (!hit) return null;
    const from = bands.value[index - 1]?.upto ?? null;
    const between =
        from !== null && hit.upto !== null
            ? say(props.copy.band_range, { from: text(from), to: text(hit.upto) })
            : hit.upto !== null
              ? say(props.copy.band_upto, { value: text(hit.upto) })
              : from !== null
                ? say(props.copy.band_from, { value: text(from) })
                : '';
    // Where the number stands between nothing and a little above the last limit: a position on a scale, nothing more.
    const limits = bands.value.map((one) => one.upto).filter((one): one is number => one !== null);
    const end =
        props.head.unit === 'percent' ? 100 : Math.max(now, ...limits.map((one) => one * 1.3)) || 1;
    const place = (one: number): string => `${Math.max(0, Math.min(100, (one / end) * 100))}%`;
    return {
        tone: hit.tone,
        text: hit.text,
        between,
        width: place(now),
        limits: limits.map(place),
    };
});
const letters = computed(() => Math.max(1, value.value === null ? 1 : text(value.value).length));
const GLYPHS = { good: '✓', warning: '◷', bad: '▲', neutral: '' } as const;
const spark = computed(() => (props.head.spark ?? []).map((point) => point.value));
const shows = computed(
    () => !props.compact && spark.value.filter((one) => one !== null).length > 1,
);
</script>

<template>
    <div
        class="kpi"
        :class="[
            band ? `is-${band.tone}` : head.alarm ? `is-${head.alarm}` : '',
            { 'is-tv': tv, 'is-compact': compact },
        ]"
    >
        <div class="top">
            <span class="label">{{ label ?? nameOf(head, [head]) }}</span>
            <SpendMark v-if="head.spend && head.unit === 'money'" :copy="copy" />
            <FormulaButton
                v-if="!tv"
                :formula="head.formula"
                :copy="copy"
                @clock="$emit('clock', $event)"
            />
            <LiveMark v-if="live" class="live" :label="copy.live_words ?? ''" bare />
            <SparkLine v-else-if="shows" class="line" :values="spark" :width="56" :height="16" />
        </div>
        <div class="figures">
            <span v-if="value !== null || !missing" class="value" :style="{ '--letters': letters }">
                <FigureValue
                    :head="head"
                    :cell="cell"
                    :copy="copy"
                    :drill="drill"
                    @drill="$emit('drill', $event)"
                /><span v-if="live && head.total?.of != null" class="whole">
                    / {{ formatValue(head.total.of, 'count', { locale: copy.locale }) }}</span
                >
            </span>
            <span v-else class="missing">{{ missing }}</span>
            <DeltaChip :delta="head.delta" :copy="copy" />
            <span v-if="counted" class="small">{{ counted }}</span>
            <span v-if="beside && beside.total?.value !== null && beside.total" class="small">{{
                say(copy.beside, {
                    value: written(beside, beside.total.value, copy),
                    label: beside.label,
                })
            }}</span>
        </div>
        <template v-if="band">
            <div class="scale" aria-hidden="true">
                <span class="reach" :style="{ width: band.width }"></span>
                <span
                    v-for="limit in band.limits"
                    :key="limit"
                    class="limit"
                    :style="{ insetInlineStart: limit }"
                ></span>
            </div>
            <div class="band">
                <span>{{ band.between }}</span>
                <span class="says"
                    ><span v-if="GLYPHS[band.tone]" class="glyph" aria-hidden="true">{{
                        GLYPHS[band.tone]
                    }}</span
                    >{{ band.text }}</span
                >
            </div>
        </template>
        <p v-if="gone" class="small"><span class="glyph" aria-hidden="true">⌫</span>{{ gone }}</p>
        <p v-if="live && head.note" class="small note">
            <span v-if="head.alarm" class="glyph" aria-hidden="true">{{ GLYPHS[head.alarm] }}</span
            >{{ head.note }}
        </p>
        <p v-else-if="live && value === null" class="small">{{ copy.live_wait }}</p>
        <p v-if="head.other_currencies?.length" class="small other">
            {{
                say(copy.other_currency, {
                    amount: head.other_currencies
                        .map((one) =>
                            formatValue(one.amount, 'money', {
                                currency: one.currency,
                                locale: copy.locale,
                            }),
                        )
                        .join(', '),
                })
            }}
        </p>
    </div>
</template>

<style scoped>
.kpi {
    container-type: inline-size;
    min-width: 0;
}
.top {
    display: flex;
    align-items: center;
    gap: 6px;
    min-height: 16px;
}
.label {
    min-width: 0;
    font-size: 11px;
    line-height: 1.35;
    color: var(--ds-text-muted);
}
.live,
.line {
    margin-inline-start: auto;
}
@container (max-width: 160px) {
    .line {
        display: none;
    }
}
.figures {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 2px 8px;
    margin-top: 5px;
}
.value {
    /* As large as drawn, and smaller where a long amount would leave its card. */
    font-size: clamp(14px, calc(100cqi / (var(--letters) * 0.62)), var(--most, 24px));
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
    color: var(--ds-text-primary);
    white-space: nowrap;
}
.missing {
    font-size: 12.5px;
    font-weight: 600;
    line-height: 30px;
    color: var(--ds-text-secondary);
}
.small {
    margin: 0;
    font-size: 11px;
    line-height: 1.4;
    color: var(--ds-text-muted);
}
.other {
    margin-top: 4px;
}
.whole {
    font-size: 0.55em;
    font-weight: 500;
    color: var(--ds-text-muted);
}
.is-warning .value,
.is-warning .note {
    color: var(--ds-warn-text);
}
.is-bad .value {
    color: var(--ds-danger-text);
}
.scale {
    position: relative;
    height: 5px;
    margin-top: 8px;
    border-radius: 999px;
    background: var(--ds-chart-track);
}
.reach {
    display: block;
    height: 100%;
    min-width: 3px;
    border-radius: 999px;
    background: var(--ds-chart-1);
}
.limit {
    position: absolute;
    inset-block: -2px;
    width: 2px;
    margin-inline-start: -1px;
    background: var(--ds-text-muted);
    box-shadow: 0 0 0 1px var(--ds-panel-bg);
}
.band {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 1px 10px;
    margin-top: 5px;
    font-size: 10.5px;
    color: var(--ds-text-muted);
}
.says {
    font-weight: 600;
}
.glyph {
    margin-inline-end: 3px;
}
.is-good .says {
    color: var(--ds-success-text);
}
.is-warning .says {
    color: var(--ds-warn-text);
}
.is-bad .says {
    color: var(--ds-danger-text);
}
.is-compact .value {
    --most: 20px;
}
/* B5-S03 §A: read from four metres. Labels at 30, nothing under 24. */
.is-tv .label {
    font-size: var(--tv-label, 30px);
    line-height: 1.2;
    letter-spacing: -0.012em;
}
.is-tv .glyph {
    margin-inline-end: 8px;
}
.is-tv .small,
.is-tv .band {
    font-size: 24px;
    line-height: 1.25;
}
.is-tv .value {
    --most: var(--tv-most, 92px);
    line-height: 1.08;
}
.is-tv :deep(.delta-chip) {
    font-size: 24px;
}
.is-tv .scale {
    height: 10px;
}
</style>
