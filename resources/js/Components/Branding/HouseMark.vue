<script setup lang="ts">
// The company's mark at the start of every top bar (Doc 16 FR-01, B7-S18). It is read from what
// every page is given, so a bar needs to know nothing about looks. Before there is one, the name
// the bar was given stands there.
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import BrandMark from './BrandMark.vue';
import type { Facts } from './types';

defineProps<{ fallback: string }>();
const page = usePage();
const look = computed(() => (page.props.brand as Facts | null | undefined) ?? null);
</script>

<template>
    <a href="/" class="house-mark"
        ><BrandMark :look="look" :fallback="fallback" :height="26" still
    /></a>
</template>

<style>
.house-mark {
    display: inline-flex;
    align-items: center;
    min-width: 0;
    min-height: 44px;
    flex: 0 1 auto;
    color: var(--ds-text-primary);
    text-decoration: none;
}
@media (max-width: 639px) {
    .house-mark .bm {
        max-width: 112px;
    }
    .house-mark .bm img {
        max-width: 96px;
    }
}
</style>
