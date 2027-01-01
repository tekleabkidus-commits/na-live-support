<script setup lang="ts">
// B5-I11: the last runs of one schedule. The ones without a file stay in the list, with the reason and a way to repair it.
import { computed, onBeforeUnmount, onMounted, ref, toRef, useId } from 'vue';
import { DoorError, knock } from '../shell/doors';
import { useDialog } from '../shell/useDialog';
import type { Say } from '../shell/words';
import type { Run, Schedule } from './exports';

const props = defineProps<{ schedule: Schedule; say: Say }>();
const emit = defineEmits<{ close: [] }>();

type Answer = { runs: Run[]; more: boolean };
const id = useId();
const box = ref<HTMLElement | null>(null);
useDialog(toRef(true), box, () => emit('close'));
const answer = ref<Answer | null>(null);
const wrong = ref('');
const busy = ref(false);
const said = ref('');
const runs = computed(() => answer.value?.runs ?? []);
const TONE = { delivered: 'good', failed: 'bad', missed: 'warn', running: 'calm' } as const;
const MARK = { delivered: '✓', failed: '▲', missed: '◷', running: '…' } as const;

let timer: ReturnType<typeof setTimeout> | undefined;
function plan(): void {
    clearTimeout(timer);
    if (runs.value.some((one) => one.outcome === 'running'))
        timer = setTimeout(() => void load(), 2500);
}
async function load(): Promise<void> {
    wrong.value = '';
    try {
        answer.value = await knock<Answer>(`/reports/schedules/${props.schedule.id}/history`);
    } catch {
        wrong.value = props.say('history.failed_load');
    }
    plan();
}
async function send(run: Run): Promise<void> {
    busy.value = true;
    wrong.value = '';
    try {
        answer.value = await knock<Answer>(`/reports/schedules/${props.schedule.id}/send`, {
            method: 'POST',
            body: { delivery: run.id },
        });
        said.value = props.say('history.sending');
    } catch (error) {
        wrong.value =
            error instanceof DoorError && error.message !== ''
                ? error.message
                : props.say('page.action_failed');
    }
    busy.value = false;
    plan();
}
onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Teleport to="body">
        <div class="rp-veil rx-veil" @click.self="emit('close')">
            <div
                ref="box"
                class="rx-box"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id"
                tabindex="-1"
                data-testid="schedule-history"
            >
                <header class="rx-head">
                    <div>
                        <h2 :id="id" class="rx-title">
                            {{ say('history.title', { name: schedule.name }) }}
                        </h2>
                        <p class="rx-sub">{{ schedule.when }}</p>
                    </div>
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('schedules.close')"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>
                <div class="rx-runs">
                    <p v-if="wrong" class="rx-wrong" role="alert">
                        {{ wrong }}
                        <button v-if="answer === null" type="button" class="rp-link" @click="load">
                            {{ say('history.retry') }}
                        </button>
                    </p>
                    <p v-else-if="said" class="rx-note rx-run" role="status">{{ said }}</p>
                    <p v-if="answer === null && !wrong" class="rx-note rx-run" role="status">
                        {{ say('history.loading') }}
                    </p>
                    <p v-if="answer !== null && runs.length === 0" class="rx-note rx-run">
                        {{ say('history.empty') }}
                    </p>
                    <ul v-if="runs.length > 0">
                        <li
                            v-for="run in runs"
                            :key="run.id"
                            class="rx-run"
                            :data-outcome="run.outcome"
                        >
                            <span class="rx-mono">{{ run.day }} {{ run.time }}</span>
                            <span class="rx-badge" :class="TONE[run.outcome]"
                                ><span aria-hidden="true">{{ MARK[run.outcome] }}</span>
                                {{ say('history.' + run.outcome) }}</span
                            >
                            <span class="rx-run-t">
                                <span :title="run.names?.join(', ')">{{
                                    run.recipients ?? run.why
                                }}</span>
                                <em v-for="line in run.left_out" :key="line">{{ line }}</em>
                            </span>
                            <button
                                v-if="run.may_send"
                                type="button"
                                class="rp-btn"
                                :disabled="busy"
                                data-testid="send-now"
                                :aria-label="`${say('history.send_now')}: ${run.day}`"
                                @click="send(run)"
                            >
                                {{ say('history.send_now') }}
                            </button>
                        </li>
                    </ul>
                </div>
                <footer class="rx-runs-n">
                    {{ say('history.note')
                    }}<template v-if="answer?.more">{{ ' ' + say('history.more') }}</template>
                </footer>
            </div>
        </div>
    </Teleport>
</template>
