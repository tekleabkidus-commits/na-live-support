<script setup lang="ts">
// A button that opens a small panel with a search field; Escape or a press elsewhere closes it.
import { nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue';

defineProps<{ label: string; value: string; chosen?: boolean; testid: string }>();
const emit = defineEmits<{ open: [] }>();
const open = ref(false);
const root = ref<HTMLElement | null>(null);
const button = ref<HTMLButtonElement | null>(null);
const id = useId();

async function toggle(): Promise<void> {
    open.value = !open.value;
    if (!open.value) return;
    emit('open');
    await nextTick();
    root.value?.querySelector<HTMLInputElement>('.au-pop input')?.focus();
}
function close(): void {
    if (!open.value) return;
    open.value = false;
    button.value?.focus();
}
function outside(event: MouseEvent): void {
    if (!root.value?.contains(event.target as Node)) open.value = false;
}
onMounted(() => document.addEventListener('mousedown', outside));
onBeforeUnmount(() => document.removeEventListener('mousedown', outside));
</script>

<template>
    <div ref="root" class="au-field au-picker" @keydown.esc.stop="close">
        <span :id="id">{{ label }}</span>
        <button
            ref="button"
            type="button"
            class="bo-sel"
            :class="{ on: chosen }"
            :aria-expanded="open"
            :aria-describedby="id"
            :data-testid="testid"
            @click="toggle"
        >
            {{ value }} <span aria-hidden="true">▾</span>
        </button>
        <div v-if="open" class="au-pop"><slot :close="close" /></div>
    </div>
</template>
