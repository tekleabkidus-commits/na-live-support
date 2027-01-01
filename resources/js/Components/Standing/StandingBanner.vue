<script setup lang="ts">
// Doc 01 §8/§13: how the company stands, above every page, full width and with no way to close
// it. `--standing-h` tells a page that fills the whole window how much room is left for it.
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

interface Standing {
    closed: string | null;
}

const page = usePage();
const standing = computed(() => page.props?.standing as Standing | undefined);
const text = computed(() => standing.value?.closed ?? '');

const bar = ref<HTMLElement | null>(null);
const room = (height: number): void =>
    document.documentElement.style.setProperty('--standing-h', `${height}px`);
const size = new ResizeObserver(() => room(bar.value?.offsetHeight ?? 0));
watch(
    bar,
    (now, before) => {
        if (before) size.unobserve(before);
        if (now) size.observe(now);
        else room(0);
    },
    { flush: 'post' },
);
onBeforeUnmount(() => size.disconnect());
</script>

<template>
    <!-- The live region is always there, so that a banner that appears later is read out. -->
    <div role="status" class="sticky top-0 z-40">
        <p
            v-if="text"
            ref="bar"
            data-testid="standing-banner"
            class="border-b px-4 py-2 text-sm font-semibold"
            :style="{
                background: 'var(--ds-warn-bg)',
                color: 'var(--ds-warn-text)',
                borderColor: 'var(--ds-warn-border)',
            }"
        >
            {{ text }}
        </p>
    </div>
</template>
