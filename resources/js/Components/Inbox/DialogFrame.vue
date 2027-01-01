<script setup lang="ts">
// The frame the ticket dialogs share (B1-S04; Doc 06 §9/§13): full screen on a phone, a card on a
// desktop; the keyboard stays inside while it is open, Escape closes it, and focus goes back to where
// it was.
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

defineProps<{ title: string; closeLabel: string; name: string }>();
const emit = defineEmits<{ (e: 'close'): void }>();

const root = ref<HTMLElement | null>(null);
const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])';
let before: HTMLElement | null = null;

const stops = (): HTMLElement[] =>
    [...(root.value?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? [])].filter(
        (el) => el.offsetParent !== null,
    );
function onKeydown(event: KeyboardEvent): void {
    // The inbox's own keys (J, E, Enter, Escape …) are not meant in here.
    event.stopPropagation();
    if (event.isComposing) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        emit('close');
        return;
    }
    if (event.key !== 'Tab') return;
    const all = stops();
    const [first, last] = [all[0], all.at(-1)];
    const edge = event.shiftKey ? first : last;
    if (edge && (document.activeElement === edge || document.activeElement === root.value)) {
        event.preventDefault();
        (event.shiftKey ? last : first)?.focus();
    }
}
/** The first field, not the close button. A field that is not there yet gets the keyboard when it comes. */
let waiting = false;
function focusInside(): void {
    const field = root.value?.querySelector<HTMLElement>('[data-autofocus]') ?? null;
    waiting = field === null;
    (field ?? root.value)?.focus();
}
// A step that takes the place of another one takes the focused button away with it: the keyboard must
// not fall through to the inbox behind.
const steps = new MutationObserver(() => {
    const now = document.activeElement;
    if (now === document.body || (waiting && now === root.value)) focusInside();
});
onMounted(() => {
    before = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    void nextTick(() => {
        focusInside();
        if (root.value) steps.observe(root.value, { childList: true, subtree: true });
    });
});
onBeforeUnmount(() => {
    steps.disconnect();
    if (before?.isConnected) before.focus();
});
</script>

<template>
    <div
        class="fixed inset-0 z-50 flex items-center justify-center sm:p-6"
        :style="{ background: 'rgba(0, 0, 0, 0.4)' }"
        :data-testid="name + '-backdrop'"
        @keydown="onKeydown"
    >
        <div
            ref="root"
            role="dialog"
            aria-modal="true"
            tabindex="-1"
            :aria-label="title"
            :data-testid="name + '-dialog'"
            class="flex h-full w-full flex-col overflow-hidden outline-none sm:h-auto sm:max-h-[85vh] sm:w-[480px] sm:rounded-xl sm:border"
            :style="{
                background: 'var(--ds-panel-bg)',
                borderColor: 'var(--ds-border-strong)',
                color: 'var(--ds-text-primary)',
            }"
        >
            <header
                class="flex items-center gap-2 border-b px-4 py-3"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
            >
                <button
                    type="button"
                    :data-testid="name + '-x'"
                    class="min-h-11 min-w-11 text-base sm:hidden"
                    :aria-label="closeLabel"
                    @click="emit('close')"
                >
                    ✕
                </button>
                <h2 class="min-w-0 truncate text-sm font-semibold">{{ title }}</h2>
            </header>
            <div class="min-h-0 flex-1 overflow-y-auto px-4 py-3">
                <slot />
            </div>
            <footer
                class="flex flex-wrap justify-end gap-2 border-t px-4 py-3"
                :style="{ borderColor: 'var(--ds-border-soft)' }"
            >
                <slot name="footer" />
            </footer>
        </div>
    </div>
</template>
