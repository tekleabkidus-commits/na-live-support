<script setup lang="ts">
import { text, type Texts } from './screens';

defineProps<{ copy: Texts; active: 'texts' | 'languages' }>();
</script>

<template>
    <nav class="tabs" :aria-label="text(copy, 'title')">
        <a
            href="/admin/settings/texts"
            :class="{ on: active === 'texts' }"
            :aria-current="active === 'texts' ? 'page' : undefined"
            >{{ text(copy, 'tab.texts') }}</a
        >
        <a
            href="/admin/settings/languages"
            :class="{ on: active === 'languages' }"
            :aria-current="active === 'languages' ? 'page' : undefined"
            >{{ text(copy, 'tab.languages') }}</a
        >
    </nav>
</template>

<style>
.tabs {
    display: flex;
    gap: 4px;
    border-block-end: 1px solid var(--ds-border);
}
.tabs a,
.tabs button {
    padding: 8px 12px;
    border: 0;
    border-block-end: 2px solid transparent;
    background: none;
    font: inherit;
    font-weight: 600;
    color: var(--ds-text-muted);
    text-decoration: none;
    cursor: pointer;
}
.tabs .on {
    color: var(--ds-text-primary);
    border-color: var(--ds-accent);
}
</style>
