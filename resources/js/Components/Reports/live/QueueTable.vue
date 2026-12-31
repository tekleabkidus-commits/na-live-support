<script setup lang="ts">
// B5-B02, B03, B12 … B14: the queues, the longest wait first. A depth opens the tickets behind it under its row, so the
// people below stay in sight to drag a ticket onto. On a phone the same rows are a list and open as a sheet.
import { computed, inject, ref } from 'vue';
import SparkLine from '../charts/SparkLine.vue';
import { FLOOR } from './floor';
import RowMenu, { type MenuItem } from './RowMenu.vue';
import TicketList from './TicketList.vue';
import type { QueueRow } from './types';
import { useWords } from './words';

const props = defineProps<{ open: string | null }>();
const emit = defineEmits<{ toggle: [queueId: string | null]; retry: [] }>();
const { say, time } = useWords();
const board = inject(FLOOR)!;
const PHONE_ROWS = 4;

const sort = ref<'oldest' | 'depth' | 'name'>('oldest');
const all = ref(false);
const failed = computed(() => board.floor.value?.failed.includes('waiting') ?? false);
const rows = computed(() => {
    const list = [...(board.floor.value?.queues ?? [])];
    if (sort.value === 'depth') list.sort((a, b) => b.depth - a.depth);
    if (sort.value === 'name') list.sort((a, b) => a.name.localeCompare(b.name));
    return list;
});
const shown = computed(() =>
    board.phone.value && !all.value ? rows.value.slice(0, PHONE_ROWS) : rows.value,
);
const total = computed(() => rows.value.reduce((sum, queue) => sum + queue.depth, 0));
/** B14: a whole company with one queue. Somebody who sees one queue of many is not told that there is only one. */
const tiny = computed(
    () =>
        rows.value.length === 1 &&
        board.floor.value?.scope === 'All' &&
        board.floor.value.departments.length === 1,
);
const here = computed(() => (board.floor.value?.agents ?? []).filter((a) => a.status === 'online'));
const quiet = computed(() =>
    here.value.length === 0
        ? say('queues.quiet_nobody')
        : here.value.length === 1
          ? say('queues.quiet_one', { name: here.value[0]?.name ?? '' })
          : say('queues.quiet_some', { count: here.value.length }),
);

const GLYPH = { round_robin: '↻', load_based: '⚖', skill_based: '◎' };
/** Green while the wait is short, amber from two thirds of the cap, red never: the cap is a promotion, not a failure. */
function waitTone(queue: QueueRow): string {
    const cap = (board.floor.value?.tiles.oldest_wait.cap_minutes ?? 30) * 60;
    return queue.oldest_wait_seconds !== null && queue.oldest_wait_seconds >= (cap * 2) / 3
        ? 'warn'
        : 'good';
}
/** Where help is needed most the button is filled: work waits too long, or nobody can take it. */
const needsHelp = (queue: QueueRow): boolean =>
    queue.depth > 0 && (queue.starved > 0 || queue.eligible === 0);
const until = (queue: QueueRow): string =>
    time((new Date(queue.temporary[0]?.until ?? 0).getTime() - board.now.value) / 1000);

function items(queue: QueueRow): MenuItem[] {
    return [
        { key: 'tickets', glyph: '▤', label: say('tickets.in_queue', { queue: queue.name }) },
        ...(board.can['org.queues.pull_in'] && queue.is_active
            ? [
                  {
                      key: 'pull',
                      glyph: '＋',
                      label: say('queues.pull_in_words', { queue: queue.name }),
                  },
              ]
            : []),
        ...(board.can['supervision.broadcast']
            ? [{ key: 'message', glyph: '✉', label: say('queues.message') }]
            : []),
        ...(board.can['org.queues.manage']
            ? [
                  {
                      key: 'organization',
                      glyph: '⌗',
                      label: say('queues.organization'),
                      href: '/admin/organization',
                  },
              ]
            : []),
    ];
}
function pick(key: string, queue: QueueRow): void {
    if (key === 'tickets') emit('toggle', queue.queue_id);
    if (key === 'pull') board.start({ kind: 'pull', queue });
    if (key === 'message') board.start({ kind: 'broadcast', queue });
}
function toggle(queue: QueueRow): void {
    emit('toggle', props.open === queue.queue_id ? null : queue.queue_id);
}
function drag(event: DragEvent, queue: QueueRow): void {
    if (queue.depth === 0) return event.preventDefault();
    event.dataTransfer?.setData('text/plain', queue.name);
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
    board.dragging.value = { queue };
}
</script>

