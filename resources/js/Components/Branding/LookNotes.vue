<script setup lang="ts">
// Two notes over any page: "the colors just changed, your work is untouched" (B7-S18 R06), and for
// admins only "the look cannot be loaded" (B7-S21 U01).
import { ref } from 'vue';

defineProps<{ swap: string; ok: string; away: { text: string; since: string } | null }>();
defineEmits<{ ok: [] }>();
const read = ref(false);
</script>

<template>
    <div v-if="swap || (away && !read)" class="look-notes">
        <div v-if="swap" class="look-note" role="status" data-testid="look-swapped">
            <span aria-hidden="true">◆</span>
            <span>{{ swap }}</span>
            <button type="button" @click="$emit('ok')">{{ ok }}</button>
        </div>
        <div v-if="away && !read" class="look-note" role="status" data-testid="look-away">
            <span aria-hidden="true">◈</span>
            <span
                >{{ away.text }} <b>{{ away.since }}</b></span
            >
            <button type="button" @click="read = true">{{ ok }}</button>
        </div>
    </div>
</template>

<style>
.look-notes {
    position: fixed;
    inset-inline-end: 16px;
    inset-block-end: 16px;
    z-index: 900;
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-width: min(440px, calc(100vw - 32px));
}
.look-note {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 14px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 11px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    box-shadow: 0 8px 28px rgb(0 0 0 / 16%);
    font-size: 13px;
    line-height: 1.5;
}
.look-note button {
    min-height: 32px;
    padding: 0 12px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 7px;
    background: var(--ds-panel-bg);
    color: inherit;
    font: inherit;
    font-weight: 600;
    cursor: pointer;
}
.look-note button:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
</style>
