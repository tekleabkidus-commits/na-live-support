<script setup lang="ts">
// The two pages about notices: mine, and what a role gets (B6-S12).
import { text, type Texts } from './screens';

defineProps<{ copy: Texts; active: 'mine' | 'roles'; both: boolean }>();
</script>

<template>
    <nav v-if="both" class="tabs" :aria-label="text(copy, 'tab.nav')">
        <a
            href="/admin/settings/notifications"
            :class="{ on: active === 'mine' }"
            :aria-current="active === 'mine' ? 'page' : undefined"
            >{{ text(copy, 'tab.mine') }}</a
        >
        <a
            href="/admin/settings/notifications/roles"
            :class="{ on: active === 'roles' }"
            :aria-current="active === 'roles' ? 'page' : undefined"
            data-testid="tab-roles"
            >{{ text(copy, 'tab.roles') }}</a
        >
    </nav>
</template>

<style>
/* The table both pages are made of. */
.nt-wrap {
    overflow-x: auto;
}
.nt {
    width: 100%;
    border-collapse: collapse;
}
.nt-cap,
.nt-sr {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
}
.nt th,
.nt td {
    padding: 6px 10px;
    border-block-end: 1px solid var(--ds-border-soft);
    text-align: start;
    vertical-align: middle;
}
.nt thead th {
    font-size: 12px;
    color: var(--ds-text-muted);
}
.nt tbody th {
    font-weight: 600;
    min-width: 210px;
}
</style>