<template>
    <section class="lf-card" aria-labelledby="lf-queues" data-testid="queues">
        <header class="lf-card-h">
            <h2 id="lf-queues">{{ say('queues.title') }}</h2>
            <p v-if="board.phone.value" class="lf-card-n end">
                {{ say('queues.hint_short', { count: total }) }}
            </p>
            <template v-else-if="rows.length > 0">
                <p class="lf-card-n">
                    {{ rows.length
                    }}<template v-if="board.canDrag"> · {{ say('queues.hint') }}</template>
                </p>
                <label class="lf-sort">
                    {{ say('queues.sort') }}
                    <select v-model="sort" data-testid="queue-sort">
                        <option value="oldest">{{ say('queues.sort_oldest') }}</option>
                        <option value="depth">{{ say('queues.sort_depth') }}</option>
                        <option value="name">{{ say('queues.sort_name') }}</option>
                    </select>
                </label>
            </template>
        </header>

        <div v-if="board.floor.value === null" class="lf-bones" aria-hidden="true">
            <span v-for="n in 5" :key="n" class="lf-bone row"></span>
        </div>
        <div v-else-if="failed" class="lf-part-failed">
            <span>{{ say('queues.failed') }}</span>
            <button type="button" class="lf-btn small" @click="$emit('retry')">
                {{ say('retry') }}
            </button>
        </div>
        <p v-else-if="board.floor.value.scope === 'Own'" class="lf-none pad">
            {{ say('queues.own') }}
        </p>
        <template v-else>
            <ul v-if="board.phone.value" class="lf-qlist">
                <li v-for="queue in shown" :key="queue.queue_id">
                    <button
                        type="button"
                        class="lf-qrow"
                        :data-queue="queue.name"
                        :aria-label="say('queues.open', { count: queue.depth, queue: queue.name })"
                        @click="$emit('toggle', queue.queue_id)"
                    >
                        <span class="lf-qname"
                            ><b>{{ queue.name }}</b>
                            <i v-if="queue.department !== queue.name">{{
                                queue.department
                            }}</i></span
                        >
                        <span class="lf-num" data-testid="queue-depth">{{ queue.depth }}</span>
                        <span class="lf-qsub">
                            <span
                                v-if="queue.oldest_wait_seconds !== null"
                                class="lf-chip"
                                :class="waitTone(queue)"
                                ><span aria-hidden="true">◷</span>
                                {{
                                    say('queues.oldest_words', {
                                        time: time(queue.oldest_wait_seconds),
                                    })
                                }}</span
                            >
                            <span v-if="queue.no_match" class="lf-chip warn lined"
                                ><span aria-hidden="true">▲</span>
                                {{
                                    queue.no_match.name
                                        ? say('queues.no_match', { language: queue.no_match.name })
                                        : say('queues.no_match_any')
                                }}</span
                            >
                            <span v-else-if="queue.is_rg" class="lf-chip calm"
                                ><span aria-hidden="true">🔒</span> {{ say('queues.final') }}</span
                            >
                            <span v-else>{{
                                queue.online === 0
                                    ? say('queues.eligible_none')
                                    : say('queues.eligible_phone', {
                                          eligible: queue.eligible,
                                          online: queue.online,
                                      })
                            }}</span>
                        </span>
                    </button>
                </li>
            </ul>
            <div v-else-if="rows.length > 0" class="lf-scroll">
                <table class="lf-table">
                    <caption class="sr-only">
                        {{
                            say('queues.title')
                        }}
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ say('queues.queue') }}</th>
                            <th scope="col" class="n">{{ say('queues.depth') }}</th>
                            <th scope="col" class="n">{{ say('queues.oldest') }}</th>
                            <th scope="col" class="n">{{ say('queues.eligible') }}</th>
                            <th scope="col">{{ say('queues.throughput') }}</th>
                            <th scope="col">
                                <span class="sr-only">{{ say('queues.actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <template v-for="queue in rows" :key="queue.queue_id">
                        <tbody>
                            <tr
                                :data-queue="queue.name"
                                :class="{ on: open === queue.queue_id, off: !queue.is_active }"
                            >
                                <th scope="row">
                                    <div class="lf-qcell">
                                        <span
                                            v-if="board.canDrag"
                                            class="lf-grip"
                                            :class="{ idle: queue.depth === 0 }"
                                            :draggable="queue.depth > 0"
                                            :title="
                                                queue.depth > 0
                                                    ? say('queues.drag_queue', {
                                                          queue: queue.name,
                                                      })
                                                    : undefined
                                            "
                                            aria-hidden="true"
                                            data-testid="queue-grip"
                                            @dragstart="drag($event, queue)"
                                            @dragend="board.dragging.value = null"
                                            >⠿</span
                                        >
                                        <b>{{ queue.name }}</b>
                                        <i v-if="queue.department !== queue.name">{{
                                            queue.department
                                        }}</i>
                                        <span
                                            v-if="queue.is_rg"
                                            class="lf-chip calm"
                                            :title="say('queues.final_words')"
                                            ><span aria-hidden="true">🔒</span>
                                            {{ say('queues.final') }}</span
                                        >
                                        <span
                                            v-else
                                            class="lf-chip lined"
                                            :title="say(`queues.strategy_words.${queue.strategy}`)"
                                            ><span aria-hidden="true">{{
                                                GLYPH[queue.strategy]
                                            }}</span>
                                            {{ say(`queues.strategy.${queue.strategy}`) }}</span
                                        >
                                        <span v-if="!queue.is_active" class="lf-chip plain">{{
                                            say('queues.off')
                                        }}</span>
                                        <span v-if="queue.no_match" class="lf-chip warn lined"
                                            ><span aria-hidden="true">▲</span>
                                            {{
                                                queue.no_match.name
                                                    ? say('queues.no_match', {
                                                          language: queue.no_match.name,
                                                      })
                                                    : say('queues.no_match_any')
                                            }}</span
                                        >
                                        <span
                                            v-if="queue.temporary.length > 0"
                                            class="lf-chip dashed"
                                            :title="
                                                say('queues.temporary_words', {
                                                    names: queue.temporary
                                                        .map((one) => one.name)
                                                        .join(', '),
                                                })
                                            "
                                            >{{
                                                say('queues.temporary', {
                                                    count: queue.temporary.length,
                                                    time: until(queue),
                                                })
                                            }}</span
                                        >
                                    </div>
                                </th>
                                <td class="n">
                                    <button
                                        type="button"
                                        class="lf-num link"
                                        :aria-expanded="open === queue.queue_id"
                                        :aria-label="
                                            say(
                                                open === queue.queue_id
                                                    ? 'queues.hide'
                                                    : 'queues.open',
                                                {
                                                    count: queue.depth,
                                                    queue: queue.name,
                                                },
                                            )
                                        "
                                        data-testid="queue-depth"
                                        @click="toggle(queue)"
                                    >
                                        {{ queue.depth }}
                                    </button>
                                </td>
                                <td class="n">
                                    <span
                                        v-if="queue.oldest_wait_seconds !== null"
                                        class="lf-chip"
                                        :class="waitTone(queue)"
                                        ><span aria-hidden="true">◷</span>
                                        {{ time(queue.oldest_wait_seconds) }}</span
                                    >
                                    <template v-else>—</template>
                                </td>
                                <td class="n mono">
                                    <span aria-hidden="true"
                                        >{{ queue.eligible }} / {{ queue.online }}</span
                                    >
                                    <span class="sr-only">{{
                                        say('queues.eligible_words', {
                                            eligible: queue.eligible,
                                            online: queue.online,
                                        })
                                    }}</span>
                                </td>
                                <td>
                                    <template v-if="queue.throughput_30m !== null">
                                        <SparkLine :values="queue.spark" :width="56" :height="16" />
                                        <span class="sr-only">{{
                                            say('queues.spark_words', {
                                                count: queue.throughput_30m,
                                            })
                                        }}</span>
                                    </template>
                                    <template v-else>—</template>
                                </td>
                                <td class="lf-row-b">
                                    <button
                                        v-if="board.can['org.queues.pull_in'] && queue.is_active"
                                        type="button"
                                        class="lf-btn small"
                                        :class="{ p: needsHelp(queue) }"
                                        :aria-label="
                                            say('queues.pull_in_words', { queue: queue.name })
                                        "
                                        data-testid="pull-in"
                                        @click="board.start({ kind: 'pull', queue })"
                                    >
                                        {{ say('queues.pull_in') }}
                                    </button>
                                    <RowMenu
                                        :label="say('more', { name: queue.name })"
                                        :items="items(queue)"
                                        @pick="pick($event, queue)"
                                    />
                                </td>
                            </tr>
                            <tr v-if="open === queue.queue_id" class="lf-behind">
                                <td colspan="6">
                                    <TicketList :queue-id="queue.queue_id" />
                                </td>
                            </tr>
                        </tbody>
                    </template>
                </table>
            </div>

            <div v-if="total === 0 && rows.length > 0" class="lf-quiet" data-testid="quiet-floor">
                <b>{{ say('queues.none') }}</b>
                <span>{{ quiet }}</span>
            </div>
            <div
                v-for="department in board.floor.value.no_queues"
                :key="department.id"
                class="lf-noqueue"
                data-testid="no-queues"
            >
                <p>
                    <b
                        ><span aria-hidden="true">▲</span>
                        {{ say('queues.no_queue', { department: department.name }) }}</b
                    >
                </p>
                <p>{{ say('queues.no_queue_text') }}</p>
                <a
                    v-if="board.can['org.queues.manage']"
                    class="lf-btn p"
                    href="/admin/organization"
                    >{{ say('queues.create') }}</a
                >
            </div>
            <p v-if="tiny" class="lf-none pad">{{ say('queues.tiny') }}</p>
            <footer v-else-if="!board.phone.value && rows.length > 0" class="lf-card-f">
                <span
                    >{{ say('queues.total') }} <b class="lf-num">{{ total }}</b></span
                >
                <span>{{ say('queues.links') }}</span>
            </footer>
            <footer v-if="board.phone.value && rows.length > 0" class="lf-duo">
                <button v-if="rows.length > PHONE_ROWS" type="button" @click="all = !all">
                    {{
                        all
                            ? say('queues.show_less')
                            : say('queues.show_all', { count: rows.length })
                    }}
                </button>
                <button
                    v-if="board.can['org.queues.pull_in']"
                    type="button"
                    data-testid="pull-any"
                    @click="board.start({ kind: 'pull', queue: null })"
                >
                    <span aria-hidden="true">＋</span> {{ say('queues.pull_any') }}
                </button>
            </footer>
        </template>
    </section>
</template>
