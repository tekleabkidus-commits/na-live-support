<script setup lang="ts">
// B5-B03: the tickets behind a depth, in the order the router will serve them, or the open tickets of one person.
// Dragging a row onto an agent opens the same dialog as its menu does; nothing moves by the drop alone (B5-C02).
import { computed, inject, ref, watch } from 'vue';
import RoutingRecordCard from '../../Inbox/RoutingRecordCard.vue';
import { knock } from '../shell/doors';
import RowMenu, { type MenuItem } from './RowMenu.vue';
import { FLOOR } from './floor';
import type { QueuePage, TicketRow } from './types';
import { useWords } from './words';

const props = defineProps<{ queueId?: string; agent?: { id: string; name: string } }>();
const { say, time } = useWords();
const board = inject(FLOOR)!;

const tickets = ref<TicketRow[] | null>(null);
const promise = ref<QueuePage['promise']>(null);
const cursor = ref<string | null>(null);
const failed = ref(false);
const reasonOf = ref<string | null>(null);
let paged = false;

const address = computed(() =>
    props.queueId
        ? `/reports/live/queues/${props.queueId}`
        : `/reports/live/agents/${props.agent?.id}`,
);

async function load(more = false): Promise<void> {
    try {
        const at = more && cursor.value ? `?cursor=${encodeURIComponent(cursor.value)}` : '';
        const page = await knock<QueuePage>(address.value + at);
        tickets.value = more ? [...(tickets.value ?? []), ...page.tickets] : page.tickets;
        promise.value = page.promise ?? null;
        cursor.value = page.next_cursor ?? null;
        paged = more;
        failed.value = false;
    } catch {
        failed.value = tickets.value === null;
    }
}
watch(address, () => ((tickets.value = null), void load()), { immediate: true });
// The board moved: so did this list. A list somebody has read further down is left alone.
watch(
    () => board.floor.value?.version,
    () => {
        if (!paged) void load();
    },
);

const hidden = computed(() => {
    const depth = board.floor.value?.queues.find((q) => q.queue_id === props.queueId)?.depth;
    return depth === undefined || cursor.value !== null || tickets.value === null
        ? 0
        : Math.max(0, depth - tickets.value.length);
});

const nameOf = (ticket: TicketRow): string =>
    `#${ticket.number}${ticket.customer ? ` · ${ticket.customer}` : ''}`;
const waited = (ticket: TicketRow): number =>
    (board.now.value - new Date(ticket.since).getTime()) / 1000;

function items(ticket: TicketRow): MenuItem[] {
    const can = board.can;
    return [
        ...(can['tickets.view']
            ? [
                  {
                      key: 'open',
                      glyph: '↗',
                      label: say('tickets.open'),
                      href: `/inbox/t/${ticket.id}`,
                  },
              ]
            : []),
        ...(can['supervision.reassign']
            ? [{ key: 'reassign', glyph: '⇄', label: say('tickets.reassign') }]
            : []),
        ...(can['tickets.assign'] && ticket.assignee_id !== null
            ? [{ key: 'return', glyph: '↩', label: say('tickets.return') }]
            : []),
        { key: 'why', glyph: '◉', label: say('tickets.why') },
    ];
}
function pick(key: string, ticket: TicketRow): void {
    if (key === 'reassign') board.start({ kind: 'reassign', ticket });
    if (key === 'return') board.start({ kind: 'return', ticket, agent: props.agent?.name ?? '' });
    if (key === 'why') reasonOf.value = reasonOf.value === ticket.id ? null : ticket.id;
}
function drag(event: DragEvent, ticket: TicketRow): void {
    event.dataTransfer?.setData('text/plain', `#${ticket.number}`);
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
    board.dragging.value = { ticket };
}
</script>

