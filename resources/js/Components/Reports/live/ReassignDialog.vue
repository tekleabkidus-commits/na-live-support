<script setup lang="ts">
// B5-C01, C02: give a ticket to somebody. It shows whom the router would pick, so going past the router is a choice and
// not an accident. A drop from the board lands here with the person already chosen.
import { computed, inject, ref } from 'vue';
import { knock } from '../shell/doors';
import ConfirmPopup from './ConfirmPopup.vue';
import { FLOOR } from './floor';
import LayerBox from './LayerBox.vue';
import PersonChoice, { type Person } from './PersonChoice.vue';
import { addNote, reassign, toQueue, whyNot } from './steps';
import type { Done, TicketRow } from './types';
import { useWords } from './words';

const props = defineProps<{ ticket: TicketRow; to?: string }>();
const emit = defineEmits<{ close: []; done: [done: Done] }>();
const { say, time } = useWords();
const board = inject(FLOOR)!;

type Context = {
    current_assignee_id: string | null;
    pick: { id: string; name: string; load: number; capacity: number } | null;
    may: string[];
};
const context = ref<Context | null>(null);
const chosen = ref<string | null>(null);
const words = ref('');
const withNote = ref(false);
const note = ref('');
const asking = ref(false);
const busy = ref(false);
const error = ref('');

const label = computed(() => `#${props.ticket.number}`);
const queue = computed(() =>
    board.floor.value?.queues.find((one) => one.queue_id === props.ticket.queue_id),
);
const holder = computed(
    () => board.floor.value?.agents.find((agent) => agent.id === props.ticket.assignee_id)?.name,
);
const sub = computed(() =>
    say(holder.value ? 'reassign.sub_held' : 'reassign.sub', {
        queue: props.ticket.queue ?? '—',
        customer: props.ticket.customer ?? '—',
        agent: holder.value ?? '',
        time: time((board.now.value - new Date(props.ticket.since).getTime()) / 1000),
    }),
);
const everybody = computed<Person[]>(() => {
    const rank = (person: Person): number =>
        (person.off ? 2 : 0) + (person.status === 'online' ? 0 : 1);
    return (board.floor.value?.agents ?? [])
        .filter((agent) => context.value?.may.includes(agent.id))
        .map((agent) => ({
            id: agent.id,
            name: agent.name,
            status: agent.status,
            load: agent.load,
            capacity: agent.capacity,
            off: agent.load >= agent.capacity,
            note: say(agent.load >= agent.capacity ? 'reassign.at_capacity' : 'reassign.has_room'),
        }))
        .sort((a, b) => rank(a) - rank(b) || a.load - b.load || a.name.localeCompare(b.name));
});
const people = computed(() =>
    everybody.value.filter((one) =>
        one.name.toLowerCase().includes(words.value.trim().toLowerCase()),
    ),
);
const person = computed(
    () => everybody.value.find((one) => one.id === chosen.value && !one.off) ?? null,
);

void knock<Context>(`/reports/live/tickets/${props.ticket.id}/reassign`)
    .then((got) => {
        context.value = got;
        if (props.to && got.may.includes(props.to)) chosen.value = props.to;
    })
    .catch((reason: unknown) => {
        error.value = whyNot(reason, say('failed_plain'));
        context.value = { current_assignee_id: null, pick: null, may: [] };
    });

async function run(): Promise<void> {
    const to = person.value;
    if (to === null || busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const made = await reassign(props.ticket.id, to.id);
        const saved =
            !withNote.value || note.value.trim() === ''
                ? true
                : await addNote(props.ticket, note.value.trim()).then(
                      () => true,
                      () => false,
                  );
        emit('done', {
            text: say(saved ? 'reassign.done' : 'reassign.done_note_failed', {
                ticket: label.value,
                name: to.name,
            }),
            undo: {
                check: async () => {
                    const can = await knock<{ allowed: boolean; reason: string | null }>(
                        `/reports/live/tickets/${props.ticket.id}/undo/${made.record_id}`,
                    );
                    return can.allowed ? null : say(`undo.${can.reason ?? 'moved'}`);
                },
                // The opposite step through the same doors: the ticket carries both moves (owner ruling, B5-S02 §E).
                run: async () => {
                    if (made.old_assignee_id === null) await toQueue(props.ticket.id);
                    else await reassign(props.ticket.id, made.old_assignee_id);
                },
            },
        });
    } catch (reason) {
        error.value = say('failed', { why: whyNot(reason, say('failed_plain')) });
        busy.value = false;
    }
}
</script>

<template>
    <LayerBox
        :title="say('reassign.title', { ticket: label })"
        :sub="sub"
        testid="reassign-dialog"
        @close="$emit('close')"
    >
        <div v-if="ticket.assignee_id === null" class="lf-pick" data-testid="router-pick">
            <p class="lf-label">{{ say('reassign.router') }}</p>
            <p v-if="context?.pick">
                <b>{{ context.pick.name }}</b>
                <span
                    >{{ queue ? say(`reassign.router_why.${queue.strategy}`) + ' · ' : ''
                    }}{{
                        say('agents.load_words', {
                            load: context.pick.load,
                            capacity: context.pick.capacity,
                        })
                    }}</span
                >
            </p>
            <p v-else-if="context !== null">{{ say('reassign.router_none') }}</p>
            <span v-else class="lf-bone" style="width: 60%" aria-hidden="true"></span>
        </div>
        <PersonChoice
            v-model="chosen"
            v-model:words="words"
            :people="people"
            :loading="context === null"
            :label="say(ticket.assignee_id === null ? 'reassign.to' : 'reassign.to_again')"
            :search="say('reassign.search')"
            :nobody="say('reassign.nobody')"
        />
        <p class="lf-warnbox">
            {{
                queue && ticket.assignee_id === null
                    ? say('reassign.bypass', {
                          queue: queue.name,
                          strategy: say(`queues.strategy_words.${queue.strategy}`),
                      })
                    : say('reassign.bypass_held')
            }}
        </p>
        <template v-if="board.can['tickets.note']">
            <label class="lf-check"
                ><input v-model="withNote" type="checkbox" data-testid="with-note" />
                {{ say('reassign.note') }}</label
            >
            <label v-if="withNote" class="lf-field">
                <span class="sr-only">{{ say('reassign.note_label') }}</span>
                <textarea v-model="note" rows="2" maxlength="2000" class="lf-notebox"></textarea>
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
                :disabled="person === null || busy"
                data-testid="reassign-do"
                @click="board.phone.value ? (asking = true) : run()"
            >
                {{
                    board.phone.value
                        ? say('reassign.continue')
                        : person
                          ? say('reassign.do', { name: person.name })
                          : say('reassign.choose')
                }}
            </button>
        </template>
    </LayerBox>
    <ConfirmPopup
        v-if="asking && person"
        weight="reversible"
        :title="say('reassign.confirm', { name: person.name })"
        :text="
            say('reassign.confirm_text', {
                ticket: label,
                queue: ticket.queue ?? '—',
                name: person.name,
                load: person.load + 1,
                capacity: person.capacity,
            })
        "
        :verb="say('reassign.confirm_do')"
        :busy="busy"
        :error="error"
        @yes="run"
        @no="asking = false"
    />
</template>
