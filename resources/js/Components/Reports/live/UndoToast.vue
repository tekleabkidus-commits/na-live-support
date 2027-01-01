<script setup lang="ts">
// B5-C14: the step is done, and for ten seconds it can be taken back. Undo is the opposite step through the same door,
// never an erasure. The page says the same through its polite region, so this box is no live region of its own. When it is not possible any more the button stays, switched off, with the reason.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { whyNot } from './steps';
import type { Done } from './types';
import { useWords } from './words';

const props = defineProps<{ done: Done; version: number | undefined }>();
const emit = defineEmits<{ gone: []; undone: [text: string] }>();
const { say } = useWords();
const STAYS_MS = 10_000;

const reason = ref<string | null>(null);
const checked = ref(false);
const busy = ref(false);
const failed = ref('');
let left = STAYS_MS;
let since = 0;
let timer: ReturnType<typeof setTimeout> | null = null;

function go(): void {
    since = Date.now();
    timer = setTimeout(() => emit('gone'), left);
}
/** Whoever reads the message, or has the focus on it, gets the time they need. */
function hold(): void {
    if (timer === null) return;
    clearTimeout(timer);
    timer = null;
    left = Math.max(2_000, left - (Date.now() - since));
}
function release(): void {
    if (timer === null) go();
}
async function check(): Promise<void> {
    if (props.done.undo === null) return;
    try {
        reason.value = await props.done.undo.check();
    } catch {
        reason.value = null; // it could not be asked: the door itself will answer when the button is pressed
    }
    checked.value = true;
}
async function undo(): Promise<void> {
    if (props.done.undo === null || busy.value) return;
    hold();
    busy.value = true;
    failed.value = '';
    await check();
    if (reason.value === null) {
        try {
            await props.done.undo.run();
            emit('undone', say('undo.done', { what: props.done.text }));
            return;
        } catch (problem) {
            failed.value = say('undo.failed', { why: whyNot(problem, say('failed_plain')) });
        }
    }
    busy.value = false;
    release();
}
onMounted(() => {
    go();
    void check();
});
watch(() => props.version, check); // somebody may have moved the ticket meanwhile
onBeforeUnmount(hold);
</script>

<template>
    <div
        class="lf-toast"
        role="group"
        :aria-label="done.text"
        data-testid="toast"
        @mouseenter="hold"
        @mouseleave="release"
        @focusin="hold"
        @focusout="release"
    >
        <div>
            <p>{{ done.text }}</p>
            <p v-if="reason" id="lf-undo-why" class="why">{{ reason }}</p>
            <p v-if="failed" class="why">{{ failed }}</p>
        </div>
        <button
            v-if="done.undo"
            type="button"
            :aria-disabled="reason !== null || busy || !checked"
            :aria-describedby="reason ? 'lf-undo-why' : undefined"
            :title="reason ?? undefined"
            data-testid="undo"
            @click="reason === null && undo()"
        >
            {{ say('undo.do') }}
        </button>
        <button type="button" class="x" :aria-label="say('close')" @click="$emit('gone')">
            <span aria-hidden="true">✕</span>
        </button>
    </div>
</template>
