<script setup lang="ts">
// B5-B04 … B07: who is on the floor. The status says who set it; the load stands beside its limit. What a person did
// today is a column only for a reader with that right; for others the column does not exist, and one line says why.
import { computed, inject, ref } from 'vue';
import { formatValue } from '../format';
import { FLOOR } from './floor';
import RowMenu, { type MenuItem } from './RowMenu.vue';
import TimeLeft from './TimeLeft.vue';
import type { AgentRow } from './types';
import { useWords } from './words';

const emit = defineEmits<{ tickets: [agent: AgentRow]; dropped: [agent: AgentRow]; retry: [] }>();
const { say, time, initials } = useWords();
const board = inject(FLOOR)!;
const FIRST = 8;
const PHONE_FIRST = 4;

const all = ref(false);
const over = ref<string | null>(null);
const failed = computed(() => board.floor.value?.failed.includes('agents') ?? false);
const rows = computed(() => board.floor.value?.agents ?? []);
const first = computed(() => (board.phone.value ? PHONE_FIRST : FIRST));
// While a ticket is in the hand every person is a target, also the ones further down.
const shown = computed(() =>
    all.value || board.dragging.value !== null ? rows.value : rows.value.slice(0, first.value),
);
const online = computed(() => rows.value.filter((agent) => agent.status === 'online').length);
const figures = computed(() => rows.value.some((agent) => agent.today !== undefined));

const seconds = (iso: string | null): number =>
    iso === null ? 0 : (board.now.value - new Date(iso).getTime()) / 1000;
const temporary = (agent: AgentRow) => agent.queues.filter((queue) => queue.until !== null);
const lost = (agent: AgentRow): boolean => agent.origin === 'lost';
const full = (agent: AgentRow): boolean => agent.load >= agent.capacity;

function origin(agent: AgentRow): string {
    if (agent.origin === 'forced')
        return agent.set_by
            ? say('agents.set_by', { name: agent.set_by })
            : say('agents.set_by_someone');
    if (agent.status !== 'away' || lost(agent)) return '';
    return say(agent.origin === 'idle' ? 'agents.idle' : 'agents.self');
}
function lostWords(agent: AgentRow): string {
    const held =
        agent.load === 0
            ? ''
            : ` · ${agent.load === 1 ? say('agents.lost_ticket_one') : say('agents.lost_tickets', { count: agent.load })}`;
    return say('agents.lost_since', { time: time(seconds(agent.since)) }) + held;
}
/** What the row says beside the name when nothing more urgent stands there: language and queues, as drawn. */
function about(agent: AgentRow): string {
    const queues = agent.queues.filter((queue) => queue.until === null).map((queue) => queue.name);
    return [
        ...agent.languages,
        queues.length > 2
            ? `${queues.slice(0, 2).join(', ')} +${queues.length - 2}`
            : queues.join(', '),
    ]
        .filter(Boolean)
        .join(' · ');
}

function items(agent: AgentRow): MenuItem[] {
    return [
        { key: 'tickets', glyph: '▤', label: say('agents.see_tickets') },
        ...(board.can['supervision.agent_status.force'] && agent.id !== board.userId
            ? [{ key: 'status', glyph: '◉', label: say('agents.set_status') }]
            : []),
        ...(board.can['org.queues.pull_in']
            ? temporary(agent).map((queue) => ({
                  key: `end:${queue.queue_id}`,
                  glyph: '⏏',
                  label: say('agents.end_pull_in', { queue: queue.name }),
              }))
            : []),
    ];
}
function pick(key: string, agent: AgentRow): void {
    if (key === 'tickets') emit('tickets', agent);
    if (key === 'status') board.start({ kind: 'status', agent });
    const queue = agent.queues.find((one) => key === `end:${one.queue_id}`);
    if (queue) {
        board.start({ kind: 'end_pull', queueId: queue.queue_id, queue: queue.name, agent });
    }
}
function hover(event: DragEvent, agent: AgentRow): void {
    if (board.dragging.value === null) return;
    // A person without room still takes the drop, to be told why it is refused (C02).
    event.preventDefault();
    over.value = agent.id;
}
function drop(event: DragEvent, agent: AgentRow): void {
    event.preventDefault();
    over.value = null;
    emit('dropped', agent);
}
function dropWords(agent: AgentRow): string {
    if (agent.status !== 'online') return say('agents.not_here');
    return say(full(agent) ? 'agents.full' : 'agents.room', {
        load: agent.load,
        capacity: agent.capacity,
    });
}
</script>