<template>
    <div class="lf-tickets" data-testid="ticket-list">
        <div v-if="failed" class="lf-part-failed">
            <span>{{ say('tickets.failed') }}</span>
            <button type="button" class="lf-btn small" @click="load()">{{ say('retry') }}</button>
        </div>
        <div v-else-if="tickets === null" class="lf-bones" aria-hidden="true">
            <span
                v-for="n in 3"
                :key="n"
                class="lf-bone"
                :style="{ width: `${80 - n * 12}%` }"
            ></span>
        </div>
        <template v-else>
            <p v-if="promise && say(`tickets.promise.${promise.band}`)" class="lf-promise">
                {{ say(`tickets.promise.${promise.band}`)
                }}<template v-if="promise.degraded"> · {{ say('tickets.promise_rough') }}</template>
            </p>
            <p v-if="tickets.length === 0 && hidden === 0" class="lf-none">
                {{ say(queueId ? 'tickets.none' : 'tickets.none_agent') }}
            </p>
            <ul>
                <li v-for="ticket in tickets" :key="ticket.id" :data-ticket="ticket.number">
                    <div
                        class="lf-ticket"
                        :draggable="board.canDrag"
                        :title="
                            board.canDrag
                                ? say('tickets.drag', { ticket: `#${ticket.number}` })
                                : undefined
                        "
                        @dragstart="drag($event, ticket)"
                        @dragend="board.dragging.value = null"
                    >
                        <span v-if="board.canDrag" class="lf-grip" aria-hidden="true">⠿</span>
                        <div class="lf-ticket-l">
                            <p class="lf-ticket-n">
                                <a
                                    v-if="board.can['tickets.view']"
                                    :href="`/inbox/t/${ticket.id}`"
                                    >{{ nameOf(ticket) }}</a
                                >
                                <template v-else>{{ nameOf(ticket) }}</template>
                                <span
                                    class="lf-chip"
                                    :class="ticket.starved ? 'warn' : 'plain'"
                                    :title="ticket.starved ? say('tickets.starved') : undefined"
                                >
                                    <template v-if="queueId"
                                        ><span aria-hidden="true">◷</span> {{ time(waited(ticket))
                                        }}<span v-if="ticket.starved" class="sr-only">
                                            {{ say('tickets.starved') }}</span
                                        ></template
                                    >
                                    <template v-else>{{
                                        say(`tickets.status.${ticket.status}`)
                                    }}</template>
                                </span>
                            </p>
                            <p class="lf-ticket-s">
                                {{ ticket.subject || say('tickets.no_subject') }}
                                <span v-if="ticket.channel"> · {{ ticket.channel }}</span>
                                <span v-if="agent && ticket.queue"> · {{ ticket.queue }}</span>
                            </p>
                        </div>
                        <a
                            v-if="
                                agent &&
                                board.can['supervision.monitor'] &&
                                ticket.assignee_id !== board.userId
                            "
                            class="lf-btn small"
                            :href="`/inbox/t/${ticket.id}?monitor=1`"
                            :aria-label="
                                say('tickets.monitor_words', {
                                    agent: agent.name,
                                    ticket: `#${ticket.number}`,
                                })
                            "
                            data-testid="monitor-ticket"
                            >{{ say('tickets.monitor') }}</a
                        >
                        <RowMenu
                            :label="say('tickets.menu', { ticket: `#${ticket.number}` })"
                            :items="items(ticket)"
                            @pick="pick($event, ticket)"
                        />
                    </div>
                    <div v-if="reasonOf === ticket.id" class="lf-why">
                        <RoutingRecordCard
                            v-if="ticket.record_id"
                            :ticket-id="ticket.id"
                            :record-id="ticket.record_id"
                            :t="board.record"
                            :waiting-since="ticket.assignee_id === null ? ticket.since : undefined"
                        />
                        <p v-else class="lf-none">{{ say('tickets.no_record') }}</p>
                    </div>
                </li>
            </ul>
            <p v-if="hidden > 0" class="lf-none">{{ say('tickets.hidden', { count: hidden }) }}</p>
            <button v-if="cursor" type="button" class="lf-btn small" @click="load(true)">
                {{ say('tickets.more') }}
            </button>
        </template>
    </div>
</template>
