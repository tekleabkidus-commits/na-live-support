<script setup lang="ts">
// B1-DS addendum §B: the question before a step that takes something away. It says who, how many and until when; the
// button carries the verb; a badge says whom it touches. Escape is the way back. Extra ways out go into the slot.
import { ref, useId } from 'vue';
import { useDialog } from '../shell/useDialog';

withDefaults(
    defineProps<{
        title: string;
        text: string;
        verb: string;
        cancel: string;
        badge?: string;
        note?: string;
        final?: boolean;
        busy?: boolean;
        error?: string;
    }>(),
    { badge: '', note: '', final: false, busy: false, error: '' },
);
const emit = defineEmits<{ yes: []; no: [] }>();
const id = useId();
const box = ref<HTMLElement | null>(null);
useDialog(ref(true), box, () => emit('no'));
</script>

<template>
    <Teleport to="body">
        <div class="rp-veil rb-center" @click.self="emit('no')">
            <div
                ref="box"
                class="rb-ask"
                role="alertdialog"
                aria-modal="true"
                :aria-labelledby="`${id}-t`"
                :aria-describedby="`${id}-d`"
                tabindex="-1"
                data-testid="board-ask"
            >
                <span v-if="badge" class="rb-badge is-bad"
                    ><span aria-hidden="true">▲</span> {{ badge }}</span
                >
                <h2 :id="`${id}-t`" class="rb-ask-t">{{ title }}</h2>
                <p :id="`${id}-d`" class="rb-ask-d">{{ text }}</p>
                <p v-if="note" class="rb-ask-n">{{ note }}</p>
                <p v-if="error" class="rb-error" role="alert">{{ error }}</p>
                <div class="rb-ask-b">
                    <button
                        type="button"
                        class="rp-btn"
                        data-autofocus
                        data-testid="board-ask-no"
                        @click="emit('no')"
                    >
                        {{ cancel }}
                    </button>
                    <slot />
                    <button
                        type="button"
                        class="rp-btn p"
                        :class="{ 'is-final': final }"
                        :disabled="busy"
                        data-testid="board-ask-yes"
                        @click="emit('yes')"
                    >
                        {{ verb }}
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
