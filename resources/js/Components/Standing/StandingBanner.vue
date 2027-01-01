<script setup lang="ts">
// Doc 01 §8/§13: how the company stands, above every page, full width and with no way to close
// it. `--standing-h` tells a page that fills the whole window how much room is left for it.
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { readOnlySeen } from '../../lib/standing';

interface Standing {
    closed: string | null;
    read_only: boolean;
    read_only_text: string;
}

const page = usePage();
const standing = computed(() => page.props?.standing as Standing | undefined);
const text = computed(() => {
    if (standing.value?.closed) return standing.value.closed;
    return (readOnlySeen.value ?? standing.value?.read_only) ? standing.value?.read_only_text : '';
});
watch(standing, () => (readOnlySeen.value = null)); // a fresh page knows best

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
    <div aria-live="polite" aria-atomic="true" class="sticky top-0 z-40">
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
