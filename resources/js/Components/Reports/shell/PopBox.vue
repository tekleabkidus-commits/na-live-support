<script setup lang="ts">
// A button and the small layer it opens under itself: date range, comparison, one filter. Closes with Escape, with a
// click elsewhere and when the focus leaves it; the focus goes back to the button. Kept inside the window at every width.
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useDialog } from './useDialog';

const props = defineProps<{ label: string; width?: number }>();
const open = defineModel<boolean>('open', { default: false });

const root = ref<HTMLElement | null>(null);
const box = ref<HTMLElement | null>(null);
const shift = ref(0);
useDialog(open, box, () => (open.value = false), { modal: false });

function place(): void {
    const at = root.value?.getBoundingClientRect();
    if (!at) return;
    const width = Math.min(props.width ?? 300, window.innerWidth - 24);
    const rtl = getComputedStyle(root.value as HTMLElement).direction === 'rtl';
    // How far the box would stand out of the window on its far side; it moves back by that much.
    const over = rtl ? 12 - (at.right - width) : at.left + width + 12 - window.innerWidth;
    shift.value = Math.max(0, Math.min(over, rtl ? window.innerWidth : at.left - 12));
}

function onPointerDown(event: PointerEvent): void {
    if (event.target instanceof Node && !root.value?.contains(event.target)) open.value = false;
}
function onFocusOut(event: FocusEvent): void {
    if (event.relatedTarget instanceof Node && !root.value?.contains(event.relatedTarget)) {
        open.value = false;
    }
}

watch(open, (is) => {
    const change = is ? 'addEventListener' : 'removeEventListener';
    document[change]('pointerdown', onPointerDown as EventListener, true);
    window[change]('resize', place);
    if (is) void nextTick(place);
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onPointerDown, true);
    window.removeEventListener('resize', place);
});
</script>

<template>
    <div ref="root" class="rp-pop" @focusout="onFocusOut">
        <slot name="button" :open="open" :toggle="() => (open = !open)" />
        <div
            v-if="open"
            ref="box"
            class="rp-pop-box"
            role="dialog"
            :aria-label="label"
            tabindex="-1"
            :style="{
                width: `min(${width ?? 300}px, calc(100vw - 24px))`,
                insetInlineStart: `${-shift}px`,
            }"
        >
            <slot :close="() => (open = false)" />
        </div>
    </div>
</template>

<style>
.rp-pop {
    position: relative;
}
.rp-pop-box {
    position: absolute;
    top: calc(100% + 6px);
    z-index: 40;
    padding: 12px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 10px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    box-shadow: 0 12px 32px color-mix(in srgb, var(--ds-text-ink) 18%, transparent);
    outline: none;
}
[data-theme='dark'] .rp-pop-box {
    box-shadow: 0 12px 32px color-mix(in srgb, var(--ds-page-bg) 80%, transparent);
}
</style>
