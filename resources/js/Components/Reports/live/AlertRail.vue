<script setup lang="ts">
// B5-B08 … B10, C12, C13: what happened, newest first, each row with the one place to go to. Rows fade with age; what is
// over is said to be over. An alert outside the reader's scope arrives without its details: there is nothing to hide here.
import { computed, inject, ref, watch } from 'vue';
import LiveMark from '../LiveMark.vue';
import { knock } from '../shell/doors';
import { FLOOR } from './floor';
import type { AlertRow } from './types';
import { useWords } from './words';

const props = defineProps<{ polling: boolean; stale: boolean }>();
defineEmits<{ retry: [] }>();
const { say, time, clock } = useWords();
const board = inject(FLOOR)!;
const PHONE_ROWS = 3;

const today = ref<AlertRow[] | null>(null);
const wantsToday = ref(false);
const opened = ref(false);
async function readToday(): Promise<void> {
    try {
        today.value = (
            await knock<{ alerts: AlertRow[] }>('/reports/live/alerts?window=today')
        ).alerts;
    } catch {
        wantsToday.value = false;
    }
}
function other(): void {
    wantsToday.value = !wantsToday.value;
    if (wantsToday.value) void readToday();
    else today.value = null;
}
watch(
    () => board.floor.value?.version,
    () => {
        if (wantsToday.value) void readToday();
    },
);

const rows = computed(() =>
    wantsToday.value ? (today.value ?? []) : (board.floor.value?.alerts ?? []),
);
const shown = computed(() =>
    board.phone.value && !opened.value ? rows.value.slice(0, PHONE_ROWS) : rows.value,
);
const failed = computed(
    () => board.floor.value !== null && board.floor.value.alerts === null && !wantsToday.value,
);

const GLYPH: Record<string, string> = {
    sla_breached: '▲',
    sla_warned: '◷',
    starved: '◷',
    no_skill_match: '▲',
    heartbeat_lost: '⚑',
    channel_unreachable: '⚑',
    orphaned: '⚑',
    window_closing: '⏱',
    window_expired: '⏱',
    channel_health: '●',
    connection: '●',
    gateway: '⊘',
    ai_anomaly: '✦',
};
const minutes = (alert: AlertRow): number =>
    (board.now.value - new Date(alert.at).getTime()) / 60_000;
/** Full ink for a quarter of an hour, then softer; never so soft that it cannot be read (AA). */
const age = (alert: AlertRow): string =>
    alert.over || minutes(alert) > 40 ? 'old' : minutes(alert) > 15 ? 'aging' : '';
/** What is still running: the time left to reply, how late a missed target is, how long somebody is silent. */
function running(alert: AlertRow): string {
    if (alert.until) {
        const left = (new Date(alert.until).getTime() - board.now.value) / 1000;
        return left > 0 ? say('alerts.left', { time: time(left) }) : say('alerts.expired');
    }
    if (alert.over) return say('alerts.over');
    if (alert.kind === 'sla_breached' && !alert.hidden)
        return say('alerts.late', { time: time(minutes(alert) * 60) });
    if (alert.since)
        return say('alerts.silent', {
            time: time((board.now.value - new Date(alert.since).getTime()) / 1000),
        });
    return '';
}
</script>

<template>
    <section class="lf-card lf-rail" aria-labelledby="lf-alerts" data-testid="alerts">
        <header class="lf-card-h">
            <h2 id="lf-alerts">{{ say('alerts.title') }}</h2>
            <LiveMark
                :label="
                    say(props.polling ? 'mark.polling' : props.stale ? 'mark.stale' : 'mark.live')
                "
                :state="props.polling ? 'polling' : props.stale ? 'stale' : 'live'"
            />
            <button type="button" class="lf-textbtn end" data-testid="alerts-window" @click="other">
                {{ say(wantsToday ? 'alerts.today' : 'alerts.hour') }}
                <span class="sr-only">{{
                    say(wantsToday ? 'alerts.show_hour' : 'alerts.show_today')
                }}</span>
                <span aria-hidden="true">▾</span>
            </button>
        </header>
        <div v-if="board.floor.value === null" class="lf-bones" aria-hidden="true">
            <span v-for="n in 4" :key="n" class="lf-bone row"></span>
        </div>
        <div v-else-if="failed" class="lf-part-failed">
            <span>{{ say('alerts.failed') }}</span>
            <button type="button" class="lf-btn small" @click="$emit('retry')">
                {{ say('retry') }}
            </button>
        </div>
        <p v-else-if="rows.length === 0" class="lf-none pad">
            {{ say(wantsToday ? 'alerts.none_today' : 'alerts.none') }}
        </p>
        <ol v-else class="lf-alerts" tabindex="0" :aria-label="say('alerts.title')">
            <li
                v-for="alert in shown"
                :key="alert.id"
                :class="age(alert)"
                :data-alert="alert.kind"
                :data-hidden="alert.hidden"
            >
                <time :datetime="alert.at">{{ clock(alert.at) }}</time>
                <div>
                    <p class="lf-alert-h">
                        <span class="lf-chip" :class="alert.tone"
                            ><span aria-hidden="true">{{ GLYPH[alert.kind] ?? '●' }}</span>
                            {{ alert.title }}</span
                        >
                        <span v-if="running(alert)" class="lf-soft">{{ running(alert) }}</span>
                    </p>
                    <p class="lf-alert-t">
                        {{ alert.text }}<template v-if="alert.note"> {{ alert.note }}</template>
                    </p>
                    <a v-if="alert.link?.href" class="lf-go" :href="alert.link.href"
                        >{{ alert.link.label }} <span aria-hidden="true">→</span></a
                    >
                    <button
                        v-else-if="alert.link?.queue"
                        type="button"
                        class="lf-go"
                        @click="board.openQueue(alert.link.queue)"
                    >
                        {{ alert.link.label }} <span aria-hidden="true">→</span>
                    </button>
                </div>
            </li>
        </ol>
        <footer v-if="board.phone.value && rows.length > PHONE_ROWS" class="lf-duo">
            <button type="button" @click="opened = !opened">
                {{ say(opened ? 'alerts.show_less' : 'alerts.open_feed') }}
            </button>
        </footer>
        <footer v-else-if="!board.phone.value && rows.length > 0" class="lf-card-f">
            <span>{{ say('alerts.foot') }}</span>
        </footer>
    </section>
</template>
