<script setup lang="ts">
// The "⋯" of a sent reply (B12-S02, Doc 04 FR-22): only what is possible is in it, nothing is greyed out, and one
// line says why something a person may look for is missing. A message of the AI has none (FR-23).
import { computed, ref } from 'vue';
import { useMenu } from '../../../lib/menu';
import type { Revision } from '../../../lib/sentMessage';

const props = defineProps<{ rule: Revision; text: string; t: Record<string, string> }>();
const emit = defineEmits<{ (e: 'revise', kind: 'edit' | 'delete'): void }>();

const { open, opener, box, toggle, close, onKey } = useMenu();
const copied = ref('');
const below = ref(false); // under the button when there is no room above it

const why = computed(() => {
    const reasons = [props.rule.edit, props.rule.delete];
    if (reasons.includes('channel_cannot')) return props.t.revision_channel_cannot;
    if (reasons.includes('too_late')) return props.t.revision_too_late;
    if (reasons.includes('held')) return props.t.revision_held;
    if (reasons.includes('channel_off')) return props.t.revision_channel_off;
    return reasons.includes(null) ? props.t.revision_audited : null;
});

function show(): void {
    below.value = (opener.value?.getBoundingClientRect().top ?? 0) < 340;
    void toggle();
}
function choose(kind: 'edit' | 'delete'): void {
    close(); // the keyboard is on the button again: there it comes back to from the window
    emit('revise', kind);
}
async function copy(): Promise<void> {
    close();
    const done = await navigator.clipboard.writeText(props.text).then(
        () => true,
        () => false,
    );
    copied.value = (done ? props.t.copied : props.t.copy_failed) ?? '';
    setTimeout(() => (copied.value = ''), 4_000);
}
</script>

<template>
    <span class="relative" @keydown="onKey" @click.stop>
        <button
            ref="opener"
            type="button"
            data-role="message-actions"
            class="min-h-[24px] min-w-[24px] rounded text-sm leading-none max-sm:min-h-[44px] max-sm:min-w-[44px]"
            aria-haspopup="menu"
            :aria-expanded="open"
            :aria-label="t.message_actions"
            :title="t.message_actions"
            @click="show"
        >
            ⋯
        </button>
        <span role="status" data-role="copied">{{ copied }}</span>
        <template v-if="open">
            <span class="fixed inset-0 z-30 max-sm:bg-black/50" @click="close()"></span>
            <span
                ref="box"
                role="menu"
                data-testid="message-menu"
                :aria-label="t.message_actions"
                class="absolute end-0 z-40 my-1 block w-60 rounded-md border p-1 text-xs max-sm:fixed max-sm:inset-x-0 max-sm:bottom-0 max-sm:top-auto max-sm:my-0 max-sm:w-full max-sm:rounded-b-none max-sm:p-3 max-sm:text-sm"
                :class="below ? 'top-full' : 'bottom-full'"
                :style="{
                    background: 'var(--ds-panel-bg)',
                    borderColor: 'var(--ds-border)',
                    color: 'var(--ds-text-primary)',
                }"
            >
                <button
                    v-if="rule.edit === null && text !== ''"
                    type="button"
                    role="menuitem"
                    data-testid="message-edit"
                    class="block min-h-[32px] w-full rounded px-2 text-start max-sm:min-h-[44px]"
                    @click="choose('edit')"
                >
                    {{ t.edit_message }}
                </button>
                <button
                    v-if="text !== ''"
                    type="button"
                    role="menuitem"
                    data-testid="message-copy"
                    class="block min-h-[32px] w-full rounded px-2 text-start max-sm:min-h-[44px]"
                    @click="copy"
                >
                    {{ t.copy_text }}
                </button>
                <button
                    v-if="rule.delete === null"
                    type="button"
                    role="menuitem"
                    data-testid="message-delete"
                    class="block min-h-[32px] w-full rounded px-2 text-start max-sm:min-h-[44px]"
                    :style="{ color: 'var(--ds-danger-text)' }"
                    @click="choose('delete')"
                >
                    {{ t.delete_message }}
                </button>
                <span
                    v-if="why"
                    role="none"
                    data-testid="message-menu-why"
                    class="block px-2 py-1 text-[11px]"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ why }}
                </span>
                <button
                    type="button"
                    role="menuitem"
                    class="hidden min-h-[44px] w-full rounded px-2 text-center max-sm:block"
                    @click="close()"
                >
                    {{ t.revise_cancel }}
                </button>
            </span>
        </template>
    </span>
</template>
