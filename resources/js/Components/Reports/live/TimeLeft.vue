<script setup lang="ts">
// B5-C04: the sign of a membership that ends by itself. Dashed all its life, amber for the last ten minutes.
import { computed } from 'vue';
import { useWords } from './words';

const props = defineProps<{ until: string; queue?: string; now: number }>();
const { say, time } = useWords();
const left = computed(() => Math.floor((new Date(props.until).getTime() - props.now) / 1000));
const label = computed(() =>
    left.value <= 0
        ? say('agents.temporary_ended', { queue: props.queue ?? '' })
        : say('agents.temporary', { queue: props.queue ?? '', time: time(left.value) }),
);
</script>

<template>
    <span class="lf-chip dashed" :class="{ warn: left <= 600 }" data-testid="temporary-chip">{{
        label
    }}</span>
</template>
