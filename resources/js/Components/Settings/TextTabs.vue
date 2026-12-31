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
