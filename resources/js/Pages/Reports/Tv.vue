<script setup lang="ts">
// Doc 15 FR-12, SEC-04 (B5-S03): a wall screen. Nobody is signed in and nothing answers to a hand: it reads its numbers
// again by itself, turns its pages, takes over new settings with the numbers, and goes dark when it is told to. When the
// line is down it says since when, and after five minutes it takes the numbers away: old ones would pass for new.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import WallStage from '../../Components/Reports/tv/WallStage.vue';
import type { WallPanel, WallView } from '../../Components/Reports/tv/types';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import type { ChartCopy } from '../../Components/Reports/types';

const props = defineProps<{
    state: 'on' | 'off' | 'gone';
    copy: Copy;
    locale: string;
    charts?: ChartCopy;
    wall?: WallView;
}>();
const say = sayer(props.copy);

const TOO_OLD = 300_000;
const state = ref(props.state);
const wall = ref<WallView | null>(props.wall ?? null);
const page = ref(0);
const panels = ref<Record<number, Record<string, WallPanel | undefined>>>({});
const readAt = ref<number | null>(null);
const failedSince = ref<number | null>(null);
const now = ref(Date.now());
let turnAt = Date.now();
let askAt = 0;
let busy = false;

const count = computed(() => wall.value?.pages.length ?? 0);
const upcoming = computed(() => (count.value > 1 ? (page.value + 1) % count.value : page.value));
const old = computed(
    () => failedSince.value !== null && now.value - (readAt.value ?? failedSince.value) > TOO_OLD,
);

function time(at: number): string {
    return new Intl.DateTimeFormat('en-GB', {
        timeZone: wall.value?.timezone ?? 'UTC',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(new Date(at));
}
const clock = computed(() => time(now.value));
const left = computed(() =>
    Math.max(
        0,
        Math.ceil((turnAt + (wall.value?.rotation_seconds ?? 20) * 1000 - now.value) / 1000),
    ),
);
const age = computed(() =>
    readAt.value === null ? null : Math.round((now.value - readAt.value) / 1000),
);

async function read(which: number): Promise<void> {
    if (busy) return;
    busy = true;
    try {
        const response = await fetch(`${window.location.pathname}/numbers?page=${which}`, {
            headers: { Accept: 'application/json' },
            credentials: 'omit',
            cache: 'no-store',
            signal: AbortSignal.timeout(20_000),
        });
        if (response.status === 404) {
            state.value = 'gone';
            panels.value = {};
            return;
        }
        if (!response.ok) throw new Error(String(response.status));
        const answer = (await response.json()) as {
            state: 'on' | 'off';
            page: number;
            wall: WallView;
            panels: Record<string, WallPanel | undefined>;
        };
        failedSince.value = null;
        state.value = answer.state;
        if (answer.state === 'off') {
            panels.value = {}; // what was on the wall is not left standing (EC-05)
            return;
        }
        if (wall.value && wall.value.version !== answer.wall.version) {
            panels.value = {}; // new settings: the pages may be cut another way
            if (page.value >= answer.wall.pages.length) page.value = 0;
        }
        wall.value = answer.wall;
        panels.value[answer.page] = answer.panels;
        readAt.value = Date.now();
    } catch {
        failedSince.value ??= Date.now();
    } finally {
        busy = false;
    }
}

/** One beat a second: read what is due, turn the page when its time is over and the next one is there. */
function beat(): void {
    now.value = Date.now();
    if (state.value === 'gone') return;
    if (now.value >= askAt) {
        askAt =
            now.value + (state.value === 'on' ? (wall.value?.refresh_seconds ?? 30) : 30) * 1000;
        void read(page.value);
        return;
    }
    if (state.value !== 'on' || !wall.value || count.value < 2) return;
    const over = turnAt + wall.value.rotation_seconds * 1000 - now.value;
    if (over <= 4000 && over > 0 && !busy) {
        if (!fetched) {
            fetched = true;
            void read(upcoming.value);
        }
    }
    if (over <= 0) {
        turnAt = now.value;
        fetched = false;
        page.value = upcoming.value;
        if (!panels.value[page.value]) void read(page.value);
    }
}
let fetched = false;
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    document.documentElement.classList.add('is-wall');
    beat();
    timer = setInterval(beat, 1000);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.documentElement.classList.remove('is-wall');
});
</script>

<template>
    <main class="tv" data-testid="tv">
        <WallStage
            v-if="state === 'on' && wall && !old"
            :wall="wall"
            :page="page"
            :panels="panels[page] ?? {}"
            :charts="charts ?? {}"
            :copy="copy"
            :clock="clock"
            :age="age"
            :left="left"
        />
        <div v-else class="tv-dark" data-theme="dark" :data-testid="`tv-${old ? 'lost' : state}`">
            <template v-if="old">
                <h1>{{ say('lost', { time: time(failedSince ?? now) }) }}</h1>
                <p>{{ say('lost_text') }}</p>
            </template>
            <template v-else-if="state === 'off'">
                <h1>{{ say('off') }}</h1>
                <p>{{ say('off_text') }}</p>
            </template>
            <template v-else>
                <h1>{{ say('gone') }}</h1>
                <p>{{ say('gone_text') }}</p>
            </template>
        </div>
        <p v-if="state === 'on' && failedSince && !old" class="tv-lost" role="status">
            {{ say('lost', { time: time(failedSince) }) }}
        </p>
    </main>
</template>

<style>
html.is-wall,
html.is-wall * {
    cursor: none !important;
}
.tv {
    position: fixed;
    inset: 0;
    overflow: hidden;
}
.tv-dark {
    height: 100%;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 1.2vw;
    padding: 4vw;
    text-align: center;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
}
.tv-dark h1 {
    margin: 0;
    font-size: clamp(22px, 3.2vw, 80px);
    font-weight: 600;
}
.tv-dark p {
    margin: 0;
    max-width: 60ch;
    color: var(--ds-text-muted);
    font-size: clamp(15px, 1.6vw, 40px);
}
.tv-lost {
    position: absolute;
    inset-block-end: 0;
    inset-inline: 0;
    margin: 0;
    padding: 0.8vw;
    text-align: center;
    background: var(--ds-danger-text);
    color: var(--ds-accent-contrast);
    font-size: clamp(14px, 1.5vw, 36px);
    font-weight: 600;
}
</style>
