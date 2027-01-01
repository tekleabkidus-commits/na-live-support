<script setup lang="ts">
// B5-C03 … C05: bring somebody into a queue for a while. The end is offered from the business hours; the third time in a
// week the dialog asks whether this should be for good, and changes nothing by itself (Doc 11 BR-07).
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue';
import { knock } from '../shell/doors';
import ConfirmPopup from './ConfirmPopup.vue';
import { FLOOR } from './floor';
import LayerBox from './LayerBox.vue';
import PersonChoice, { type Person } from './PersonChoice.vue';
import { endPullIn, makeMember, pullIn, whyNot } from './steps';
import type { Done, QueueRow } from './types';
import { useWords } from './words';

const props = defineProps<{ queue: QueueRow | null }>();
const emit = defineEmits<{ close: []; done: [done: Done]; changed: [] }>();
const { say, time, clock } = useWords();
const board = inject(FLOOR)!;

type Payload = {
    waiting: number;
    eligible_online: number;
    online: number;
    oldest_wait_seconds: number | null;
    default_expires_at: string;
    default_is_shift_end: boolean;
    candidates: {
        user_id: string;
        status: string;
        load: number;
        capacity: number;
        recurrence_hint: string | null;
    }[];
    people: Record<string, { name: string; queues: string[]; busy: boolean }>;
};
const queueId = ref(props.queue?.queue_id ?? '');
const queue = computed(
    () => board.floor.value?.queues.find((one) => one.queue_id === queueId.value) ?? props.queue,
);
const choices = computed(() => (board.floor.value?.queues ?? []).filter((one) => one.is_active));

const got = ref<Payload | null>(null);
const chosen = ref<string | null>(null);
const words = ref('');
const until = ref<'default' | 'two' | 'custom'>('default');
const custom = ref('');
const reason = ref('');
const reasonIsOurs = ref(true);
const asking = ref(false);
const busy = ref(false);
const error = ref('');
/** After the step: Doc 11 says that this was the third time in a week. */
const again = ref<{ id: string; name: string; text: string } | null>(null);

let round = 0;
async function load(): Promise<void> {
    if (queueId.value === '') return;
    const mine = ++round;
    try {
        const answer = await knock<Payload>(
            `/reports/live/queues/${queueId.value}/pull-in${words.value.trim() ? `?q=${encodeURIComponent(words.value.trim())}` : ''}`,
        );
        if (mine !== round) return;
        got.value = answer;
        if (reasonIsOurs.value)
            reason.value = say('pull.reason_default', {
                waiting: answer.waiting,
                queue: queue.value?.name ?? '',
            });
        if (custom.value === '') custom.value = answer.default_expires_at.slice(0, 16);
    } catch (problem) {
        if (mine === round)
            error.value = say('failed', { why: whyNot(problem, say('failed_plain')) });
    }
}
watch(queueId, () => ((got.value = null), (chosen.value = null), void load()), { immediate: true });
let typing: ReturnType<typeof setTimeout> | null = null;
watch(words, () => {
    if (typing !== null) clearTimeout(typing);
    typing = setTimeout(() => void load(), 250);
});
onBeforeUnmount(() => {
    if (typing !== null) clearTimeout(typing);
});

