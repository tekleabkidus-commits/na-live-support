<script setup lang="ts">
import { computed } from 'vue';
import type { ChartCopy, Drill, Head, Panel, Series } from '../types';
import LinePlot from './LinePlot.vue';
import MetricKeys from './MetricKeys.vue';
import { nameOf } from './words';

// Two units on one axis mislead, so numbers of different units stand in plots of their own, side by side over the same
// time (the honest triad, BR-05).
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    timezone: string;
    title: string;
    brief?: boolean;
    tv?: boolean;
    drill?: boolean;
    height?: number;
}>();
defineEmits<{ drill: [payload: Drill]; clock: [payload: { key: string }] }>();

const plots = computed<{ id: string; heads: Head[]; series: Series[] }[]>(() => {
    const heads = props.panel.metrics ?? [];
    const series = props.panel.series ?? [];
    const units = new Set(heads.map((head) => head.unit));
    if (units.size < 2) return [{ id: 'all', heads, series }];
    return heads.map((head) => ({
        id: head.key,
        heads: [head],
        series: series.filter((one) => one.metric === head.key),
    }));
});
const split = computed(() => plots.value.length > 1);
</script>

<template>
    <div class="line-chart" :class="{ 'is-split': split }">
        <div v-for="plot in plots" :key="plot.id" class="plot">
            <MetricKeys
                v-if="split"
                :heads="plot.heads"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                figures
                @drill="$emit('drill', $event)"
                @clock="$emit('clock', $event)"
            />
            <!-- an axis without a line would look like a line at zero (B5-F10) -->
            <p
                v-if="
                    split && !plot.series.some((one) => one.values.some((value) => value !== null))
                "
                class="nothing"
            >
                {{ copy.empty_title }}
            </p>
            <LinePlot
                v-else
                :heads="plot.heads"
                :series="plot.series"
                :buckets="panel.buckets ?? []"
                :grain="panel.grain ?? 'day'"
                :copy="copy"
                :timezone="timezone"
                :dimension="panel.by[0]"
                :range="panel.range"
                :before="panel.before"
                :title="split && plot.heads[0] ? nameOf(plot.heads[0], plot.heads) : title"
                :height="height ?? (split && !brief ? 150 : undefined)"
                :brief="brief"
                :big="tv"
                :drill="drill"
                @drill="$emit('drill', $event)"
            />
        </div>
    </div>
</template>

<style scoped>
.nothing {
    display: grid;
    place-items: center;
    min-height: 96px;
    margin: 0;
    font-size: 12.5px;
    font-weight: 600;
    color: var(--ds-text-secondary);
}
.is-split {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
    gap: 14px 20px;
}
.plot {
    min-width: 0;
}
</style>
