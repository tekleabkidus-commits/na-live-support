<script setup lang="ts">
// B5-A14, B5-K01: the sign that separates a live number from a counted one. It changes with the truth behind it: a stale
// or a polled number never keeps the green dot. The words come from the page.
withDefaults(
    defineProps<{ label: string; state?: 'live' | 'stale' | 'polling'; bare?: boolean }>(),
    { state: 'live' },
);
</script>

<template>
    <span class="live-mark" :class="[`is-${state}`, { 'is-bare': bare }]">
        <span class="dot" aria-hidden="true"></span>
        <span class="word" :class="{ 'sr-only': bare }">{{ label }}</span>
    </span>
</template>

<style scoped>
.live-mark {
    display: inline-flex;
    align-items: center;
    flex: none;
    gap: 5px;
    border: 1px solid var(--ds-border);
    border-radius: 999px;
    padding: 2px 8px;
    position: relative;
    background: var(--ds-panel-bg);
    color: var(--ds-text-secondary);
}
.is-bare {
    border: 0;
    padding: 0;
    background: none;
}
.dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--ds-health-healthy);
    animation: live-pulse 2s ease-in-out infinite;
}
.is-stale .dot,
.is-polling .dot {
    background: transparent;
    box-shadow: inset 0 0 0 1.5px var(--ds-text-muted);
    animation: none;
}
.word {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 9.5px;
    letter-spacing: 0.08em;
}
@keyframes live-pulse {
    50% {
        opacity: 0.35;
        transform: scale(0.8);
    }
}
/* Addendum §C: the pulse becomes a still ring with the same meaning. */
@media (prefers-reduced-motion: reduce) {
    .is-live .dot {
        animation: none;
        box-shadow: 0 0 0 2px color-mix(in srgb, var(--ds-health-healthy) 35%, transparent);
    }
}
</style>
