<script setup lang="ts">
// Doc 15 FR-10, FR-11 (B5-S01 §B … §E, B5-S02): the supervisor's live floor. Reading order: key numbers, queues, agents,
// alerts. Every number comes from one picture of the server, so two parts can never contradict each other; every step goes
// through the door of the document that owns it, and says what it did with a way back.
import { computed, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import LiveMark from '../../Components/Reports/LiveMark.vue';
import type { ChartCopy, Formula } from '../../Components/Reports/types';
import AgentGrid from '../../Components/Reports/live/AgentGrid.vue';
import AlertRail from '../../Components/Reports/live/AlertRail.vue';
import BroadcastDialog from '../../Components/Reports/live/BroadcastDialog.vue';
import ConfirmPopup from '../../Components/Reports/live/ConfirmPopup.vue';
import KpiTile from '../../Components/Reports/live/KpiTile.vue';
import LayerBox from '../../Components/Reports/live/LayerBox.vue';
import PullInDialog from '../../Components/Reports/live/PullInDialog.vue';
import QueueTable from '../../Components/Reports/live/QueueTable.vue';
import ReassignDialog from '../../Components/Reports/live/ReassignDialog.vue';
import StatusDialog from '../../Components/Reports/live/StatusDialog.vue';
import TicketList from '../../Components/Reports/live/TicketList.vue';
import UndoToast from '../../Components/Reports/live/UndoToast.vue';
import { FLOOR, type Dragging } from '../../Components/Reports/live/floor';
import '../../Components/Reports/live/live.css';
import { endPullIn, pullIn, reassign, toQueue, whyNot } from '../../Components/Reports/live/steps';
import type {
    AgentRow,
    Done,
    QueuePage,
    Step,
    TicketRow,
    TileKey,
} from '../../Components/Reports/live/types';
import { useAnnouncer, type Deadline } from '../../Components/Reports/live/useAnnouncer';
import { useFloor } from '../../Components/Reports/live/useFloor';
import { WORDS, wordsOf } from '../../Components/Reports/live/words';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import { knock } from '../../Components/Reports/shell/doors';
import type { Copy } from '../../Components/Reports/shell/words';
import type { SocketAddress } from '../../lib/liveSocket';

const props = defineProps<{
    copy: Copy;
    live: Copy;
    record: Record<string, string>;
    charts: ChartCopy;
    formulas: Record<TileKey, Formula>;
    can: Record<string, boolean>;
    timezone: string;
    tenantId: string;
    userId: string;
    userName: string;
    realtime: SocketAddress | null;
}>();

const words = wordsOf(props.live, props.timezone);
const { say, time } = words;
provide(WORDS, words);

const TILES: TileKey[] = [
    'waiting',
    'oldest_wait',
    'active_chats',
    'agents_online',
    'sla_at_risk',
    'breaches_today',
];

// ── the picture ───────────────────────────────────────────────────────────
const department = ref(new URLSearchParams(window.location.search).get('department') ?? '');
const live = useFloor({
    address: props.realtime,
    tenantId: props.tenantId,
    userId: props.userId,
    department,
    onFloor: (floor, before) => announcer.hear(floor, before),
});
const { floor, now, trouble, stale, gone, ageSeconds } = live;
const polling = computed(() => trouble.value === 'socket' || trouble.value === 'store');
const tick = computed(() => floor.value?.version);

function choose(): void {
    const address = new URL(window.location.href);
    if (department.value === '') address.searchParams.delete('department');
    else address.searchParams.set('department', department.value);
    window.history.replaceState(window.history.state, '', address);
    void live.refresh();
}
const updated = computed(() => {
    if (floor.value === null) return say('loading');
    const which = phone.value ? 'updated_short' : 'updated';
    if (ageSeconds.value < 1) return say(`${which}_now`);
    return say(which, {
        age:
            ageSeconds.value < 60
                ? say('old', { seconds: ageSeconds.value })
                : time(ageSeconds.value),
    });
});

// ── what a screen reader hears (Doc 15 §13) ───────────────────────────────
const announcer = useAnnouncer({
    batch: (count, first) => say(count === 1 ? 'say.one' : 'say.many', { count, first }),
    now: () => now.value,
    deadlines: (): Deadline[] => [
        ...(floor.value?.agents ?? []).flatMap((agent) =>
            agent.queues
                .filter((queue) => queue.until !== null)
                .map((queue) => ({
                    id: `${agent.id}:${queue.queue_id}:${queue.until}`,
                    until: new Date(queue.until ?? 0).getTime(),
                    words: (left: number | null) =>
                        say(left === null ? 'say.temporary_over' : 'say.temporary', {
                            name: agent.name,
                            queue: queue.name,
                            time: time((left ?? 0) * 60),
                        }),
                })),
        ),
        ...(floor.value?.alerts ?? [])
            .filter((alert) => alert.kind === 'window_closing' && alert.until && !alert.hidden)
            .map((alert) => ({
                id: alert.id,
                until: new Date(alert.until ?? 0).getTime(),
                words: (left: number | null) =>
                    say(left === null ? 'say.window_over' : 'say.window', {
                        ticket: alert.text.split(' ')[0] ?? '',
                        time: time((left ?? 0) * 60),
                    }),
            })),
    ],
});
const { polite, urgent } = announcer;
watch(trouble, (is, was) => {
    if (is !== null && was === null)
        announcer.say(`${say(`degraded.${is}`)} ${say(`degraded.${is}_text`)}`);
    if (is === null && was !== null) announcer.say(say('degraded.back'));
});

// ── phone, pointer ────────────────────────────────────────────────────────
const small = window.matchMedia('(max-width: 767px)');
const phone = ref(small.matches);
const onSize = (event: MediaQueryListEvent): void => void (phone.value = event.matches);
onMounted(() => small.addEventListener('change', onSize));
onBeforeUnmount(() => small.removeEventListener('change', onSize));
const canDrag =
    props.can['supervision.reassign'] === true &&
    window.matchMedia('(hover: hover) and (pointer: fine)').matches;

// ── the board and its steps ───────────────────────────────────────────────
const opened = ref<string | null>(null);
const person = ref<{ id: string; name: string } | null>(null);
const step = ref<Step | null>(null);
const dragging = ref<Dragging>(null);
const busy = ref(false);
const error = ref('');
const done = ref<{ id: number; done: Done } | null>(null);
const openedQueue = computed(
    () => floor.value?.queues.find((queue) => queue.queue_id === opened.value) ?? null,
);

function start(next: Step): void {
    error.value = '';
    busy.value = false;
    step.value = next;
}
let count = 0;
function tell(what: Done): void {
    done.value = { id: ++count, done: what };
    announcer.say(what.undo === null ? what.text : `${what.text}. ${say('undo.offer')}`);
}
function finish(what: Done): void {
    step.value = null;
    tell(what);
    void live.refresh();
}
function openQueue(queueId: string): void {
    opened.value = queueId;
    if (!phone.value)
        requestAnimationFrame(() =>
            document
                .getElementById('lf-queues')
                ?.closest('section')
                ?.scrollIntoView({ block: 'start' }),
        );
}
provide(FLOOR, {
    floor,
    now,
    can: props.can,
    userId: props.userId,
    userName: props.userName,
    record: props.record,
    phone,
    canDrag,
    dragging,
    start,
    openQueue,
});

/** B5-C02: a drop is a short way into the dialog, never around it. Whoever has no room refuses, and says why. */
async function dropped(agent: AgentRow): Promise<void> {
    const held = dragging.value;
    dragging.value = null;
    if (held === null) return;
    if (agent.status !== 'online' || agent.load >= agent.capacity) {
        tell({
            text: say(agent.status === 'online' ? 'say.refused_full' : 'say.refused_away', {
                name: agent.name,
                load: agent.load,
                capacity: agent.capacity,
            }),
            undo: null,
        });
        return;
    }
    let ticket: TicketRow | undefined;
    if ('ticket' in held) ticket = held.ticket;
    else {
        try {
            ticket = (await knock<QueuePage>(`/reports/live/queues/${held.queue.queue_id}`))
                .tickets[0];
        } catch (reason) {
            tell({ text: say('failed', { why: whyNot(reason, say('failed_plain')) }), undo: null });
            return;
        }
        if (ticket === undefined) return tell({ text: say('tickets.none'), undo: null });
    }
    start({ kind: 'reassign', ticket, to: agent.id });
}

async function giveBack(ticket: TicketRow): Promise<void> {
    const holder = ticket.assignee_id;
    await run(() => toQueue(ticket.id), {
        text: say('reassign.returned', { ticket: `#${ticket.number}` }),
        undo:
            holder === null || !props.can['supervision.reassign']
                ? null
                : {
                      check: () => Promise.resolve(null),
                      run: async () => void (await reassign(ticket.id, holder)),
                  },
    });
}
async function endVisit(
    queueId: string,
    queue: string,
    agent: { id: string; name: string },
): Promise<void> {
    const until = floor.value?.agents
        .find((one) => one.id === agent.id)
        ?.queues.find((one) => one.queue_id === queueId)?.until;
    await run(() => endPullIn(queueId, agent.id), {
        text: say('pull.ended', { name: agent.name, queue }),
        undo: until
            ? {
                  check: () =>
                      Promise.resolve(
                          new Date(until).getTime() > now.value ? null : say('undo.over'),
                      ),
                  run: async () =>
                      void (await pullIn(queueId, {
                          user_id: agent.id,
                          expires_at: until,
                          reason: say('pull.reason_undo', { queue }),
                      })),
              }
            : null,
    });
}
async function run(action: () => Promise<unknown>, what: Done): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        await action();
        finish(what);
    } catch (reason) {
        error.value = say('failed', { why: whyNot(reason, say('failed_plain')) });
    }
    busy.value = false;
}
const signIn = (): void => window.location.assign('/login');
</script>

