<script setup lang="ts">
/**
 * "Delete this text" asks first (Doc 07 BR-01: nothing the agent wrote is deleted by one
 * slip of the hand). Shown in place of the notice's buttons; "no" has the focus.
 */
import { onMounted, ref } from 'vue';

defineProps<{ t: Record<string, string> }>();
defineEmits<{ (e: 'yes'): void; (e: 'no'): void }>();
const keep = ref<HTMLButtonElement | null>(null);
onMounted(() => keep.value?.focus());
</script>

<template>
    <p
        data-testid="kept-delete-confirm"
        role="alertdialog"
        :aria-label="t.kept_delete_ask"
        class="flex flex-wrap items-center gap-3"
        @keydown.esc.stop="$emit('no')"
    >
        <span class="font-semibold">{{ t.kept_delete_ask }}</span>
        <button
            ref="keep"
            type="button"
            data-testid="kept-delete-no"
            class="underline"
            @click="$emit('no')"
        >
            {{ t.kept_delete_no }}
        </button>
        <button type="button" data-testid="kept-delete-yes" class="underline" @click="$emit('yes')">
            {{ t.kept_delete_yes }}
        </button>
    </p>
</template>
