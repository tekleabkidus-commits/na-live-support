<script setup lang="ts">
// One color of the look: the browser's own picker and the six digits beside it, for people who have the
// color from a brand book. A half-typed value is kept in the field and not sent.
import { ref, watch } from 'vue';

const props = defineProps<{
    id: string;
    label: string;
    help?: string;
    value: string;
    locked: boolean;
    pick: string;
    standard?: string;
    standardLabel?: string;
}>();
const emit = defineEmits<{ set: [string] }>();
const typed = ref(props.value.toUpperCase());
watch(
    () => props.value,
    (value) => {
        if (typed.value.toLowerCase() !== value) typed.value = value.toUpperCase();
    },
);
function send(value: string): void {
    typed.value = value.toUpperCase();
    const whole = value.trim().replace(/^#?/, '#').toLowerCase();
    if (/^#[0-9a-f]{6}$/.test(whole)) emit('set', whole);
}
</script>

<template>
    <div class="br-color">
        <input
            type="color"
            :value="value"
            :disabled="locked"
            :aria-label="pick"
            :data-testid="'pick-' + id"
            @input="send(($event.target as HTMLInputElement).value)"
        />
        <label>
            <span class="br-label">{{ label }}</span>
            <input
                :value="typed"
                :readonly="locked"
                maxlength="7"
                spellcheck="false"
                :data-testid="'hex-' + id"
                @input="send(($event.target as HTMLInputElement).value)"
            />
        </label>
        <span class="set-muted">
            {{ help }}
            <button
                v-if="standard && standard !== value && !locked"
                type="button"
                class="set-link"
                @click="send(standard)"
            >
                {{ standardLabel }}
            </button>
        </span>
    </div>
</template>
