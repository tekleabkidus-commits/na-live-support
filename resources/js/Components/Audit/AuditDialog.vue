<script setup lang="ts">
// A modal on the browser's own <dialog>: it holds the focus, closes on Escape and gives the focus
// back to where it was.
import { onMounted, ref, useId } from 'vue';

defineProps<{ title: string; closeLabel: string; side?: boolean }>();
const emit = defineEmits<{ close: [] }>();
const box = ref<HTMLDialogElement | null>(null);
const id = useId();
onMounted(() => box.value?.showModal());
</script>

<template>
    <dialog
        ref="box"
        class="au-dialog"
        :class="{ side }"
        :aria-labelledby="id"
        data-testid="audit-dialog"
        @close="emit('close')"
        @click.self="box?.close()"
    >
        <div class="au-dialog-in">
            <header>
                <h2 :id="id">{{ title }}</h2>
                <button type="button" class="au-btn" @click="box?.close()">
                    {{ closeLabel }}
                </button>
            </header>
            <slot />
        </div>
    </dialog>
</template>
