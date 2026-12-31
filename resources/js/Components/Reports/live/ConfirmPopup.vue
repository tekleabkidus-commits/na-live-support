<script setup lang="ts">
// B5-C15 (B1-DS addendum §B): the popup that guards every step on a phone. It says who, how many and until when; the
// button carries the verb; three weights look different: reversible, affects other people, cannot be undone.
import { ref, useId } from 'vue';
import { useDialog } from '../shell/useDialog';
import { useWords } from './words';

withDefaults(
    defineProps<{
        title: string;
        text: string;
        verb: string;
        weight: 'reversible' | 'others' | 'final';
        warning?: string;
        quote?: string;
        back?: string;
        busy?: boolean;
        error?: string;
    }>(),
    { warning: '', quote: '', back: '', busy: false, error: '' },
);
const emit = defineEmits<{ yes: []; no: [] }>();
const { say } = useWords();
const id = useId();
const open = ref(true);
const box = ref<HTMLElement | null>(null);
useDialog(open, box, () => emit('no'));
</script>

<template>
    <Teleport to="body">
        <div class="lf-veil over">
            <section
                ref="box"
                class="lf-confirm"
                role="alertdialog"
                aria-modal="true"
                :aria-labelledby="id"
                :aria-describedby="`${id}-text`"
                :data-weight="weight"
                data-testid="confirm"
                tabindex="-1"
            >
                <p v-if="weight !== 'reversible'" class="lf-weight">
                    <span aria-hidden="true">▲</span>
                    {{ say(weight === 'others' ? 'confirm.others' : 'confirm.final') }}
                </p>
                <h2 :id="id">{{ title }}</h2>
                <p :id="`${id}-text`">{{ text }}</p>
                <blockquote v-if="quote" class="lf-quote">{{ quote }}</blockquote>
                <p v-if="warning" class="lf-warnbox">{{ warning }}</p>
                <p v-if="weight === 'reversible'" class="lf-hintbox">
                    {{ say('confirm.undo_hint') }}
                </p>
                <p v-if="error" class="lf-error" role="alert">{{ error }}</p>
                <div class="lf-confirm-b">
                    <button
                        type="button"
                        class="lf-btn big"
                        data-testid="confirm-no"
                        @click="emit('no')"
                    >
                        {{ back || say('cancel') }}
                    </button>
                    <button
                        type="button"
                        class="lf-btn big p"
                        :class="{ danger: weight === 'final' }"
                        :disabled="busy"
                        data-testid="confirm-yes"
                        @click="emit('yes')"
                    >
                        {{ verb }}
                    </button>
                </div>
            </section>
        </div>
    </Teleport>
</template>
