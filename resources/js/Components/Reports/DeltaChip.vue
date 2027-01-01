<script setup lang="ts">
import { computed } from 'vue';
import { deltaWords, formatDelta } from './format';
import type { ChartCopy, Delta } from './types';

// B5-A09: sign, arrow and colour together, and the same in words for a reader who sees none of them.
const props = defineProps<{ delta: Delta | null | undefined; copy: ChartCopy; plain?: boolean }>();

const text = computed(() => formatDelta(props.delta, props.copy));
const words = computed(() => deltaWords(props.delta, props.copy));
</script>

<template>
    <span
        v-if="text"
        class="delta-chip"
        :class="[`is-${delta?.tone ?? 'neutral'}`, { 'is-plain': plain }]"
        :title="words"
    >
        <span aria-hidden="true">{{ text }}</span>
        <span class="sr-only">{{ words }}</span>
    </span>
</template>

<style scoped>
.delta-chip {
    display: inline-flex;
    align-items: center;
    flex: none;
    font-size: 0.6875rem;
    font-weight: 600;
    line-height: 1.45;
    padding: 1px 7px;
    border-radius: 999px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
    position: relative;
}
.is-good {
    background: var(--ds-success-bg);
    color: var(--ds-success-text);
}
.is-bad {
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.is-neutral {
    background: var(--ds-status-closed-bg);
    color: var(--ds-status-closed-fg);
}
/* Under a number in a table a pill in every cell would shout. */
.is-plain {
    background: none;
    padding: 0;
    font-size: 0.65625rem;
}
</style>
