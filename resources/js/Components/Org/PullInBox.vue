<script setup lang="ts">
// Doc 11 FR-15, BR-07 (B5-J14): bring somebody into this queue for a while. The same two doors as the live floor (B5-C03);
// the end is offered from the business hours.
import { computed, inject, onMounted, ref } from 'vue';
import { knock } from '../Reports/shell/doors';
import DialogBox from './DialogBox.vue';
import { ORG, type Queue } from './types';

const props = defineProps<{ queue: Queue }>();
const emit = defineEmits<{ close: [] }>();
const org = inject(ORG)!;
const { t, tr } = org;

type Offer = {
    default_expires_at: string;
    candidates: { user_id: string; status: string; load: number; capacity: number }[];
    people: Record<string, { name: string; busy: boolean }>;
};
const offer = ref<Offer | null>(null);
const lost = ref(false);
const person = ref('');
const until = ref('');
const reason = ref(
    tr(t.pull.reason_default, { queue: props.queue.name, n: props.queue.breakdown.waiting }),
);
async function load(): Promise<void> {
    lost.value = false;
    try {
        offer.value = await knock<Offer>(`/reports/live/queues/${props.queue.id}/pull-in`);
        until.value = offer.value.default_expires_at.slice(0, 16);
    } catch {
        lost.value = true;
    }
}
onMounted(load);
const people = computed(() =>
    (offer.value?.candidates ?? []).map((one) => {
        const who = offer.value?.people[one.user_id];
        const state = t.pull['status_' + one.status] ?? t.pull.status_offline;
        return {
            id: one.user_id,
            busy: who?.busy === true,
            text: `${who?.name ?? ''} · ${who?.busy ? t.pull.elsewhere : state} · ${one.load}/${one.capacity}`,
        };
    }),
);
async function run(): Promise<void> {
    // The time is the company's: the server wrote its offset, and it goes back with the time that was typed.
    const offset = offer.value?.default_expires_at.slice(19) ?? 'Z';
    const done = await org.send(
        'pull',
        `/inbox/queues/${props.queue.id}/pull-in`,
        { user_id: person.value, expires_at: `${until.value}:00${offset}`, reason: reason.value },
        t.pull.done,
    );
    if (done) emit('close');
}
</script>

<template>
    <DialogBox
        :title="tr(t.pull.title, { queue: queue.name })"
        :close="t.wizard.close"
        testid="org-pull-in"
        @close="emit('close')"
    >
        <div v-if="lost" class="og-dialog-b">
            <p role="alert" class="og-error">{{ t.load_failed }}</p>
            <button type="button" class="og-btn" @click="void load()">{{ t.wizard.retry }}</button>
        </div>
        <div v-else-if="offer === null" class="og-dialog-b" role="status">
            <span class="og-only-sr">{{ t.loading }}</span>
            <span v-for="n in 3" :key="n" class="og-sk" aria-hidden="true"></span>
        </div>
        <form v-else class="og-dialog-b" @submit.prevent="void run()">
            <p v-if="people.length === 0" class="soft">{{ t.pull.nobody }}</p>
            <label v-else class="og-field">
                <span>{{ t.pull.who }}</span>
                <select v-model="person" class="og-in" data-autofocus data-testid="pull-person">
                    <option value="" disabled>{{ t.add.choose }}</option>
                    <option
                        v-for="one in people"
                        :key="one.id"
                        :value="one.id"
                        :disabled="one.busy"
                    >
                        {{ one.text }}
                    </option>
                </select>
            </label>
            <label class="og-field">
                <span>{{ t.pull.until }}</span>
                <input
                    v-model="until"
                    class="og-in"
                    type="datetime-local"
                    required
                    data-testid="pull-until"
                />
            </label>
            <label class="og-field">
                <span>{{ t.pull.reason }}</span>
                <input v-model="reason" class="og-in" required minlength="10" maxlength="500" />
            </label>
            <p class="soft">{{ t.pull.note }}</p>
            <p v-if="org.failed.value?.at === 'pull'" role="alert" class="og-error">
                {{ org.failed.value.text }}
            </p>
            <div class="og-acts right">
                <button type="button" class="og-btn" @click="emit('close')">
                    {{ t.wizard.cancel }}
                </button>
                <button
                    type="submit"
                    class="og-btn p"
                    :disabled="person === '' || org.busy.value"
                    data-testid="pull-do"
                >
                    {{ t.queues.pull_in }}
                </button>
            </div>
        </form>
    </DialogBox>
</template>
