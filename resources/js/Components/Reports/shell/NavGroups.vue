<script setup lang="ts">
// The menu itself, once: beside the page on a wide screen, inside the drawer on a phone.
import type { ReportNav } from './nav';

defineProps<{ groups: NonNullable<ReportNav['groups']>; active: string }>();

// B5-S04 draws a glyph before the supervision rows; the families have none.
const GLYPHS: Record<string, string> = {
    live: '◉',
    rescue: '⚑',
    organization: '⌗',
    home: '▤',
    dashboards: '◫',
    exports: '⇩',
    schedules: '⧖',
};
</script>

<template>
    <div v-for="group in groups" :key="group.key" class="rp-nav-group">
        <p :id="'rp-nav-' + group.key" class="rp-nav-h">{{ group.label }}</p>
        <ul :aria-labelledby="'rp-nav-' + group.key">
            <li v-for="link in group.links" :key="link.key">
                <a
                    :href="link.href"
                    class="rp-nav-a"
                    :class="{ on: active === link.key }"
                    :aria-current="active === link.key ? 'page' : undefined"
                    :data-testid="'reports-nav-' + link.key"
                >
                    <span v-if="GLYPHS[link.key]" class="rp-nav-g" aria-hidden="true">{{
                        GLYPHS[link.key]
                    }}</span>
                    <span class="rp-nav-t">{{ link.label }}</span>
                </a>
            </li>
        </ul>
    </div>
</template>
