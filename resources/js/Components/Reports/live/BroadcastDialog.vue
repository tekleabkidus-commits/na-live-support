<script setup lang="ts">
// B5-C07: one message to everybody in a queue. The number of readers comes from the same rule as the door that sends it,
// and what they will read stands below while it is written. It cannot be taken back, so there is no undo to promise.
import { inject, ref } from 'vue';
import { knock } from '../shell/doors';
import ConfirmPopup from './ConfirmPopup.vue';
import { FLOOR } from './floor';
import LayerBox from './LayerBox.vue';
import { broadcast, whyNot } from './steps';
import type { Done, QueueRow } from './types';
import { useWords } from './words';

const props = defineProps<{ queue: QueueRow }>();
const emit = defineEmits<{ close: []; done: [done: Done] }>();
const { say } = useWords();
const board = inject(FLOOR)!;

type Readers = { count: number; online: number; away: number; temporary: number };
const readers = ref<Readers | null>(null);
const note = ref('');
const asking = ref(false);
const busy = ref(false);
const error = ref('');

void knock<Readers>(`/reports/live/queues/${props.queue.queue_id}/recipients`)
    .then((got) => (readers.value = got))
    .catch(
        (reason: unknown) =>
            (error.value = say('failed', { why: whyNot(reason, say('failed_plain')) })),
    );

function sub(got: Readers): string {
    if (got.count === 0) return say('broadcast.nobody');
    const temporary =
        got.temporary === 0
            ? ''
            : ` · ${got.temporary === 1 ? say('broadcast.temporary_one') : say('broadcast.temporary', { count: got.temporary })}`;
    return say('broadcast.sub', got) + temporary;
}
async function run(): Promise<void> {
    if (busy.value || note.value.trim() === '') return;
    busy.value = true;
    error.value = '';
    try {
        await broadcast(props.queue.queue_id, note.value.trim());
        emit('done', {
            text: say('broadcast.done', { count: readers.value?.count ?? 0 }),
            undo: null,
        });
    } catch (reason) {
        error.value = say('failed', { why: whyNot(reason, say('failed_plain')) });
        busy.value = false;
    }
}
</script>

<template>
    <LayerBox
        :title="say('broadcast.title', { queue: queue.name })"
        :sub="readers ? sub(readers) : ''"
        testid="broadcast-dialog"
        @close="$emit('close')"
    >
        <label class="lf-field">
            <span class="lf-label">{{ say('broadcast.label') }}</span>
            <textarea
                v-model="note"
                rows="3"
                maxlength="2000"
                class="lf-input"
                data-autofocus
                data-testid="broadcast-note"
            ></textarea>
        </label>
        <div class="lf-pick">
            <p class="lf-label">{{ say('broadcast.see') }}</p>
            <blockquote class="lf-quote">
                <b>{{ say('broadcast.from', { name: board.userName }) }}</b>
                <span data-testid="broadcast-preview">{{
                    note.trim() || say('broadcast.empty')
                }}</span>
            </blockquote>
        </div>
        <p class="lf-soft">{{ say('broadcast.final') }}</p>
        <p v-if="error && !asking" class="lf-error" role="alert">{{ error }}</p>
        <template #foot>
            <button type="button" class="lf-btn" @click="$emit('close')">
                {{ say('cancel') }}
            </button>
            <button
                type="button"
                class="lf-btn p"
                :disabled="busy || note.trim() === '' || !readers || readers.count === 0"
                data-testid="broadcast-do"
                @click="board.phone.value ? (asking = true) : run()"
            >
                {{
                    readers?.count === 1
                        ? say('broadcast.do_one')
                        : say('broadcast.do', { count: readers?.count ?? 0 })
                }}
            </button>
        </template>
    </LayerBox>
    <ConfirmPopup
        v-if="asking && readers"
        weight="others"
        :title="say('broadcast.confirm', { count: readers.count })"
        :text="say('broadcast.confirm_text', { queue: queue.name })"
        :quote="note.trim()"
        :verb="say('broadcast.confirm_do')"
        :back="say('broadcast.edit')"
        :busy="busy"
        :error="error"
        @yes="run"
        @no="asking = false"
    />
</template>
