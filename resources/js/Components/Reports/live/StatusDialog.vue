<script setup lang="ts">
// B5-C06: set somebody's status. They see who did it, and can change it back.
import { computed, inject, ref } from 'vue';
import ConfirmPopup from './ConfirmPopup.vue';
import { FLOOR } from './floor';
import LayerBox from './LayerBox.vue';
import { forceStatus, whyNot } from './steps';
import type { AgentRow, Done } from './types';
import { useWords } from './words';

const props = defineProps<{ agent: AgentRow }>();
const emit = defineEmits<{ close: []; done: [done: Done] }>();
const { say, time } = useWords();
const board = inject(FLOOR)!;

const CHOICES = ['online', 'away', 'offline'] as const;
const was = props.agent.status;
const lost = props.agent.origin === 'lost';
const chosen = ref<(typeof CHOICES)[number]>(
    was === 'online' ? 'away' : lost ? 'offline' : 'online',
);
const asking = ref(false);
const busy = ref(false);
const error = ref('');
const pill = (status: string): string => say(`status.${status}`);
const sub = computed(() => {
    const since =
        props.agent.since === null
            ? 0
            : (board.now.value - new Date(props.agent.since).getTime()) / 1000;
    const parts = [
        say('status.now', { status: lost ? say('agents.lost_pill') : pill(was) }),
        ...(props.agent.since ? [say('status.since', { time: time(since) })] : []),
        ...(props.agent.load > 0
            ? [
                  props.agent.load === 1
                      ? say('status.holds_one')
                      : say('status.holds', { count: props.agent.load }),
              ]
            : []),
    ];
    return parts.join(' · ');
});
const fill = computed(() => ({ name: props.agent.name, status: pill(chosen.value) }));

async function run(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    const now = chosen.value;
    try {
        await forceStatus(props.agent.id, now);
        emit('done', {
            text: say('status.done', fill.value),
            undo: {
                check: () => {
                    const agent = board.floor.value?.agents.find(
                        (one) => one.id === props.agent.id,
                    );
                    // Whoever changed it since has the last word.
                    const ours =
                        agent === undefined || (agent.status === now && agent.origin === 'forced');
                    return Promise.resolve(ours ? null : say('undo.changed'));
                },
                run: async () => void (await forceStatus(props.agent.id, was)),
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
        :title="say('status.title', { name: agent.name })"
        :sub="sub"
        testid="status-dialog"
        @close="$emit('close')"
    >
        <fieldset class="lf-until three">
            <legend class="sr-only">{{ say('status.choice') }}</legend>
            <label
                v-for="status in CHOICES"
                :key="status"
                :class="{ on: chosen === status, off: status === was && !lost }"
            >
                <input
                    v-model="chosen"
                    type="radio"
                    name="lf-status"
                    :value="status"
                    :disabled="status === was && !lost"
                />
                <span aria-hidden="true">{{
                    status === 'online' ? '●' : status === 'away' ? '◐' : '○'
                }}</span>
                {{ pill(status) }}
            </label>
        </fieldset>
        <p class="lf-hintbox">
            {{ say('status.text', fill)
            }}<template v-if="lost && agent.load > 0">{{ ' ' + say('status.text_lost') }}</template>
        </p>
        <p v-if="lost && chosen === 'online'" class="lf-warnbox">
            {{ say('status.online_lost', fill) }}
        </p>
        <p v-if="error && !asking" class="lf-error" role="alert">{{ error }}</p>
        <template #foot>
            <button type="button" class="lf-btn" @click="$emit('close')">
                {{ say('cancel') }}
            </button>
            <button
                type="button"
                class="lf-btn p"
                :disabled="busy"
                data-testid="status-do"
                @click="board.phone.value ? (asking = true) : run()"
            >
                {{ say('status.do', fill) }}
            </button>
        </template>
    </LayerBox>
    <ConfirmPopup
        v-if="asking"
        weight="reversible"
        :title="say('status.confirm', fill)"
        :text="say(`status.confirm_text.${chosen}`, fill)"
        :verb="say('status.do', fill)"
        :busy="busy"
        :error="error"
        @yes="run"
        @no="asking = false"
    />
</template>
