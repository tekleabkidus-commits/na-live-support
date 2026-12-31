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
