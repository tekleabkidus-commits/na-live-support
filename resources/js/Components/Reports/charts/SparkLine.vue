<script setup lang="ts">
import { computed } from 'vue';

// B5-A08: the shape of a number over the range, beside the number. It says nothing on its own, so it is not read aloud;
// the figures are in the chart and the table.
const props = withDefaults(
    defineProps<{
        values: (number | null)[];
        earlier?: (number | null)[];
        width?: number;
        height?: number;
        stroke?: number;
        ink?: string;
        wide?: boolean;
    }>(),
    {
        earlier: () => [],
        width: 60,
        height: 16,
        stroke: 1.5,
        ink: 'var(--ds-chart-1)',
    },
);

const bounds = computed(() => {
    const known = [...props.values, ...props.earlier].filter((one): one is number => one !== null);
    return known.length ? { low: Math.min(...known), high: Math.max(...known) } : null;
});
function path(values: (number | null)[]): string {
    const edge = bounds.value;
    if (!edge) return '';
    const room = props.height - props.stroke * 2;
    const x = (index: number): number =>
        values.length < 2
            ? props.width / 2
            : 1 + (index / (props.values.length - 1 || 1)) * (props.width - 2);
    const y = (value: number): number =>
        edge.high === edge.low
            ? props.height / 2
            : props.stroke + (1 - (value - edge.low) / (edge.high - edge.low)) * room;
    let out = '';
    let open = false;
    values.slice(0, props.values.length).forEach((value, index) => {
        if (value === null) {
            open = false;
            return;
        }
        const alone = !open && (values[index + 1] ?? null) === null;
        out += `${open ? 'L' : 'M'}${x(index).toFixed(1)},${y(value).toFixed(1)}`;
        if (alone) out += 'h0.01';
        open = true;
    });
    return out;
}
const now = computed(() => path(props.values));
const then = computed(() => path(props.earlier));
</script>

<template>
    <svg
        v-if="now"
        class="spark"
        :class="{ 'is-wide': wide }"
        :width="wide ? undefined : width"
        :height="height"
        :viewBox="`0 0 ${width} ${height}`"
        preserveAspectRatio="none"
        aria-hidden="true"
    >
        <path
            v-if="then"
            :d="then"
            stroke="var(--ds-chart-edge)"
            :stroke-width="stroke"
            stroke-dasharray="4 3"
        />
        <path :d="now" :stroke="ink" :stroke-width="stroke" />
    </svg>
</template>

<style scoped>
.spark {
    display: block;
    flex: none;
    overflow: visible;
    animation: spark-draw 0.5s ease-out;
}
.is-wide {
    width: 100%;
}
path {
    fill: none;
    stroke-linecap: round;
    stroke-linejoin: round;
    vector-effect: non-scaling-stroke;
}
@keyframes spark-draw {
    from {
        clip-path: inset(-4px 100% -4px 0);
    }
    to {
        clip-path: inset(-4px 0 -4px 0);
    }
}
/* B5-L10: without motion the line is there at once. */
@media (prefers-reduced-motion: reduce), print {
    .spark {
        animation: none;
    }
}
</style>
