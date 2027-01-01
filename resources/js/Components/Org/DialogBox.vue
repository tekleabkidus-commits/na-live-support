<script setup lang="ts">
// The frame of a dialog of this page: a card on a wide screen, a sheet from below on a phone.
import { ref, useId } from 'vue';
import { useDialog } from '../Reports/shell/useDialog';

defineProps<{ title: string; close: string; testid: string }>();
const emit = defineEmits<{ close: [] }>();
const id = useId();
const box = ref<HTMLElement | null>(null);
useDialog(ref(true), box, () => emit('close'));
</script>

<template>
    <Teleport to="body">
        <div class="og-veil" @click.self="emit('close')">
            <section
                ref="box"
                class="og-dialog"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id"
                :data-testid="testid"
                tabindex="-1"
            >
                <header>
                    <h2 :id="id">{{ title }}</h2>
                    <button
                        type="button"
                        class="og-arrow"
                        :aria-label="close"
                        @click="emit('close')"
                    >
                        ✕
                    </button>
                </header>
                <slot />
            </section>
        </div>
    </Teleport>
</template>
