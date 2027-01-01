<script setup lang="ts">
// The one confirm box of the settings pages (B6-S11 J09, B6-S13 L06, B6-S16): the question, the
// counted consequences in the slot, an optional word to type, an optional reason. It is the
// browser's own dialog, so the keyboard stays inside, Escape closes it, and the page behind is inert.
import { computed, nextTick, onMounted, ref } from 'vue';

const props = withDefaults(
    defineProps<{
        title: string;
        yes: string;
        no: string;
        danger?: boolean;
        busy?: boolean;
        problem?: string;
        /** The word that has to be typed, and the sentence that asks for it. */
        word?: string | null;
        wordLabel?: string;
        reasonLabel?: string;
        reasonHint?: string;
        /** On a phone the whole screen, for a stop that must not be pressed by accident. */
        full?: boolean;
        testid?: string;
    }>(),
    {
        danger: false,
        busy: false,
        problem: '',
        word: null,
        wordLabel: '',
        reasonLabel: '',
        reasonHint: '',
        full: false,
        testid: 'ask',
    },
);
const emit = defineEmits<{ yes: [{ typed: string; reason: string }]; no: [] }>();

const box = ref<HTMLDialogElement | null>(null);
const typed = ref('');
const reason = ref('');
const ready = computed(() => !props.word || typed.value.trim() === props.word);

onMounted(async () => {
    box.value?.showModal();
    await nextTick();
    // A box that asks for a word starts there; any other starts on "no": Enter must not stop a channel.
    box.value?.querySelector<HTMLElement>(props.word ? '[data-typed]' : '[data-no]')?.focus();
});
function send(): void {
    if (ready.value && !props.busy)
        emit('yes', { typed: typed.value.trim(), reason: reason.value.trim() });
}
</script>

<template>
    <dialog
        ref="box"
        class="ask"
        :class="{ full }"
        :aria-label="title"
        :data-testid="testid"
        @cancel.prevent="emit('no')"
    >
        <form class="ask-in" @submit.prevent="send">
            <h2 class="ask-t">{{ title }}</h2>
            <div class="ask-b"><slot /></div>
            <label v-if="reasonLabel" class="ask-f">
                <span>{{ reasonLabel }}</span>
                <textarea
                    v-model="reason"
                    rows="2"
                    maxlength="300"
                    :placeholder="reasonHint"
                    data-testid="ask-reason"
                />
            </label>
            <label v-if="word" class="ask-f">
                <span>{{ wordLabel }}</span>
                <input
                    v-model="typed"
                    data-typed
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    data-testid="ask-word"
                />
            </label>
            <p v-if="problem" class="ask-p" role="alert" data-testid="ask-problem">
                ! {{ problem }}
            </p>
            <div class="ask-a">
                <button
                    type="button"
                    class="set-btn"
                    data-no
                    data-testid="ask-no"
                    @click="emit('no')"
                >
                    {{ no }}
                </button>
                <button
                    type="submit"
                    class="set-btn"
                    :class="danger ? 'danger' : 'p'"
                    :disabled="!ready || busy"
                    data-testid="ask-yes"
                >
                    {{ yes }}
                </button>
            </div>
        </form>
    </dialog>
</template>

<style>
.ask {
    border: 1px solid var(--ds-border);
    border-radius: 12px;
    padding: 0;
    width: min(480px, calc(100vw - 32px));
    max-height: calc(100vh - 48px);
    margin: auto;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font-size: 13px;
    box-shadow: 0 12px 40px rgb(0 0 0 / 0.25);
}
.ask::backdrop {
    background: rgb(0 0 0 / 0.4);
}
.ask-in {
    display: grid;
    gap: 12px;
    padding: 18px;
}
.ask-t {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    line-height: 1.35;
    overflow-wrap: anywhere;
}
.ask-b {
    display: grid;
    gap: 8px;
    color: var(--ds-text-secondary);
    line-height: 1.5;
}
.ask-b p {
    margin: 0;
}
.ask-f {
    display: grid;
    gap: 5px;
    font-weight: 600;
    font-size: 12px;
}
.ask-f input,
.ask-f textarea {
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    padding: 8px 10px;
    font: inherit;
    font-weight: 400;
    font-size: 13px;
}
.ask-p {
    margin: 0;
    color: var(--ds-danger-text);
    background: var(--ds-danger-bg);
    border-radius: 8px;
    padding: 8px 10px;
}
.ask-a {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    flex-wrap: wrap;
}
@media (max-width: 639px) {
    .ask-a .set-btn {
        min-height: 44px;
        flex: 1;
    }
    .ask.full {
        width: 100vw;
        max-width: 100vw;
        height: 100dvh;
        max-height: 100dvh;
        border: 0;
        border-radius: 0;
    }
    .ask.full .ask-in {
        min-height: 100%;
        align-content: start;
        grid-template-rows: auto 1fr;
        padding: 24px 18px;
    }
    .ask.full .ask-a {
        flex-direction: column-reverse;
    }
    .ask.full .ask-a .set-btn {
        min-height: 56px;
        font-size: 15px;
    }
}
</style>
