<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { formatBucket, formatTick, zoneName } from '../format';
import type { ChartCopy, Drill, Panel, Series } from '../types';
import { usePoints, useWidth } from './points';
import PointTip, { type TipLine } from './PointTip.vue';
import { spread } from './scale';
import { written } from './words';

// B5-S06 §B: one row per connection, one block per step. A block says only what is certain: up the whole time, down for a
// part of it, down the whole time, or not known. Height and pattern say it too, not the colour alone.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    timezone: string;
    title: string;
    brief?: boolean;
    drill?: boolean;
}>();
const emit = defineEmits<{ drill: [payload: Drill] }>();

const root = ref<HTMLElement | null>(null);
const track = ref<HTMLElement | null>(null);
const width = useWidth(root);

const head = computed(() => props.panel.metrics?.[0]);
const buckets = computed(() => props.panel.buckets ?? []);
const count = computed(() => buckets.value.length);
const grain = computed(() => props.panel.grain ?? 'day');
const series = computed(() => props.panel.series ?? []);

type State = 'up' | 'part' | 'down' | 'unknown';
function stateOf(value: number | null | undefined): State {
    if (value === null || value === undefined) return 'unknown';
    if (value >= 100) return 'up';
    return value <= 0 ? 'down' : 'part';
}
const states: State[] = ['up', 'part', 'down', 'unknown'];
const seen = computed(() => {
    const all = new Set(
        series.value.flatMap((one) => buckets.value.map((_, index) => stateOf(one.values[index]))),
    );
    return states.filter((state) => all.has(state));
});

const names = computed(() => (props.brief ? 0 : Math.min(150, width.value * 0.3)));
const { index, pinned, move, leave, press, key, focus, close } = usePoints(
    root,
    count,
    (x) => Math.floor((x / (track.value?.clientWidth ?? 1)) * count.value),
    () => {
        if (props.drill)
            void nextTick(() => root.value?.querySelector<HTMLElement>('.rc-open')?.focus());
    },
);
const word = (one: Series, at: number): string =>
    props.copy[`strip_${stateOf(one.values[at])}`] ?? '';
const label = (at: number): string => {
    const bucket = buckets.value[at];
    return bucket ? formatBucket(bucket, grain.value, props.timezone, props.copy.locale) : '';
};
const tip = computed(() => {
    const at = index.value;
    const metric = head.value;
    if (at === null || !metric) return null;
    const dimension = props.panel.by[0];
    return {
        title: label(at),
        x: ((at + 0.5) / Math.max(1, count.value)) * (width.value - names.value),
        lines: series.value.map<TipLine>((one) => ({
            key: one.id,
            name: one.label,
            note: word(one, at),
            head: metric,
            cell: { value: one.values[at] ?? null, n: one.counts[at] ?? 0 },
            group: dimension && one.group !== undefined ? { [dimension]: one.group } : undefined,
            at: buckets.value[at]?.at,
        })),
    };
});
const spoken = computed(() => {
    const at = index.value ?? count.value - 1;
    const said = series.value.map((one) => {
        const value = one.values[at] ?? null;
        const figure =
            value === null || !head.value ? '' : ` (${written(head.value, value, props.copy)})`;
        return `${one.label}: ${word(one, at)}${figure}`;
    });
    return `${label(at)}. ${said.join('; ')}`;
});
const ticks = computed(() =>
    spread(count.value, width.value < 480 ? 2 : 3).map((at, place, all) => ({
        text:
            formatTick(buckets.value[at]!, grain.value, props.timezone, props.copy.locale) +
            (grain.value === 'hour' && place === all.length - 1
                ? ` ${zoneName(props.timezone, buckets.value[at]!.at)}`
                : ''),
        key: at,
    })),
);
</script>