<template>
    <section class="lf-card" aria-labelledby="lf-agents" data-testid="agents">
        <header class="lf-card-h">
            <h2 id="lf-agents">{{ say('agents.title') }}</h2>
            <p v-if="rows.length > 0" class="lf-card-n" :class="{ end: board.phone.value }">
                {{
                    board.phone.value
                        ? say('agents.online', { online, all: rows.length })
                        : say('agents.shown', { shown: shown.length, all: rows.length })
                }}
            </p>
            <p
                v-if="board.floor.value && !board.phone.value"
                class="lf-card-n end"
                data-testid="people-right"
            >
                <span aria-hidden="true">{{ board.floor.value.people ? '👁' : '🔒' }}</span>
                {{ say(board.floor.value.people ? 'agents.individual' : 'agents.restricted') }}
            </p>
        </header>
        <div v-if="board.floor.value === null" class="lf-bones" aria-hidden="true">
            <span v-for="n in 5" :key="n" class="lf-bone row"></span>
        </div>
        <div v-else-if="failed" class="lf-part-failed">
            <span>{{ say('agents.failed') }}</span>
            <button type="button" class="lf-btn small" @click="$emit('retry')">
                {{ say('retry') }}
            </button>
        </div>
        <p v-else-if="rows.length === 0" class="lf-none pad">{{ say('agents.none') }}</p>

        <ul v-else-if="board.phone.value" class="lf-qlist">
            <li
                v-for="agent in shown"
                :key="agent.id"
                :class="{ lost: lost(agent) }"
                class="lf-arow"
                :data-agent="agent.name"
            >
                <button type="button" class="lf-amain" @click="$emit('tickets', agent)">
                    <span class="lf-face" aria-hidden="true">{{ initials(agent.name) }}</span>
                    <span class="lf-atext">
                        <b>{{ agent.name }}</b>
                        <span v-if="lost(agent)" class="lf-lost"
                            ><span aria-hidden="true">⚑</span> {{ say('agents.lost_pill') }} ·
                            {{ lostWords(agent) }}</span
                        >
                        <span v-else
                            >{{ say(`agents.${agent.status}_pill`)
                            }}<template v-if="agent.since">
                                · {{ time(seconds(agent.since)) }}</template
                            ><template v-if="origin(agent)"> · {{ origin(agent) }}</template></span
                        >
                        <span v-if="agent.today" class="lf-afig"
                            >{{ say('agents.handled') }} {{ agent.today.handled }} ·
                            {{ say('agents.resolved') }} {{ agent.today.resolved }} ·
                            {{ say('agents.csat') }}
                            {{ formatValue(agent.today.csat, 'score') }}</span
                        >
                        <span
                            v-if="temporary(agent).length > 0 || agent.own_capacity"
                            class="lf-qsub"
                        >
                            <TimeLeft
                                v-for="queue in temporary(agent)"
                                :key="queue.queue_id"
                                :until="queue.until ?? ''"
                                :queue="queue.name"
                                :now="board.now.value"
                            />
                            <span v-if="agent.own_capacity" class="lf-chip lined">{{
                                say('agents.cap', { count: agent.capacity })
                            }}</span>
                        </span>
                    </span>
                    <span class="lf-num"
                        ><span aria-hidden="true">{{ agent.load }}/{{ agent.capacity }}</span
                        ><span class="sr-only">{{
                            say('agents.load_words', { load: agent.load, capacity: agent.capacity })
                        }}</span></span
                    >
                </button>
                <RowMenu
                    :label="say('more', { name: agent.name })"
                    :items="items(agent)"
                    @pick="pick($event, agent)"
                />
            </li>
        </ul>
        <div v-else class="lf-scroll">
            <table class="lf-table agents">
                <caption class="sr-only">
                    {{
                        say('agents.title')
                    }}
                </caption>
                <thead>
                    <tr>
                        <th scope="col">{{ say('agents.agent') }}</th>
                        <th scope="col">{{ say('agents.load') }}</th>
                        <th scope="col" class="n">{{ say('agents.in_status') }}</th>
                        <template v-if="figures">
                            <th scope="col" class="n" :title="say('agents.today')">
                                {{ say('agents.handled') }}
                            </th>
                            <th scope="col" class="n" :title="say('agents.today')">
                                {{ say('agents.resolved') }}
                            </th>
                            <th scope="col" class="n" :title="say('agents.today')">
                                {{ say('agents.csat') }}
                            </th>
                        </template>
                        <th scope="col">
                            <span class="sr-only">{{ say('queues.actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="agent in shown"
                        :key="agent.id"
                        :data-agent="agent.name"
                        :class="{
                            lost: lost(agent) && agent.load > 0,
                            target: board.dragging.value !== null,
                            full:
                                board.dragging.value !== null &&
                                (full(agent) || agent.status !== 'online'),
                            over: over === agent.id,
                        }"
                        @dragover="hover($event, agent)"
                        @dragleave="over = over === agent.id ? null : over"
                        @drop="drop($event, agent)"
                    >
                        <th scope="row">
                            <div class="lf-qcell">
                                <span class="lf-face" aria-hidden="true">{{
                                    initials(agent.name)
                                }}</span>
                                <b>{{ agent.name }}</b>
                                <span v-if="board.dragging.value !== null" class="lf-droptext">{{
                                    dropWords(agent)
                                }}</span>
                                <template v-else>
                                    <span v-if="lost(agent)" class="lf-chip bad"
                                        ><span aria-hidden="true">⚑</span>
                                        {{ say('agents.lost_pill') }}</span
                                    >
                                    <span
                                        v-else
                                        class="lf-chip"
                                        :class="{
                                            good: agent.status === 'online',
                                            warn: agent.status === 'away',
                                            plain: agent.status === 'offline',
                                        }"
                                        ><span aria-hidden="true">{{
                                            agent.status === 'online'
                                                ? '●'
                                                : agent.status === 'away'
                                                  ? '◐'
                                                  : '○'
                                        }}</span>
                                        {{ say(`agents.${agent.status}_pill`) }}</span
                                    >
                                    <span v-if="lost(agent)" class="lf-lost">{{
                                        lostWords(agent)
                                    }}</span>
                                    <span v-if="origin(agent)" class="lf-soft">{{
                                        origin(agent)
                                    }}</span>
                                    <span
                                        v-if="agent.own_capacity"
                                        class="lf-chip lined"
                                        :title="say('agents.cap_words', { count: agent.capacity })"
                                        >{{ say('agents.cap', { count: agent.capacity }) }}</span
                                    >
                                    <TimeLeft
                                        v-for="queue in temporary(agent)"
                                        :key="queue.queue_id"
                                        :until="queue.until ?? ''"
                                        :queue="queue.name"
                                        :now="board.now.value"
                                    />
                                    <span v-if="!lost(agent) && about(agent)" class="lf-soft cut">{{
                                        about(agent)
                                    }}</span>
                                </template>
                            </div>
                        </th>
                        <td>
                            <span class="lf-load">
                                <span class="lf-bar" aria-hidden="true"
                                    ><i
                                        :style="{
                                            width: `${Math.min(100, (agent.load / agent.capacity) * 100)}%`,
                                        }"
                                    ></i
                                ></span>
                                <span class="mono" aria-hidden="true"
                                    >{{ agent.load }}/{{ agent.capacity }}</span
                                >
                                <span class="sr-only">{{
                                    say('agents.load_words', {
                                        load: agent.load,
                                        capacity: agent.capacity,
                                    })
                                }}</span>
                            </span>
                        </td>
                        <td class="n mono">{{ agent.since ? time(seconds(agent.since)) : '—' }}</td>
                        <template v-if="figures">
                            <td class="n mono">{{ agent.today?.handled ?? '—' }}</td>
                            <td class="n mono">{{ agent.today?.resolved ?? '—' }}</td>
                            <td
                                class="n mono"
                                :title="
                                    agent.today?.csat_n
                                        ? say('agents.csat_words', {
                                              score: formatValue(agent.today.csat, 'score'),
                                              count: agent.today.csat_n,
                                          })
                                        : say('agents.csat_none')
                                "
                            >
                                {{ formatValue(agent.today?.csat, 'score') }}
                            </td>
                        </template>
                        <td class="lf-row-b">
                            <a
                                v-if="lost(agent) && agent.load > 0 && board.can['tickets.view']"
                                class="lf-btn small p"
                                href="/inbox?view=rescue"
                                >{{ say('agents.rescue') }}</a
                            >
                            <button
                                v-else-if="
                                    board.can['supervision.monitor'] &&
                                    agent.load > 0 &&
                                    agent.id !== board.userId
                                "
                                type="button"
                                class="lf-btn small"
                                data-testid="monitor"
                                @click="$emit('tickets', agent)"
                            >
                                {{ say('agents.monitor') }}
                            </button>
                            <RowMenu
                                :label="say('more', { name: agent.name })"
                                :items="items(agent)"
                                @pick="pick($event, agent)"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p
            v-if="board.floor.value && !board.floor.value.people && rows.length > 0"
            class="lf-none pad line"
            data-testid="people-restricted"
        >
            <template v-if="board.phone.value"
                ><span aria-hidden="true">🔒</span> {{ say('agents.restricted') }}. </template
            >{{ say('agents.restricted_text') }}
        </p>
        <p v-else-if="board.floor.value?.failed.includes('today')" class="lf-none pad line">
            {{ say('agents.today_failed') }}
        </p>
        <footer v-if="rows.length > first" class="lf-duo">
            <button type="button" data-testid="all-agents" @click="all = !all">
                {{ all ? say('agents.show_less') : say('agents.show_all', { count: rows.length }) }}
            </button>
        </footer>
    </section>
</template>
