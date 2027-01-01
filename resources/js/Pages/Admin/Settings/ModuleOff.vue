<script setup lang="ts">
// Doc 16 FR-12: what a page of a module says while the module is off. An address somebody saved
// must not look like a broken page.
import { useBackofficeNav } from '@/Components/Backoffice/backofficeNav';
import { text, type Texts } from '@/Components/Settings/screens';

const props = defineProps<{ module: string; copy: Texts }>();
const { nav } = useBackofficeNav();
const t = (key: string): string => text(props.copy, key, { module: props.module });
</script>

<template>
    <main class="mo" data-testid="module-off">
        <span class="mo-i" aria-hidden="true">◼</span>
        <h1>{{ t('title') }}</h1>
        <p>{{ t('body') }}</p>
        <p class="mo-a">
            <a v-if="nav.stops" class="mo-b" href="/admin/settings/flags">{{ t('to_board') }}</a>
            <a class="mo-b" href="/">{{ t('to_start') }}</a>
        </p>
    </main>
</template>

<style scoped>
.mo {
    min-height: 100vh;
    display: grid;
    align-content: center;
    justify-items: center;
    gap: 10px;
    padding: 24px;
    text-align: center;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
    font-size: 14px;
    line-height: 1.55;
}
.mo h1 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
}
.mo p {
    margin: 0;
    max-width: 52ch;
    color: var(--ds-text-secondary);
}
.mo-i {
    font-size: 22px;
    color: var(--ds-text-muted);
}
.mo-a {
    display: flex;
    gap: 10px;
    margin-block-start: 8px !important;
    flex-wrap: wrap;
    justify-content: center;
}
.mo-b {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    padding: 0 16px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font-weight: 600;
    text-decoration: none;
}
.mo-b:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
</style>