const people = computed<Person[]>(() =>
    (got.value?.candidates ?? []).map((one) => {
        const who = got.value?.people[one.user_id];
        return {
            id: one.user_id,
            name: who?.name ?? '',
            status: one.status,
            load: one.load,
            capacity: one.capacity,
            off: who?.busy ?? false,
            note: who?.busy ? say('pull.busy') : who?.queues.join(', ') || say('pull.no_queue'),
        };
    }),
);
const person = computed(
    () => people.value.find((one) => one.id === chosen.value && !one.off) ?? null,
);
const often = computed(
    () =>
        got.value?.candidates.find((one) => one.user_id === chosen.value)?.recurrence_hint != null,
);
/** The company's own offset, as the server wrote it: "17:00" typed here means 17:00 there. */
const offset = computed(() => got.value?.default_expires_at.slice(19) ?? 'Z');
const ends = computed(() => {
    if (until.value === 'two') return new Date(board.now.value + 2 * 3_600_000).toISOString();
    if (until.value === 'custom')
        return custom.value === '' ? '' : `${custom.value}:00${offset.value}`;
    return got.value?.default_expires_at ?? '';
});
const lasts = computed(() =>
    ends.value === '' ? 0 : (new Date(ends.value).getTime() - board.now.value) / 1000,
);
const fill = computed(() => ({
    name: person.value?.name ?? '',
    queue: queue.value?.name ?? '',
    time: ends.value === '' ? '' : clock(ends.value),
}));
const keeps = computed(() => {
    const queues = person.value ? (got.value?.people[person.value.id]?.queues ?? []) : [];
    return say(queues.length > 0 ? 'pull.keeps' : 'pull.keeps_none', {
        ...fill.value,
        time: time(lasts.value),
        queues: queues.join(', '),
    });
});
const ready = computed(
    () => person.value !== null && lasts.value > 0 && reason.value.trim().length >= 10,
);

function finish(text: string, id: string): void {
    const where = queueId.value;
    emit('done', {
        text,
        undo: {
            check: () => Promise.resolve(null),
            run: async () => void (await endPullIn(where, id)),
        },
    });
}
async function run(): Promise<void> {
    const who = person.value;
    if (who === null || !ready.value || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const made = await pullIn(queueId.value, {
            user_id: who.id,
            expires_at: ends.value,
            reason: reason.value.trim(),
        });
        const text = say('pull.done', fill.value);
        if (made.hint !== null && board.can['org.queues.manage']) {
            asking.value = false;
            again.value = { id: who.id, name: who.name, text };
            emit('changed'); // the visit has begun: the board behind the question shows it
        } else finish(text, who.id);
    } catch (problem) {
        error.value = say('failed', { why: whyNot(problem, say('failed_plain')) });
    }
    busy.value = false;
}
/** For good: the visit ends (if there is one) and an ordinary membership begins, each through its own door. */
async function forGood(id: string, name: string, visiting: boolean): Promise<void> {
    busy.value = true;
    error.value = '';
    try {
        if (visiting) await endPullIn(queueId.value, id);
        await makeMember(queueId.value, id);
        emit('done', {
            text: say('pull.permanent_done', { name, queue: queue.value?.name ?? '' }),
            undo: null,
        });
    } catch (problem) {
        error.value = say('failed', { why: whyNot(problem, say('failed_plain')) });
        busy.value = false;
    }
}
</script>

