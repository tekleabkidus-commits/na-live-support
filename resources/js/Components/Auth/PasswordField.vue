<script setup lang="ts">
// The §9 password field: visibility toggle, optional strength meter
// (Doc 02 §9, §13; FR-16's "live policy validation + strength meter").
//
// STRENGTH IS TEXT, NOT COLOR (§13): the meter renders the localized label the
// parent computed — a colored bar may accompany it later with the designed
// screens, but the accessible signal ships first and never regresses. The
// meter is optional because the LOGIN card must not have one: §9 attaches the
// meter to password-SETTING contexts, and grading a password someone is merely
// entering would leak nothing useful and annoy everyone.
//
// The toggle is a button, not an icon div: keyboard-operable (§13), labelled
// from props (N-03), and it never moves focus off the input.
import { ref } from 'vue';
import '../../../css/door.css';

defineProps<{
    inputId: string;
    label: string;
    modelValue: string;
    autocomplete: string;
    showLabel: string;
    hideLabel: string;
    describedBy?: string;
    meterId?: string;
    meterText?: string | null;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: string];
}>();

const visible = ref(false);

function onInput(event: Event): void {
    emit('update:modelValue', (event.target as HTMLInputElement).value);
}
</script>

<template>
    <div>
        <label class="door-label" :for="inputId">{{ label }}</label>
        <div class="relative">
            <input
                :id="inputId"
                :value="modelValue"
                :type="visible ? 'text' : 'password'"
                :autocomplete="autocomplete"
                required
                :aria-describedby="
                    [describedBy, meterText ? meterId : undefined].filter(Boolean).join(' ') ||
                    undefined
                "
                class="door-input pe-16"
                @input="onInput"
            />
            <button
                type="button"
                data-testid="password-toggle"
                class="toggle"
                :aria-label="visible ? hideLabel : showLabel"
                :aria-pressed="visible"
                @click="visible = !visible"
            >
                {{ visible ? hideLabel : showLabel }}
            </button>
        </div>
        <p
            v-if="meterText"
            :id="meterId"
            data-testid="strength-meter"
            class="door-hint"
            aria-live="polite"
        >
            {{ meterText }}
        </p>
    </div>
</template>

<style scoped>
.toggle {
    position: absolute;
    inset-block: 0;
    inset-inline-end: 0;
    min-width: 44px;
    min-height: 44px;
    padding: 0 12px;
    border: 0;
    background: none;
    color: var(--ds-text-secondary);
    font-size: 12px;
    cursor: pointer;
}
.toggle:hover {
    color: var(--ds-text-primary);
}
</style>