<template>
    <div ref="root" class="strip" :class="{ 'is-brief': brief }">
        <div class="rows">
            <div v-for="one in series" :key="one.id" class="row">
                <span
                    class="name"
                    :style="brief ? undefined : { width: `${names}px` }"
                    :title="one.label"
                    >{{ one.label }}
                    <span v-if="one.deleted" class="rc-chip">{{ copy.deleted }}</span></span
                >
                <span class="blocks" :class="{ 'is-dense': count > 40 }" aria-hidden="true">
                    <span
                        v-for="(_, at) in buckets"
                        :key="at"
                        class="block"
                        :class="[`is-${stateOf(one.values[at])}`, { 'is-here': index === at }]"
                    ></span>
                </span>
            </div>
            <div
                ref="track"
                class="reader"
                role="slider"
                tabindex="0"
                :style="{ insetInlineStart: `${names}px` }"
                :aria-label="`${title}. ${copy.read_points}`"
                :aria-description="copy.read_help"
                aria-valuemin="1"
                :aria-valuemax="Math.max(1, count)"
                :aria-valuenow="(index ?? count - 1) + 1"
                :aria-valuetext="spoken"
                @pointermove="move"
                @pointerleave="leave"
                @click="press"
                @keydown="key"
                @focus="focus"
            ></div>
        </div>
        <div class="axis" :style="{ marginInlineStart: `${names}px` }" aria-hidden="true">
            <span v-for="tick in ticks" :key="tick.key">{{ tick.text }}</span>
        </div>
        <div v-if="tip" class="tip" :style="{ insetInlineStart: `${names}px` }">
            <PointTip
                :title="tip.title"
                :lines="tip.lines"
                :copy="copy"
                :x="tip.x"
                :width="width - names"
                :pinned="pinned"
                :drill="drill"
                @drill="emit('drill', $event)"
                @close="close"
                @keydown.esc.stop="
                    track?.focus();
                    close();
                "
            />
        </div>
        <ul class="rc-legend">
            <li v-for="state in seen" :key="state">
                <span class="block key" :class="`is-${state}`" aria-hidden="true"></span
                >{{ copy[`strip_${state}`] }}
            </li>
        </ul>
    </div>
</template>

<style scoped>
.strip {
    position: relative;
    min-width: 0;
}
.rows {
    position: relative;
    display: grid;
    gap: 8px;
}
.row {
    display: flex;
    align-items: center;
    min-height: 16px;
}
.is-brief .row {
    display: grid;
    gap: 5px;
}
.name {
    flex: none;
    padding-inline-end: 8px;
    box-sizing: border-box;
    font-size: 11.5px;
    color: var(--ds-text-secondary);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.blocks {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: flex-end;
    gap: 2px;
    height: 16px;
}
.blocks.is-dense {
    gap: 1px;
}
.block {
    flex: 1;
    min-width: 0;
    height: 14px;
    border-radius: 1px;
}
.block.is-up {
    background: var(--ds-health-healthy);
}
.block.is-part {
    height: 10px;
    background: repeating-linear-gradient(
        45deg,
        var(--ds-health-degraded) 0 4px,
        color-mix(in srgb, var(--ds-health-degraded) 62%, var(--ds-text-ink)) 4px 6px
    );
}
.block.is-down {
    height: 5px;
    background: var(--ds-health-down);
}
.block.is-unknown {
    height: 14px;
    background: none;
    box-shadow: inset 0 0 0 1px var(--ds-border-strong);
}
.block.is-here {
    outline: 1.5px solid var(--ds-text-ink);
    outline-offset: 1px;
}
.block.key {
    flex: none;
    align-self: center;
    width: 12px;
}
.reader {
    position: absolute;
    inset-block: -4px;
    inset-inline-end: 0;
    border-radius: 4px;
    cursor: crosshair;
    touch-action: pan-y;
}
.reader:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 1px;
}
.axis {
    display: flex;
    justify-content: space-between;
    margin-top: 6px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    color: var(--ds-text-faint);
}
.tip {
    position: absolute;
    inset-inline-end: 0;
    top: 100%;
    height: 0;
    z-index: 3;
}
</style>
