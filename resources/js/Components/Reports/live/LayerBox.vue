<script setup lang="ts">
// The frame of every dialog of the floor: a card in the middle of a wide screen, a sheet from below on a phone.
import { ref, useId } from 'vue';
import { useDialog } from '../shell/useDialog';
import { useWords } from './words';

defineProps<{ title: string; sub?: string; wide?: boolean; testid?: string }>();
const emit = defineEmits<{ close: [] }>();
const { say } = useWords();
const id = useId();
const open = ref(true);
const box = ref<HTMLElement | null>(null);
useDialog(open, box, () => emit('close'));
</script>

<template>
    <Teleport to="body">
        <div class="lf-veil" @click.self="emit('close')">
            <section
                ref="box"
                class="lf-layer"
                :class="{ wide }"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id"
                :data-testid="testid"
                tabindex="-1"
            >
                <header class="lf-layer-h">
                    <div>
                        <h2 :id="id">{{ title }}</h2>
                        <p v-if="sub || $slots.sub">
                            <slot name="sub">{{ sub }}</slot>
                        </p>
                    </div>
                    <button
                        type="button"
                        class="lf-x"
                        :aria-label="say('close')"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>
                <div class="lf-layer-b"><slot /></div>
                <footer v-if="$slots.foot" class="lf-layer-f"><slot name="foot" /></footer>
            </section>
        </div>
    </Teleport>
</template>
