<script setup lang="ts">
import { computed } from 'vue';
import { DASHES, markPath } from './marks';

// What a series looks like, beside its name: the marker, and on request its pattern or its line.
const props = withDefaults(
    defineProps<{
        slotIndex: number;
        as?: 'mark' | 'fill' | 'line';
        earlier?: boolean;
        dash?: string;
    }>(),
    { as: 'mark', earlier: false, dash: undefined },
);

const wide = computed(() => (props.as === 'line' ? 24 : 10));
const path = computed(() => markPath(props.slotIndex, wide.value / 2, 6, 3.6));
const ink = computed(() =>
    props.earlier ? 'var(--ds-chart-edge)' : `var(--ds-chart-${props.slotIndex + 1})`,
);
const pale = computed(() => props.earlier || props.slotIndex > 2);
</script>

<template>
    <span class="series-mark" aria-hidden="true">
        <span v-if="as === 'fill'" class="swatch" :class="`rc-fill-${slotIndex}`"></span>
        <svg :width="wide" height="12" :viewBox="`0 0 ${wide} 12`">
            <line
                v-if="as === 'line'"
                x1="0"
                :x2="wide"
                y1="6"
                y2="6"
                :stroke="ink"
                stroke-width="2"
                :stroke-dasharray="dash ?? (earlier ? '5 3' : DASHES[slotIndex])"
            />
            <path
                v-if="!(as === 'line' && earlier)"
                :d="path"
                :fill="earlier ? 'var(--ds-panel-bg)' : ink"
                :stroke="pale ? 'var(--ds-chart-edge)' : ink"
                stroke-width="1"
            />
        </svg>
    </span>
</template>

<style scoped>
.series-mark {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex: none;
}
.swatch {
    width: 22px;
    height: 12px;
    border-radius: 2px;
}
svg {
    display: block;
}
</style>
