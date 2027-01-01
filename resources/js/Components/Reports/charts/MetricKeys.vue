<script setup lang="ts">
import DeltaChip from '../DeltaChip.vue';
import FormulaButton from '../FormulaButton.vue';
import type { ChartCopy, Drill, Head } from '../types';
import FigureValue from './FigureValue.vue';
import SeriesMark from './SeriesMark.vue';
import { nameOf } from './words';

// The numbers a picture is made of, each with its sign and its own disclosure (B5-F06). It doubles as the legend.
defineProps<{
    heads: Head[];
    copy: ChartCopy;
    drill?: boolean;
    tv?: boolean;
    /** How the series looks in the picture; nothing where the picture does not tell the numbers apart. */
    marks?: 'line' | 'fill';
    solid?: boolean;
    figures?: boolean;
}>();
defineEmits<{ drill: [payload: Drill]; clock: [payload: { key: string }] }>();
</script>

<template>
    <ul class="metric-keys">
        <li v-for="(head, index) in heads" :key="head.key">
            <SeriesMark
                v-if="marks"
                :slot-index="index % 6"
                :as="marks"
                :dash="solid ? '' : undefined"
            />
            <span>{{ nameOf(head, heads) }}</span>
            <FormulaButton
                v-if="!tv"
                :formula="head.formula"
                :copy="copy"
                @clock="$emit('clock', $event)"
            />
            <template v-if="figures">
                <strong
                    ><FigureValue
                        :head="head"
                        :cell="head.total"
                        :copy="copy"
                        :drill="drill"
                        @drill="$emit('drill', $event)"
                /></strong>
                <DeltaChip :delta="head.delta" :copy="copy" />
            </template>
        </li>
    </ul>
</template>

<style scoped>
.metric-keys {
    display: flex;
    flex-wrap: wrap;
    gap: 5px 16px;
    margin: 0 0 8px;
    padding: 0;
    list-style: none;
    font-size: 11px;
    color: var(--ds-text-secondary);
}
li {
    min-height: 20px; /* with the gap 24 from one line to the next (WCAG 2.5.8) */
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
strong {
    margin-inline-start: 5px; /* 24 from the middle of the question mark to the middle of the number */
    font-weight: 600;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
    color: var(--ds-text-primary);
}
strong :deep(.rc-open) {
    min-width: 14px; /* a lone 0 can be hit too */
}
</style>
