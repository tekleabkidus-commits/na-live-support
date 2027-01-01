<script setup lang="ts">
// B1-S04's transfer dialog (Doc 06 FR-22, SEC-01): the places come from the server, only those this
// person may choose, each with what then happens to the assignee — asked of the rule that acts.
import { computed, onMounted, ref } from 'vue';
import DialogFrame from './DialogFrame.vue';
import PlacePicker, { type Place } from './PlacePicker.vue';

const props = defineProps<{
    ticketId: string;
    ticketNumber: number | string | null;
    canNote: boolean;
    t: Record<string, string>;
    xsrf: () => string;
}>();
const emit = defineEmits<{
    (e: 'close'): void;
    (e: 'done', message: string): void;
}>();

type Options = {
    number: number | string;
    assignee_name: string | null;
    departments: Place[];
};
const options = ref<Options | null>(null);
const failed = ref(false);
const department = ref('');
const queue = ref('');
const note = ref('');
const busy = ref(false);
const refusal = ref('');

onMounted(async () => {
    const answer = await fetch(`/inbox/t/${props.ticketId}/transfer-options`, {
        headers: { Accept: 'application/json' },
    }).catch(() => null);
    options.value = answer?.ok ? ((await answer.json()) as Options) : null;
    failed.value = options.value === null;
});

const chosen = computed(
    () => options.value?.departments.find((one) => one.id === department.value) ?? null,
);
const say = (key: string, words: Record<string, string>): string => {
    let out = props.t[key] ?? '';
    for (const [name, word] of Object.entries(words)) out = out.replace(':' + name, () => word);
    return out;
};
/** What happens to the person who has the ticket, before anything happens. */
const consequence = computed(() => {
    if (chosen.value === null) return '';
    const name = options.value?.assignee_name ?? null;
    if (name === null) return props.t.transfer_unassigned ?? '';
    return say(chosen.value.keeps_assignee ? 'transfer_keeps' : 'transfer_returns', {
        name,
        department: chosen.value.name,
    });
});

const REFUSALS: Record<string, string> = {
    target_out_of_scope: 'transfer_gone',
    department_not_found: 'transfer_gone',
    queue_not_found: 'transfer_gone',
};
async function transfer(): Promise<void> {
    if (busy.value || chosen.value === null) return;
    busy.value = true;
    refusal.value = '';
    try {
        const answer = await fetch(`/inbox/t/${props.ticketId}/transfer`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': props.xsrf(),
            },
            body: JSON.stringify({
                department_id: department.value,
                queue_id: queue.value || null,
                note: note.value.trim() || null,
            }),
        }).catch(() => null);
        const body = (await answer?.json().catch(() => null)) as {
            still_visible?: boolean;
            code?: string;
            title?: string;
            refusal_code?: string;
        } | null;
        if (answer?.ok) {
            emit(
                'done',
                say(body?.still_visible === false ? 'transfer_done_gone' : 'transfer_done', {
                    number: String(options.value?.number ?? ''),
                    department: chosen.value.name,
                }),
            );
            return;
        }
        // N-11: the one calm sentence for a ticket that is not moved, whatever the reason.
        refusal.value =
            body?.code === 'operation_refused'
                ? (body.title ?? '')
                : (props.t[
                      answer === null
                          ? 'transfer_no_answer'
                          : (REFUSALS[body?.refusal_code ?? ''] ?? 'refused')
                  ] ?? '');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <DialogFrame
        name="transfer"
        :title="say('transfer_title', { number: String(ticketNumber ?? '') })"
        :close-label="t.cancel ?? ''"
        @close="emit('close')"
    >
        <p v-if="failed" role="alert" data-testid="transfer-failed" class="text-xs">
            {{ t.load_failed }}
        </p>
        <p
            v-else-if="options === null"
            role="status"
            class="text-xs"
            :style="{ color: 'var(--ds-text-muted)' }"
        >
            {{ t.loading }}
        </p>
        <p
            v-else-if="options.departments.length === 0"
            data-testid="transfer-nowhere"
            class="text-xs"
        >
            {{ t.transfer_nowhere }}
        </p>
        <template v-else>
            <PlacePicker
                v-model:department="department"
                v-model:queue="queue"
                :departments="options.departments"
                :t="t"
            />
            <div v-if="chosen" class="mt-3" role="status">
                <span
                    data-testid="transfer-sla"
                    class="inline-flex rounded-full px-2.5 py-1 text-[10.5px] font-semibold"
                    :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
                    >{{ t.transfer_sla }}</span
                >
                <p
                    data-testid="transfer-consequence"
                    class="mt-1.5 text-[11px]"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                >
                    {{ consequence }}
                </p>
            </div>
            <label v-if="canNote" class="mt-3 block text-[11px] font-semibold">
                {{ t.transfer_note }}
                <textarea
                    v-model="note"
                    rows="2"
                    maxlength="4000"
                    data-testid="transfer-note"
                    class="mt-1 block w-full resize-y rounded-md border px-2 py-1.5 text-xs font-normal"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        background: 'var(--ds-note-bg)',
                        color: 'var(--ds-note-fg)',
                    }"
                ></textarea>
            </label>
        </template>
        <p
            v-if="refusal !== ''"
            role="alert"
            data-testid="transfer-refusal"
            class="mt-3 rounded-md border px-2 py-1.5 text-xs"
            :style="{ borderColor: 'var(--ds-danger-strong)', color: 'var(--ds-danger-strong)' }"
        >
            {{ refusal }}
        </p>
        <template #footer>
            <button
                type="button"
                data-testid="transfer-cancel"
                class="min-h-11 px-3 text-xs font-medium sm:min-h-9"
                :style="{ color: 'var(--ds-text-secondary)' }"
                @click="emit('close')"
            >
                {{ t.cancel }}
            </button>
            <button
                type="button"
                data-testid="transfer-confirm"
                class="min-h-11 rounded-md px-4 text-xs font-semibold disabled:opacity-50 max-sm:flex-1 sm:min-h-9"
                :style="{ background: 'var(--ds-accent)', color: 'var(--ds-accent-contrast)' }"
                :disabled="busy || chosen === null"
                @click="void transfer()"
            >
                {{ t.transfer_verb }}
            </button>
        </template>
    </DialogFrame>
</template>
