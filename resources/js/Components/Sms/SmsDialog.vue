<script setup lang="ts">
// A question before a step that cannot be taken back quietly: focus goes in, stays in, and returns where it was.
import { onMounted, onUnmounted, ref } from 'vue';

defineProps<{ title: string; confirm: string; cancel: string; danger?: boolean; busy?: boolean }>();
const emit = defineEmits<{ confirm: []; cancel: [] }>();
const box = ref<HTMLElement | null>(null);
const opener = document.activeElement as HTMLElement | null;

onMounted(() => box.value?.focus());
onUnmounted(() => opener?.focus());

function keepInside(e: KeyboardEvent): void {
    const stops = [...(box.value?.querySelectorAll<HTMLElement>('button:not([disabled])') ?? [])];
    const first = stops[0];
    const last = stops.at(-1);
    const at = document.activeElement;
    if (e.shiftKey && (at === first || at === box.value)) last?.focus();
    else if (!e.shiftKey && at === last) first?.focus();
    else return;
    e.preventDefault();
}
</script>

<template>
    <div class="bo-scrim" @click.self="emit('cancel')">
        <div
            ref="box"
            class="bo-dlg"
            role="dialog"
            aria-modal="true"
            aria-labelledby="sms-dialog-title"
            tabindex="-1"
            data-testid="sms-dialog"
            @keydown.esc="emit('cancel')"
            @keydown.tab="keepInside"
        >
            <h3 id="sms-dialog-title" class="dt">{{ title }}</h3>
            <div class="db"><slot /></div>
            <div class="df">
                <button type="button" class="sms-btn" @click="emit('cancel')">{{ cancel }}</button>
                <button
                    type="button"
                    class="sms-btn"
                    :class="danger ? 'sms-btn-danger' : 'sms-btn-primary'"
                    :disabled="busy"
                    data-testid="sms-dialog-confirm"
                    @click="emit('confirm')"
                >
                    {{ confirm }}
                </button>
            </div>
        </div>
    </div>
</template>
