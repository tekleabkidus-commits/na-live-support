<script setup lang="ts">
// One text of the look in every language of the company, side by side and not behind tabs: an empty
// one is seen without being looked for (B7-S13 M02).
import type { Language, LangTexts } from './types';

withDefaults(
    defineProps<{
        id: string;
        label: string;
        help?: string;
        languages: Language[];
        values: LangTexts;
        most: number;
        locked: boolean;
        count?: string;
        lines?: number;
        bad?: string[];
    }>(),
    { help: '', count: '', lines: 1, bad: () => [] },
);
const emit = defineEmits<{ set: [string, string] }>();
const typed = (e: Event): string => (e.target as HTMLInputElement).value;
</script>

<template>
    <fieldset class="br-f" :data-testid="'field-' + id">
        <legend>{{ label }}</legend>
        <p v-if="help" class="set-muted">{{ help }}</p>
        <div class="br-langs">
            <label v-for="l in languages" :key="l.code" :lang="l.code">
                <span class="br-lang">{{ l.name }}</span>
                <textarea
                    v-if="lines > 1"
                    :id="`${id}-${l.code}`"
                    :rows="lines"
                    :value="values[l.code] ?? ''"
                    :maxlength="most"
                    :readonly="locked"
                    :aria-invalid="bad.includes(l.code) || undefined"
                    @input="emit('set', l.code, typed($event))"
                />
                <input
                    v-else
                    :id="`${id}-${l.code}`"
                    :value="values[l.code] ?? ''"
                    :maxlength="most"
                    :readonly="locked"
                    :aria-invalid="bad.includes(l.code) || undefined"
                    @input="emit('set', l.code, typed($event))"
                />
                <span v-if="count" class="set-muted">{{
                    count
                        .replace(':count', String([...(values[l.code] ?? '')].length))
                        .replace(':most', String(most))
                }}</span>
            </label>
        </div>
    </fieldset>
</template>
