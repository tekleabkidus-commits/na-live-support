<script setup lang="ts">
// The dialog of the Telegram editors (§13): takes the focus, keeps Tab inside, closes on Escape
// and gives the focus back to the button that opened it.
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

defineProps<{
    title: string;
    cancel: string;
    confirm: string;
    action: string;
    disabled?: boolean;
    problem?: string;
}>();
const emit = defineEmits<{ confirm: []; cancel: [] }>();

const panel = ref<HTMLElement | null>(null);
const FOCUSABLE =
    'input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])';
const opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
onMounted(() => nextTick(() => panel.value?.querySelector<HTMLElement>(FOCUSABLE)?.focus()));
onBeforeUnmount(() => opener?.focus());

function trapTab(event: KeyboardEvent): void {
    const items = [...(panel.value?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? [])];
    const edge = event.shiftKey ? items[0] : items[items.length - 1];
    if (document.activeElement !== edge) return;
    event.preventDefault();
    (event.shiftKey ? items[items.length - 1] : items[0])?.focus();
}
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        style="background: rgba(0, 0, 0, 0.4)"
        @keydown.esc="emit('cancel')"
        @keydown.tab="trapTab"
    >
        <form
            ref="panel"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tg-dialog-title"
            class="max-h-full w-full max-w-md overflow-y-auto rounded-xl border p-5"
            :style="{
                background: 'var(--ds-panel-bg)',
                borderColor: 'var(--ds-border-strong)',
                color: 'var(--ds-text-primary)',
            }"
            @submit.prevent="disabled || emit('confirm')"
        >
            <h2 id="tg-dialog-title" class="text-base font-semibold">{{ title }}</h2>
            <slot />
            <p
                v-if="problem"
                role="alert"
                data-testid="dialog-problem"
                class="mt-3 text-sm"
                :style="{ color: 'var(--ds-danger-text)' }"
            >
                {{ problem }}
            </p>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    data-action="cancel"
                    class="min-h-[44px] rounded-lg border px-4 text-sm font-medium"
                    :style="{ borderColor: 'var(--ds-border-strong)' }"
                    @click="emit('cancel')"
                >
                    {{ cancel }}
                </button>
                <button
                    type="submit"
                    :data-action="action"
                    :disabled="disabled"
                    class="min-h-[44px] rounded-lg px-4 text-sm font-semibold"
                    :style="
                        disabled
                            ? { background: 'var(--ds-inset-bg)', color: 'var(--ds-text-muted)' }
                            : {
                                  background: 'var(--ds-accent)',
                                  color: 'var(--ds-accent-contrast)',
                              }
                    "
                >
                    {{ confirm }}
                </button>
            </div>
        </form>
    </div>
</template>
