<script setup lang="ts">
// B5-D01: the queues of the live floor as they hang on a wall: name, depth, oldest wait, people. The same rows in the same
// order as the supervisor's table, without a menu, a handle or a name of a person (SEC-04). What does not fit is counted.
import { computed } from 'vue';
import { formatValue, wholeMinutes } from '../format';
import type { WallQueue } from './types';
import type { Say } from '../shell/words';

const props = defineProps<{
    queues: WallQueue[];
    /** minutes after which a ticket goes to the head of its queue */
    cap: number;
    /** height of the card */
    height: number;
    locale?: string;
    say: Say;
}>();

const HEAD = 124;
const ROW = 76;
const FOOT = 52;
const fits = computed(() => {
    const all = Math.floor((props.height - HEAD) / ROW);
    return Math.max(
        1,
        props.queues.length > all ? Math.floor((props.height - HEAD - FOOT) / ROW) : all,
    );
});
const shown = computed(() => props.queues.slice(0, fits.value));
const more = computed(() => props.queues.length - shown.value.length);
const wait = (seconds: number | null): string =>
    seconds === null
        ? '—'
        : formatValue(wholeMinutes(seconds), 'seconds', { locale: props.locale });
/** Amber from two thirds of the cap, as in the supervisor's table; the sign says it without the colour. */
const late = (seconds: number | null): boolean =>
    seconds !== null && seconds >= (props.cap * 60 * 2) / 3;
</script>

<template>
    <section class="wall-queues" data-testid="wall-queues">
        <h2>{{ say('queues') }}</h2>
        <p v-if="!queues.length" class="wall-calm">{{ say('no_queues') }}</p>
        <table v-else>
            <thead>
                <tr>
                    <th scope="col">{{ say('queue') }}</th>
                    <th scope="col">{{ say('depth') }}</th>
                    <th scope="col">{{ say('oldest') }}</th>
                    <th scope="col">{{ say('agents') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="queue in shown" :key="queue.name">
                    <th scope="row">{{ queue.name }}</th>
                    <td class="depth">
                        {{ formatValue(queue.depth, 'count', { locale: locale }) }}
                    </td>
                    <td :class="{ 'is-late': late(queue.oldest_wait_seconds) }">
                        <span v-if="late(queue.oldest_wait_seconds)" class="sign" aria-hidden="true"
                            >◷</span
                        >{{ wait(queue.oldest_wait_seconds) }}
                    </td>
                    <td>{{ queue.eligible }} / {{ queue.online }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="more > 0" class="wall-more">
            {{ more === 1 ? say('more_queues_one') : say('more_queues', { count: more }) }}
        </p>
    </section>
</template>

<style scoped>
.wall-queues {
    height: 100%;
}
h2 {
    margin: 0;
    height: 72px;
    display: flex;
    align-items: center;
    padding: 0 26px;
    border-block-end: 1px solid var(--ds-border);
    font-size: 30px;
    font-weight: 600;
}
table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
}
thead th {
    height: 52px;
    padding: 0 26px;
    font-size: 24px;
    font-weight: 600;
    color: var(--ds-text-muted);
    border-block-end: 1px solid var(--ds-border);
    white-space: nowrap;
}
th,
td {
    text-align: end;
}
th:first-child {
    width: 36%;
    text-align: start;
}
th:nth-child(2) {
    width: 14%;
}
th:nth-child(3) {
    width: 21%;
}
tbody th,
tbody td {
    height: 76px;
    box-sizing: border-box;
    padding: 0 26px;
    border-block-end: 1px solid var(--ds-border-soft);
}
tbody th {
    font-size: 32px;
    font-weight: 600;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}
tbody td {
    font-size: 32px;
    font-variant-numeric: tabular-nums;
    color: var(--ds-text-secondary);
    white-space: nowrap;
}
tbody .depth {
    font-size: 36px;
    font-weight: 700;
    color: var(--ds-text-primary);
}
.sign {
    margin-inline-end: 10px;
}
tbody .is-late {
    font-weight: 700;
    color: var(--ds-warn-text);
}
.wall-calm,
.wall-more {
    margin: 0;
    padding: 12px 26px;
    font-size: 24px;
    color: var(--ds-text-muted);
}
.wall-calm {
    font-size: 30px;
}
</style>
