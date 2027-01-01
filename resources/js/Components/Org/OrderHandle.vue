<script setup lang="ts">
// Doc 11 §13 (B5-J02, J10, L08): a list is put in order with these two buttons, by keyboard, mouse and thumb alike.
// The grip beside them is only for the mouse and is hidden from a screen reader: it can do nothing the buttons cannot.
defineProps<{ up: string; down: string; first: boolean; last: boolean; name: string }>();
const emit = defineEmits<{ move: [delta: number] }>();
</script>

<template>
    <span class="og-move">
        <button
            type="button"
            class="og-arrow"
            :aria-label="up"
            :disabled="first"
            :data-move-up="name"
            @click="emit('move', -1)"
        >
            ↑
        </button>
        <button
            type="button"
            class="og-arrow"
            :aria-label="down"
            :disabled="last"
            :data-move-down="name"
            @click="emit('move', 1)"
        >
            ↓
        </button>
    </span>
</template>
