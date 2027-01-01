<script setup lang="ts">
// PDF, Excel or CSV: three buttons that are one choice (B5-I01, B5-I07).
import { FORMATS, type Format } from './exports';
import type { Say } from '../shell/words';

defineProps<{ say: Say; label: string }>();
const format = defineModel<Format>({ required: true });
</script>

<template>
    <div class="rx-formats" role="radiogroup" :aria-label="label">
        <label v-for="one in FORMATS" :key="one" class="rx-format" :class="{ on: format === one }">
            <input
                v-model="format"
                type="radio"
                class="sr-only"
                :value="one"
                :data-testid="'format-' + one"
            />
            {{ say('dialog.format_name.' + one) }}
        </label>
    </div>
</template>
