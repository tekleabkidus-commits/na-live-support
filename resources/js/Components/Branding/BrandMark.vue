<script setup lang="ts">
// Doc 16 FR-01: the company's logo wherever one belongs. Both files are in the page and the ground
// they stand on decides which is seen, so a change from light to dark needs no script. Without a
// logo the product's name stands there as text: a real fallback, not a gap (B7-S11 K06).
import type { Facts } from './types';

withDefaults(
    defineProps<{
        look: Facts | null;
        fallback?: string;
        height?: number;
        name?: boolean;
        still?: boolean;
    }>(),
    { fallback: '', height: 28, name: false, still: false },
);
</script>

<template>
    <span class="bm" data-testid="brand-mark">
        <template v-if="look?.logo">
            <img
                class="bm-l"
                :src="look.logo.light"
                :alt="look.product"
                :style="{ height: height + 'px' }"
            />
            <img
                class="bm-d"
                :src="look.logo.dark"
                :alt="look.product"
                :style="{ height: height + 'px' }"
            />
        </template>
        <!-- A long name is cut at the end and can be read whole by mouse, keyboard and screen reader (B7-S21 U02). -->
        <span
            v-if="!look?.logo || name"
            class="bm-t"
            :title="look?.product ?? fallback"
            :tabindex="still ? undefined : 0"
            >{{ look?.product ?? fallback }}</span
        >
    </span>
</template>

<style>
.bm {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    max-width: 210px;
}
.bm img {
    max-width: 160px;
    object-fit: contain;
    object-position: left center;
}
.bm .bm-d,
[data-theme='dark'] .bm .bm-l {
    display: none;
}
[data-theme='dark'] .bm .bm-d {
    display: block;
}
/* A light island inside a dark page, as in the previews of the editor. */
[data-theme='dark'] [data-theme='light'] .bm .bm-l {
    display: block;
}
[data-theme='dark'] [data-theme='light'] .bm .bm-d {
    display: none;
}
.bm-t {
    font-weight: 650;
    font-size: 14px;
    letter-spacing: -0.01em;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
</style>
