<script setup lang="ts">
import type { ChartCopy } from '../types';

// B5-G11, SEC-06: a small lock beside money, with what it means for whoever hears or hovers it.
defineProps<{ copy: ChartCopy }>();
</script>

<template>
    <span class="spend" role="img" :aria-label="copy.spend" :title="copy.spend">
        <svg viewBox="0 0 12 12" width="11" height="11" aria-hidden="true">
            <rect x="2" y="5.2" width="8" height="5.6" rx="1.2" fill="currentColor" />
            <path
                d="M4 5.2V3.8a2 2 0 0 1 4 0v1.4"
                fill="none"
                stroke="currentColor"
                stroke-width="1.3"
            />
        </svg>
    </span>
</template>

<style scoped>
.spend {
    display: inline-flex;
    flex: none;
    align-items: center;
    color: var(--ds-text-muted);
}
</style>