<template>
    <ReportShell :copy="copy" active="live" :title="say('title')">
        <template #sub>
            <span class="lf-head">
                <LiveMark
                    :label="
                        say(
                            polling
                                ? 'mark.polling'
                                : stale || trouble
                                  ? 'mark.stale'
                                  : 'mark.live',
                        )
                    "
                    :state="polling ? 'polling' : stale || trouble ? 'stale' : 'live'"
                    data-testid="board-mark"
                />
                <span data-testid="updated">{{ updated }}</span>
            </span>
        </template>
        <template #actions>
            <label
                v-if="floor && (floor.departments.length > 1 || department !== '')"
                class="lf-dept"
            >
                <span class="sr-only">{{ say('department') }}</span>
                <select v-model="department" data-testid="department" @change="choose">
                    <option value="">{{ say('all_departments') }}</option>
                    <option v-for="one in floor.departments" :key="one.id" :value="one.id">
                        {{ one.name }}
                    </option>
                </select>
            </label>
            <a
                v-if="can['reports.dashboards.create'] && !phone"
                class="rp-btn"
                href="/reports/dashboards#walls"
                data-testid="tv"
                ><span aria-hidden="true">▣</span> {{ say('tv') }}</a
            >
        </template>

        <div class="sr-only" aria-live="polite" data-testid="polite">{{ polite }}</div>
        <div class="sr-only" aria-live="assertive" data-testid="assertive">{{ urgent }}</div>

        <div v-if="gone" class="lf-banner" role="alert" data-testid="gone">
            <p>{{ say(`degraded.${gone}`) }}</p>
            <button v-if="gone === 'signed_out'" type="button" class="lf-btn" @click="signIn">
                {{ say('sign_in') }}
            </button>
        </div>
        <div v-else-if="trouble" class="lf-banner" data-testid="degraded" :data-trouble="trouble">
            <p>
                <b>{{ say(`degraded.${trouble}`) }}</b> {{ say(`degraded.${trouble}_text`) }}
            </p>
            <button type="button" class="lf-btn" data-testid="reconnect" @click="live.reconnect()">
                {{ say('degraded.reconnect') }}
            </button>
        </div>
        <p v-if="phone" class="lf-hint">{{ say('phone_hint') }}</p>

        <section class="lf-strip" :aria-label="say('tile.strip')" :aria-busy="floor === null">
            <KpiTile
                v-for="name in TILES"
                :key="name"
                :name="name"
                :tile="floor?.tiles[name] ?? null"
                :stale="stale"
                :age="ageSeconds"
                :polling="polling"
                :one-department="department !== ''"
                :formula="formulas[name]"
                :charts="charts"
                @retry="live.refresh()"
            />
        </section>

        <div class="lf-board">
            <!-- while a ticket is in the hand the people come up to it (B5-C02) -->
            <div class="lf-main" :class="{ carrying: dragging !== null }">
                <QueueTable
                    :open="phone ? null : opened"
                    @toggle="opened = $event"
                    @retry="live.refresh()"
                />
                <AgentGrid
                    @tickets="person = { id: $event.id, name: $event.name }"
                    @dropped="dropped"
                    @retry="live.refresh()"
                />
            </div>
            <AlertRail :polling="polling" :stale="stale" @retry="live.refresh()" />
        </div>
    </ReportShell>

    <!-- the tickets behind a row: on a phone for a queue, everywhere for a person -->
    <LayerBox
        v-if="phone && openedQueue"
        :title="say('tickets.in_queue', { queue: openedQueue.name })"
        :sub="openedQueue.department"
        testid="queue-sheet"
        @close="opened = null"
    >
        <TicketList :queue-id="openedQueue.queue_id" />
        <template v-if="can['org.queues.pull_in'] || can['supervision.broadcast']" #foot>
            <button
                v-if="can['supervision.broadcast']"
                type="button"
                class="lf-btn"
                @click="start({ kind: 'broadcast', queue: openedQueue })"
            >
                {{ say('queues.message') }}
            </button>
            <button
                v-if="can['org.queues.pull_in'] && openedQueue.is_active"
                type="button"
                class="lf-btn p"
                @click="start({ kind: 'pull', queue: openedQueue })"
            >
                {{ say('queues.pull_any') }}
            </button>
        </template>
    </LayerBox>
    <LayerBox
        v-if="person"
        wide
        :title="say('tickets.of_agent', { name: person.name })"
        testid="agent-sheet"
        @close="person = null"
    >
        <TicketList :agent="person" />
    </LayerBox>

    <ReassignDialog
        v-if="step?.kind === 'reassign'"
        :key="step.ticket.id"
        :ticket="step.ticket"
        :to="step.to"
        @close="step = null"
        @done="finish"
    />
    <PullInDialog
        v-else-if="step?.kind === 'pull'"
        :queue="step.queue"
        @close="step = null"
        @changed="live.refresh()"
        @done="finish"
    />
    <StatusDialog
        v-else-if="step?.kind === 'status'"
        :agent="step.agent"
        @close="step = null"
        @done="finish"
    />
    <BroadcastDialog
        v-else-if="step?.kind === 'broadcast'"
        :queue="step.queue"
        @close="step = null"
        @done="finish"
    />
    <ConfirmPopup
        v-else-if="step?.kind === 'return'"
        weight="reversible"
        :title="say('reassign.return_confirm', { ticket: `#${step.ticket.number}` })"
        :text="
            say('reassign.return_text', {
                ticket: `#${step.ticket.number}`,
                agent: step.agent,
                queue: step.ticket.queue ?? '—',
            })
        "
        :verb="say('reassign.return_do')"
        :busy="busy"
        :error="error"
        @yes="giveBack(step.ticket)"
        @no="step = null"
    />
    <ConfirmPopup
        v-else-if="step?.kind === 'end_pull'"
        weight="others"
        :title="say('pull.end_confirm', { name: step.agent.name, queue: step.queue })"
        :text="say('pull.end_text', { queue: step.queue })"
        :verb="say('pull.end_do')"
        :busy="busy"
        :error="error"
        @yes="endVisit(step.queueId, step.queue, step.agent)"
        @no="step = null"
    />

    <Teleport to="body">
        <UndoToast
            v-if="done"
            :key="done.id"
            :done="done.done"
            :version="tick"
            @gone="done = null"
            @undone="finish({ text: $event, undo: null })"
        />
    </Teleport>
</template>
