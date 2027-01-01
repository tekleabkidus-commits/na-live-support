<script setup lang="ts">
// Which bot this page is about (Doc 05 FR-27/FR-28: menus and messages belong to one bot). One bot
// needs no choice; none at all shows the way to the first one (§8, frame A07).
import type { BotChoice } from './designer';

defineProps<{
    page: 'menu' | 'templates' | 'health';
    bots: BotChoice[];
    current: string | null;
    words: Record<string, string>;
}>();
</script>

<template>
    <section
        v-if="current === null"
        data-frame="A07"
        class="mt-6 max-w-[1100px] rounded-xl border border-dashed p-8 text-center"
        :style="{ borderColor: 'var(--ds-border-strong)', background: 'var(--ds-panel-soft)' }"
    >
        <h2 class="text-sm font-semibold">{{ words.none_title }}</h2>
        <p class="mx-auto mt-1 max-w-md text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
            {{ words.none_body }}
        </p>
        <a
            href="/admin/telegram/bots"
            data-action="open-bots"
            class="mt-3 inline-flex min-h-[44px] items-center rounded-lg px-4 text-sm font-semibold"
            :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
            >{{ words.none_action }}</a
        >
    </section>
    <nav
        v-else-if="bots.length > 1"
        data-testid="bot-picker"
        :aria-label="words.choose_bot"
        class="mt-3 flex flex-wrap gap-2"
    >
        <a
            v-for="b in bots"
            :key="b.id"
            :href="`/admin/telegram/${page}/${b.id}`"
            :aria-current="b.id === current ? 'true' : undefined"
            :data-bot="b.username"
            class="inline-flex min-h-[44px] items-center rounded-full border px-4 text-xs font-medium"
            :style="{
                borderColor: b.id === current ? 'var(--ds-accent)' : 'var(--ds-border-strong)',
                borderWidth: b.id === current ? '2px' : '1px',
                background: 'var(--ds-panel-bg)',
                color: 'var(--ds-text-primary)',
            }"
            >@{{ b.username }}</a
        >
    </nav>
</template>
