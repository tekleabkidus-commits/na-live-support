<script setup lang="ts">
// Files dragged from the computer onto the conversation (Doc 07 FR-18). The whole conversation takes them,
// and says so while they hang over it. Text or a row that is dragged inside the page is none of its business.
import { onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps<{ takes: boolean; words: string }>();
const emit = defineEmits<{ (e: 'files', files: File[]): void }>();

// Entering a child leaves its parent: the overlay goes only when as many have left as came.
const depth = ref(0);
const hasFiles = (event: DragEvent): boolean =>
    props.takes && (event.dataTransfer?.types.includes('Files') ?? false);

function enter(event: DragEvent): void {
    if (hasFiles(event)) depth.value += 1;
}
function leave(event: DragEvent): void {
    if (hasFiles(event)) depth.value = Math.max(0, depth.value - 1);
}
function drop(event: DragEvent): void {
    depth.value = 0;
    if (!event.dataTransfer?.types.includes('Files')) return;
    event.preventDefault();
    const files = [...event.dataTransfer.files];
    if (props.takes && files.length > 0) emit('files', files);
}

/** Anywhere on the page: without this the browser opens the file, and the page is gone with all that is in it. */
function keepPage(event: DragEvent): void {
    if (event.dataTransfer?.types.includes('Files')) event.preventDefault();
}
onMounted(() => {
    window.addEventListener('dragover', keepPage);
    window.addEventListener('drop', keepPage);
});
onBeforeUnmount(() => {
    window.removeEventListener('dragover', keepPage);
    window.removeEventListener('drop', keepPage);
});
</script>

<template>
    <div
        class="relative flex min-h-0 flex-1 flex-col"
        @dragenter="enter"
        @dragleave="leave"
        @drop="drop"
    >
        <slot />
        <p
            v-if="depth > 0"
            data-testid="file-drop"
            class="pointer-events-none absolute inset-2 z-40 flex items-center justify-center rounded-lg border-2 border-dashed text-sm font-semibold"
            :style="{
                borderColor: 'var(--ds-accent)',
                background: 'var(--ds-panel-bg)',
                color: 'var(--ds-text-primary)',
                opacity: 0.94,
            }"
        >
            {{ words }}
        </p>
    </div>
</template>
