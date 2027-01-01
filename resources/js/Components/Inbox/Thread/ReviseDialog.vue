<script setup lang="ts">
// Edit a sent reply, or take it back for the customer too (B12-S02, Doc 04 FR-22). The window closes only when it
// is done; a refusal is said in words and the new text stays in the box.
import { computed, onMounted, ref } from 'vue';
import { reviseMessage } from '../../../lib/sentMessage';

const props = defineProps<{
    conversationId: string;
    messageId: string;
    kind: 'edit' | 'delete';
    text: string;
    secondsLeft: number | null;
    hasFile: boolean;
    t: Record<string, string>;
}>();
const emit = defineEmits<{ (e: 'close', done: boolean): void }>();

const dialog = ref<HTMLDialogElement | null>(null);
const body = ref(props.text);
const busy = ref(false);
const refused = ref<string | null>(null);

const same = computed(() => body.value.trim() === '' || body.value === props.text);
const left = computed(() => {
    if (props.secondsLeft === null) return '';
    const hours = Math.floor(props.secondsLeft / 3600);
    return (hours > 0 ? (props.t.left_hours ?? '') : (props.t.left_minutes ?? ''))
        .replace(':h', String(hours))
        .replace(':m', String(Math.ceil(props.secondsLeft / 60)));
});

async function go(): Promise<void> {
    if (busy.value || (props.kind === 'edit' && same.value)) return;
    busy.value = true;
    refused.value = null;
    refused.value = await reviseMessage(
        props.conversationId,
        props.messageId,
        props.kind === 'edit' ? body.value : null,
    );
    busy.value = false;
    if (refused.value === null) finish(true);
}
/** The keys of the inbox stay outside: ⌘↵ saves here, and never sends what is in the reply box. */
function onKey(event: KeyboardEvent): void {
    event.stopPropagation();
    if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey)) return;
    event.preventDefault();
    if (props.kind === 'edit') void go();
}
function finish(done: boolean): void {
    dialog.value?.close(); // the browser gives the keyboard back to where it was
    emit('close', done);
}

// A real modal window: the page behind it is out of reach for the mouse, the keyboard and the screen reader.
onMounted(() => dialog.value?.showModal());
</script>

<template>
    <dialog
        ref="dialog"
        data-testid="revise-dialog"
        :data-kind="kind"
        :aria-label="kind === 'edit' ? t.edit_title : t.delete_title"
        class="m-auto w-full max-w-[440px] rounded-lg p-4 text-sm backdrop:bg-black/40"
        :style="{ background: 'var(--ds-panel-bg)', color: 'var(--ds-text-primary)' }"
        @cancel.prevent="busy || finish(false)"
        @keydown="onKey"
    >
        <p class="flex items-baseline justify-between gap-2">
            <span class="font-semibold">{{ kind === 'edit' ? t.edit_title : t.delete_title }}</span>
            <span
                v-if="left"
                data-testid="revise-left"
                class="text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
                >{{ left }}</span
            >
        </p>

        <textarea
            v-if="kind === 'edit'"
            v-model="body"
            data-testid="revise-text"
            rows="5"
            autofocus
            :readonly="busy"
            :aria-label="t.edit_title"
            class="mt-2 w-full rounded-md border p-2 text-sm"
            :style="{
                borderColor: 'var(--ds-border-strong)',
                background: 'var(--ds-panel-soft)',
                color: 'var(--ds-text-primary)',
            }"
        ></textarea>
        <p
            v-else-if="text !== ''"
            class="mt-2 max-h-40 overflow-y-auto whitespace-pre-wrap break-words rounded-md p-2 text-xs"
            :style="{ background: 'var(--ds-inset-bg)' }"
        >
            {{ text }}
        </p>
        <p class="mt-2 text-xs" :style="{ color: 'var(--ds-text-muted)' }">
            {{ kind === 'edit' ? t.edit_hint : hasFile ? t.delete_hint_file : t.delete_hint }}
        </p>
        <p
            v-if="refused"
            role="alert"
            data-testid="revise-refused"
            class="mt-2 text-xs"
            :style="{ color: 'var(--ds-danger-text)' }"
        >
            {{ t['revision_' + refused] ?? t.revision_channel_refused }}
        </p>

        <div class="mt-4 flex justify-end gap-2">
            <button
                type="button"
                data-testid="revise-cancel"
                class="min-h-[44px] rounded-md border px-3 text-xs"
                :style="{ borderColor: 'var(--ds-border)' }"
                :disabled="busy"
                :autofocus="kind === 'delete'"
                @click="finish(false)"
            >
                {{ t.revise_cancel }}
            </button>
            <button
                type="button"
                data-testid="revise-go"
                class="min-h-[44px] rounded-md px-3 text-xs font-semibold"
                :style="{
                    background: 'var(--ds-text-ink)',
                    color: 'var(--ds-page-bg)',
                    opacity: busy || (kind === 'edit' && same) ? 0.4 : 1,
                }"
                :disabled="busy || (kind === 'edit' && same)"
                @click="go"
            >
                {{ kind === 'edit' ? t.edit_save : t.delete_message }}
            </button>
        </div>
    </dialog>
</template>
