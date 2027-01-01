<script setup lang="ts">
// Doc 16 AC-10, B6-S16: the one-press way to every stop, in every top bar. It is a plain link,
// so it works when a script of the page does not. With something stopped it says how many.
import { useBackofficeNav } from './backofficeNav';

defineProps<{
    /** For a page without a top bar of its own: the button in a line at the end of the page's top. */
    strip?: boolean;
}>();
const { nav } = useBackofficeNav();
</script>

<template>
    <a
        v-if="nav.stops"
        :href="nav.stops.href"
        class="stop-btn"
        :class="{ on: nav.stops.active > 0, strip }"
        :aria-label="nav.stops.active_label ?? nav.stops.label"
        data-testid="stop-controls"
    >
        <span aria-hidden="true">◼</span>
        <span class="stop-btn-t">{{ nav.stops.active_label ?? nav.stops.label }}</span>
    </a>
</template>

<style scoped>
.stop-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 30px;
    padding: 0 10px;
    border-radius: 6px;
    border: 1px solid var(--ds-danger-border);
    color: var(--ds-danger-text);
    background: var(--ds-panel-bg);
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
    text-decoration: none;
}
.stop-btn.strip {
    display: flex;
    width: fit-content;
    margin-block-start: 10px;
    margin-inline: auto 16px;
}
.stop-btn.on {
    background: var(--ds-danger-bg);
}
.stop-btn:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
@media (max-width: 639px) {
    .stop-btn {
        min-height: 44px;
        min-width: 44px;
        justify-content: center;
    }
    .stop-btn-t {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }
}
</style>
