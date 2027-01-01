<script setup lang="ts">
// E03 — the same menu twice (FR-27): buttons for direct mode, a numbered text for business mode.
// Neither is "the real one". The words are the customer's language, not the reader's, and the lines
// around the menu are the bot's own (AC-08).
import { computed } from 'vue';
import { shown, type BotLines, type Language, type MenuRow } from './menu';

const props = defineProps<{
    rows: MenuRow[];
    language: Language;
    lines: BotLines;
    t: Record<string, string>;
}>();

const filled = computed(() => props.rows.filter((r) => r.buttons.length));
const list = computed(() => filled.value.flatMap((r) => r.buttons.map((b) => b)));
// §14: numbers follow the menu language's own locale.
const digit = (n: number): string =>
    new Intl.NumberFormat(props.language === 'am' ? 'am-ET' : 'en').format(n);
const card = { borderColor: 'var(--ds-border)', background: 'var(--ds-panel-bg)' };
const screen = { borderColor: 'var(--ds-border)', background: 'var(--ds-inset-bg)' };
</script>

<template>
    <section
        data-frame="E03-buttons"
        role="group"
        :aria-label="t.preview_button_title"
        class="rounded-xl border p-4"
        :style="card"
    >
        <h2 class="text-sm font-semibold">{{ t.preview_button_title }}</h2>
        <p class="text-[11px]" :style="{ color: 'var(--ds-text-muted)' }">
            {{ t.preview_button_sub }}
        </p>
        <div :lang="language" class="mt-3 rounded-lg border p-3 text-xs" :style="screen">
            <p class="mb-2">{{ lines[language].above }}</p>
            <p v-if="!list.length" :style="{ color: 'var(--ds-text-secondary)' }">
                {{ t.preview_empty }}
            </p>
            <div
                v-for="row in filled"
                :key="row.uid"
                class="mt-1.5 grid gap-1.5"
                :style="{ gridTemplateColumns: `repeat(${row.buttons.length}, minmax(0, 1fr))` }"
            >
                <span
                    v-for="b in row.buttons"
                    :key="b.uid"
                    class="truncate rounded-md border px-2 py-1.5 text-center text-[11px] font-medium"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-panel-bg)',
                    }"
                    >{{ shown(b, language) }}</span
                >
            </div>
        </div>
    </section>

    <section
        data-frame="E03-text"
        role="group"
        :aria-label="t.preview_text_title"
        class="rounded-xl border p-4"
        :style="card"
    >
        <h2 class="text-sm font-semibold">{{ t.preview_text_title }}</h2>
        <p class="text-[11px]" :style="{ color: 'var(--ds-text-muted)' }">
            {{ t.preview_text_sub }}
        </p>
        <div :lang="language" class="mt-3 rounded-lg border p-3 text-xs leading-5" :style="screen">
            <p>{{ lines[language].above }}</p>
            <p v-if="!list.length" :style="{ color: 'var(--ds-text-secondary)' }">
                {{ t.preview_empty }}
            </p>
            <template v-else>
                <p v-for="(b, i) in list" :key="b.uid" class="break-words">
                    {{ digit(i + 1) }}. {{ shown(b, language) }}
                </p>
                <p class="mt-1" :style="{ color: 'var(--ds-text-secondary)' }">
                    {{ lines[language].below }}
                </p>
            </template>
        </div>
        <p class="mt-2 text-[11px]" :style="{ color: 'var(--ds-text-secondary)' }">
            {{ t.preview_text_note }}
        </p>
    </section>
</template>