<template>
    <LayerBox
        v-if="again === null"
        :title="queue ? say('pull.title', { queue: queue.name }) : say('queues.pull_any')"
        :sub="
            got === null
                ? ''
                : say(got.waiting === 0 ? 'pull.sub_quiet' : 'pull.sub', {
                      waiting: got.waiting,
                      time: time(got.oldest_wait_seconds ?? 0),
                      eligible: got.eligible_online,
                      online: got.online,
                  })
        "
        testid="pull-in-dialog"
        @close="$emit('close')"
    >
        <label v-if="props.queue === null" class="lf-field">
            <span class="lf-label">{{ say('pull.choose_queue') }}</span>
            <select v-model="queueId" class="lf-input" data-testid="pull-queue">
                <option v-for="one in choices" :key="one.queue_id" :value="one.queue_id">
                    {{ one.name }} · {{ say('queues.hint_short', { count: one.depth }) }}
                </option>
            </select>
        </label>
        <template v-if="queueId !== ''">
            <PersonChoice
                v-model="chosen"
                v-model:words="words"
                :people="people"
                :loading="got === null && error === ''"
                :label="say('pull.agent')"
                :search="say('pull.search')"
                :nobody="say('pull.nobody')"
            />
            <fieldset v-if="got" class="lf-until">
                <legend>{{ say('pull.until') }}</legend>
                <label :class="{ on: until === 'default' }"
                    ><input v-model="until" type="radio" value="default" />
                    {{
                        say(got.default_is_shift_end ? 'pull.shift_end' : 'pull.day_end', {
                            time: clock(got.default_expires_at),
                        })
                    }}</label
                >
                <label :class="{ on: until === 'two' }"
                    ><input v-model="until" type="radio" value="two" />
                    {{ say('pull.two_hours') }}</label
                >
                <label :class="{ on: until === 'custom' }"
                    ><input v-model="until" type="radio" value="custom" />
                    {{ say('pull.custom') }}</label
                >
                <label v-if="until === 'custom'" class="lf-field whole">
                    <span class="sr-only">{{ say('pull.custom_label') }}</span>
                    <input
                        v-model="custom"
                        type="datetime-local"
                        class="lf-input"
                        data-testid="pull-custom"
                    />
                </label>
                <p class="lf-soft">
                    {{
                        until === 'custom' && lasts <= 0
                            ? say('pull.past')
                            : say(got.default_is_shift_end ? 'pull.from_hours' : 'pull.from_day', {
                                  time: clock(got.default_expires_at),
                              })
                    }}
                </p>
            </fieldset>
            <template v-if="person">
                <div
                    v-if="often && board.can['org.queues.manage']"
                    class="lf-hintbox"
                    data-testid="recurring"
                >
                    <p>
                        <b>{{ say('pull.recurring', fill) }}</b>
                    </p>
                    <p>{{ say('pull.recurring_text', fill) }}</p>
                    <button
                        type="button"
                        class="lf-btn small"
                        :disabled="busy"
                        @click="forGood(person.id, person.name, false)"
                    >
                        {{ say('pull.permanent') }}
                    </button>
                </div>
                <p v-if="lasts > 0" class="lf-hintbox">{{ keeps }}</p>
                <p v-if="person.status !== 'online'" class="lf-warnbox">
                    {{ say('pull.away', fill) }}
                </p>
            </template>
            <label class="lf-field">
                <span class="lf-label">{{ say('pull.reason') }}</span>
                <input
                    v-model="reason"
                    type="text"
                    class="lf-input"
                    maxlength="500"
                    aria-describedby="lf-reason-hint"
                    data-testid="pull-reason"
                    @input="reasonIsOurs = false"
                />
                <span id="lf-reason-hint" class="lf-soft">{{ say('pull.reason_hint') }}</span>
            </label>
        </template>
        <p v-if="error && !asking" class="lf-error" role="alert">{{ error }}</p>
        <template #foot>
            <button type="button" class="lf-btn" @click="$emit('close')">
                {{ say('cancel') }}
            </button>
            <button
                type="button"
                class="lf-btn p"
                :disabled="!ready || busy"
                data-testid="pull-do"
                @click="board.phone.value ? (asking = true) : run()"
            >
                {{
                    board.phone.value
                        ? say('reassign.continue')
                        : ends === ''
                          ? say('pull.confirm_do')
                          : say('pull.do', fill)
                }}
            </button>
        </template>
    </LayerBox>
    <LayerBox
        v-else
        :title="say('pull.recurring', { name: again.name, queue: queue?.name ?? '' })"
        :sub="again.text"
        testid="recurring-dialog"
        @close="finish(again.text, again.id)"
    >
        <p>{{ say('pull.recurring_text', { queue: queue?.name ?? '' }) }}</p>
        <p v-if="error" class="lf-error" role="alert">{{ error }}</p>
        <template #foot>
            <button type="button" class="lf-btn" @click="finish(again.text, again.id)">
                {{ say('pull.temporary') }}
            </button>
            <button
                type="button"
                class="lf-btn p"
                :disabled="busy"
                @click="forGood(again.id, again.name, true)"
            >
                {{ say('pull.permanent') }}
            </button>
        </template>
    </LayerBox>
    <ConfirmPopup
        v-if="asking && person"
        weight="others"
        :title="say('pull.confirm', fill)"
        :text="keeps"
        :warning="person.status !== 'online' ? say('pull.away', fill) : ''"
        :verb="say('pull.confirm_do')"
        :busy="busy"
        :error="error"
        @yes="run"
        @no="asking = false"
    />
</template>
