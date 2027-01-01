<script setup lang="ts">
// B5-D01 … D04, D06: what hangs on the wall, 1920 × 1080, scaled to the screen it is on; the preview in the settings is
// this same component, small. Nothing in here can be pressed, pointed at or focused: there is no button, no link and no
// field in the markup (SEC-04). A widget with people's figures leaves a lock and nothing else (US-05).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import ReportPanel from '../ReportPanel.vue';
import { emptied } from '../builder/panels';
import type { ChartCopy, Panel } from '../types';
import { formatRange } from '../format';
import { sayer, type Copy } from '../shell/words';
import type { WallPanel, WallView, WallWidget } from './types';
import WallQueues from './WallQueues.vue';

const props = defineProps<{
    wall: WallView;
    page: number;
    panels: Record<string, WallPanel | undefined>;
    charts: ChartCopy;
    copy: Copy;
    clock: string;
    /** seconds since the numbers were read; null = not yet */
    age: number | null;
    /** seconds until the next page */
    left: number;
}>();

const WIDTH = 1920;
const HEIGHT = 1080;
const say = computed(() => sayer(props.copy));

const room = ref<HTMLElement | null>(null);
const scale = ref(1);
const shift = ref({ x: 0, y: 0 });
let watcher: ResizeObserver | null = null;

/**
 * SEC-04: the charts bring a reader for the keyboard and lists that scroll. A wall has neither, so what could take the
 * focus leaves the page as soon as it is drawn.
 */
let bare: MutationObserver | null = null;
function strip(): void {
    room.value?.querySelectorAll('[role="slider"]').forEach((one) => one.remove());
    room.value?.querySelectorAll('[tabindex]').forEach((one) => one.removeAttribute('tabindex'));
}

/**
 * Nothing on a wall may be cut off, and how wide a word is depends on the language, the name and the machine. So what
 * stands there is measured: a card that is too full gets a smaller number, a list one line less, until it fits. All of it
 * happens before the browser paints.
 */
const STEPS = 8;
const less = ref<Record<string, number>>({});
let fitting = false;
async function fit(): Promise<void> {
    if (fitting) return;
    fitting = true;
    for (let step = 0; step < STEPS; step++) {
        await nextTick();
        const full = [...(room.value?.querySelectorAll<HTMLElement>('.wall-w') ?? [])]
            .filter((one) => one.scrollHeight > one.clientHeight + 1)
            .map((one) => one.dataset.widget ?? '')
            .filter((id) => (less.value[id] ?? 0) < STEPS);
        if (!full.length) break;
        less.value = {
            ...less.value,
            ...Object.fromEntries(full.map((id) => [id, (less.value[id] ?? 0) + 1])),
        };
    }
    fitting = false;
}
watch(
    () => [props.panels, props.page],
    () => {
        less.value = {};
        void fit();
    },
    { flush: 'post' },
);

onMounted(() => {
    strip();
    void fit();
    void document.fonts.ready.then(fit);
    bare = new MutationObserver(() => {
        strip();
        void fit();
    });
    watcher = new ResizeObserver(([entry]) => {
        if (!entry) return;
        const { width, height } = entry.contentRect;
        scale.value = Math.min(width / WIDTH, height / HEIGHT);
        shift.value = {
            x: (width - WIDTH * scale.value) / 2,
            y: (height - HEIGHT * scale.value) / 2,
        };
    });
    if (!room.value) return;
    watcher.observe(room.value);
    bare.observe(room.value, { childList: true, subtree: true });
});
onBeforeUnmount(() => {
    watcher?.disconnect();
    bare?.disconnect();
});

const pages = computed(() => props.wall.pages);
const here = computed(() => pages.value[props.page] ?? pages.value[0]);
const next = computed(() => pages.value[(props.page + 1) % Math.max(1, pages.value.length)]);
const top = computed(() => Math.min(...(here.value?.widgets ?? []).map((one) => one.y)));
const rows = computed(() =>
    (here.value?.widgets ?? []).reduce((most, one) => Math.max(most, one.y + one.h - top.value), 1),
);
/** A row is as high as the page allows, and never so high that a single card fills the wall. */
const row = computed(() =>
    Math.min(110, ((pages.value.length > 1 ? 838 : 908) - (rows.value - 1) * 18) / rows.value),
);
/** What a page cut off to one side of the board starts at the edge of the wall, and one that is alone gets its width. */
const edge = computed(() => Math.min(...(here.value?.widgets ?? []).map((one) => one.x)));
const alone = computed(() => here.value?.widgets.length === 1);
const place = (one: WallWidget): Record<string, string> => ({
    gridColumn: alone.value ? '1 / -1' : `${one.x - edge.value + 1} / span ${one.w}`,
    gridRow: `${one.y - top.value + 1} / span ${one.h}`,
});
const live = computed(() =>
    (here.value?.widgets ?? []).some((one) => props.panels[one.id]?.state === 'live'),
);
const LOCKS = ['restricted', 'no_scope', 'company_only'];
const lockedText = (one: WallWidget): string => {
    const name = props.panels[one.id]?.title;
    return name ? say.value('locked', { name }) : say.value('locked_plain');
};

const heightOf = (one: WallWidget): number => row.value * one.h + 18 * (one.h - 1);
/** A card says its number as large as its height allows, with a line under it where there is room for one. */
const sizes = (one: WallWidget): Record<string, string> => {
    const height = heightOf(one);
    const panel = props.panels[one.id];
    const under = panel?.options?.targets?.length ? 64 : height < 190 ? 0 : 34; // a target has its bar and its words
    const most = (height - 32 - 38 - under) / 1.1;
    const tight = less.value[one.id] ?? 0;
    return {
        '--tv-most': `${Math.round(Math.max(44, Math.min(108, most)) * 0.88 ** tight)}px`,
        '--tv-label': `${Math.max(24, 30 - tight * 3)}px`,
    };
};
/** B5-D01: an alarm fills its card, so that it is seen before it is read; the sign and the words say it too. */
const alarm = (one: WallWidget): string => {
    const panel = props.panels[one.id];
    return panel?.state === 'live' && panel.metrics?.length === 1
        ? (panel.metrics[0]?.alarm ?? '')
        : '';
};
/** What the board says beside such a card, the wall says too: an empty card without a word would look broken. */
const amiss = (one: WallWidget): string => {
    const panel = props.panels[one.id];
    if (emptied(panel)) return say.value('gone_filter');
    return panel?.state === 'needs_update' ? say.value('old_metric') : '';
};
const titleOf = (one: WallWidget): string | undefined =>
    props.panels[one.id]?.title ??
    (props.panels[one.id]?.type === 'activity_feed' ? say.value('attention') : undefined);
/** The days the counted numbers of this page are about. A page of live numbers is about now. */
const days = computed(() => {
    const counted = (here.value?.widgets ?? []).some((one) =>
        ['ok', 'empty'].includes(props.panels[one.id]?.state ?? ''),
    );
    return counted ? formatRange(props.wall.range, props.charts.locale, true) : '';
});

/** Nobody scrolls a wall: a list ends where its card ends, and says how much is missing. */
function fitted(one: WallWidget): Panel | null {
    const panel = props.panels[one.id];
    if (!panel) return null;
    if (panel.type !== 'table' && panel.type !== 'leaderboard' && panel.type !== 'activity_feed')
        return panel;
    const height = heightOf(one);
    const tight = less.value[one.id] ?? 0;
    const most = Math.max(1, Math.floor((height - 200) / 66) - tight);
    if (panel.type === 'activity_feed')
        return {
            ...panel,
            feed: panel.feed
                ?.slice(0, Math.max(1, Math.floor((height - 100) / 104) - tight))
                .map((entry) => ({ ...entry, href: null, action: null })),
        };
    return panel.rows && panel.rows.length > most
        ? {
              ...panel,
              rows: panel.rows.slice(0, most),
              more: (panel.count ?? panel.rows.length) - most,
          }
        : panel;
}
const updated = computed(() =>
    props.age === null
        ? ''
        : props.age < 120
          ? say.value('updated', { count: Math.max(0, props.age) })
          : say.value('updated_long', { count: Math.floor(props.age / 60) }),
);
</script>

<template>
    <div
        ref="room"
        class="wall-room"
        :data-theme="wall.theme"
        :class="{ 'is-contrast': wall.high_contrast, 'is-still': wall.reduce_motion }"
        data-testid="wall"
    >
        <div
            class="wall"
            :style="{ transform: `translate(${shift.x}px, ${shift.y}px) scale(${scale})` }"
        >
            <header class="wall-h">
                <h1>{{ here?.name ?? wall.name }}</h1>
                <span v-if="live" class="wall-live"
                    ><i aria-hidden="true"></i>{{ say('live') }}</span
                >
                <span class="wall-scope">{{ say(`scope.${wall.scope}`) }}</span>
                <span v-if="days" class="wall-scope">{{ days }}</span>
                <span class="wall-at">{{ updated }}</span>
                <span class="wall-clock">{{ clock }}</span>
            </header>
            <Transition name="wall-page">
                <div
                    v-if="here"
                    :key="page"
                    class="wall-grid"
                    :style="{ gridAutoRows: `${row}px` }"
                >
                    <div
                        v-for="one in here.widgets"
                        :key="one.id"
                        class="wall-w"
                        :class="[
                            alarm(one) ? `is-${alarm(one)}` : '',
                            { 'is-low': heightOf(one) < 190 },
                        ]"
                        :style="[place(one), sizes(one)]"
                        :data-widget="one.id"
                    >
                        <div
                            v-if="LOCKS.includes(panels[one.id]?.state ?? '')"
                            class="wall-lock"
                            data-testid="wall-lock"
                        >
                            <span aria-hidden="true">🔒</span>
                            <p>{{ lockedText(one) }}</p>
                        </div>
                        <WallQueues
                            v-else-if="panels[one.id]?.queues"
                            :queues="panels[one.id]?.queues ?? []"
                            :cap="panels[one.id]?.cap_minutes ?? 30"
                            :height="heightOf(one)"
                            :locale="charts.locale"
                            :say="say"
                        />
                        <div v-else-if="amiss(one)" class="wall-amiss" data-testid="wall-amiss">
                            <h2>{{ panels[one.id]?.title ?? '' }}</h2>
                            <p><span aria-hidden="true">◌</span> {{ amiss(one) }}</p>
                        </div>
                        <ReportPanel
                            v-else
                            fit
                            :title="titleOf(one)"
                            :panel="fitted(one)"
                            :copy="charts"
                            :timezone="wall.timezone"
                            tv
                        />
                    </div>
                </div>
            </Transition>
            <p v-if="!here" class="wall-none">{{ say('empty') }}</p>
            <footer v-if="pages.length > 1" class="wall-f">
                <span>{{
                    say('page', {
                        page: page + 1,
                        pages: pages.length,
                        name: here?.name ?? '',
                    })
                }}</span>
                <span class="wall-bars" aria-hidden="true"
                    ><i v-for="(_, i) in pages" :key="i" :class="{ on: i === page }"></i
                ></span>
                <span class="wall-next">{{
                    say('next', { name: next?.name ?? '', count: left })
                }}</span>
            </footer>
        </div>
    </div>
</template>

<style>
.wall-room {
    position: relative;
    width: 100%;
    height: 100%;
    overflow: hidden;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
}
/* B5-S03 §B: no middle greys, thick edges, and a state is said by turning ink and paper round, never by a hue alone. */
.wall-room.is-contrast {
    --ds-page-bg: black;
    --ds-panel-bg: black;
    --ds-panel-soft: black;
    --ds-inset-bg: black;
    --ds-text-primary: white;
    --ds-text-ink: white;
    --ds-text-secondary: white;
    --ds-text-muted: white;
    --ds-text-faint: white;
    --ds-text-label: white;
    --ds-border: white;
    --ds-border-soft: white;
    --ds-border-strong: white;
    --ds-warn-bg: white;
    --ds-warn-text: black;
    --ds-warn-border: white;
    --ds-success-bg: black;
    --ds-success-text: white;
    --ds-status-closed-bg: black;
    --ds-status-closed-fg: white;
    --ds-danger-bg: white;
    --ds-danger-text: black;
    --ds-danger-border: white;
    --ds-sla-soon-bg: white;
    --ds-sla-soon-fg: black;
    --ds-sla-breach-bg: white;
    --ds-sla-breach-fg: black;
}
.wall-room.is-contrast[data-theme='light'] {
    --ds-page-bg: white;
    --ds-panel-bg: white;
    --ds-panel-soft: white;
    --ds-inset-bg: white;
    --ds-text-primary: black;
    --ds-text-ink: black;
    --ds-text-secondary: black;
    --ds-text-muted: black;
    --ds-text-faint: black;
    --ds-text-label: black;
    --ds-border: black;
    --ds-border-soft: black;
    --ds-border-strong: black;
    --ds-warn-bg: black;
    --ds-warn-text: white;
    --ds-warn-border: black;
    --ds-success-bg: white;
    --ds-success-text: black;
    --ds-status-closed-bg: white;
    --ds-status-closed-fg: black;
    --ds-danger-bg: black;
    --ds-danger-text: white;
    --ds-danger-border: black;
    --ds-sla-soon-bg: black;
    --ds-sla-soon-fg: white;
    --ds-sla-breach-bg: black;
    --ds-sla-breach-fg: white;
}
.wall {
    position: absolute;
    inset-block-start: 0;
    left: 0; /* the scale below counts from the physical corner */
    width: 1920px;
    height: 1080px;
    display: flex;
    flex-direction: column;
    transform-origin: 0 0;
    font-size: 30px;
    line-height: 1.35;
    user-select: none;
}
.wall-h {
    height: 102px;
    flex: none;
    display: flex;
    align-items: center;
    gap: 24px;
    padding: 0 36px;
    border-block-end: 1px solid var(--ds-border);
}
.wall-h h1 {
    margin: 0;
    font-size: 40px;
    font-weight: 600;
    letter-spacing: -0.01em;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.wall-live {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    padding: 4px 20px;
    border: 2px solid var(--ds-health-healthy);
    border-radius: 999px;
    color: var(--ds-success-text);
    font-size: 24px;
    font-weight: 600;
    letter-spacing: 0.1em;
}
.wall-live i {
    width: 14px;
    height: 14px;
    border-radius: 50%;
    background: var(--ds-health-healthy);
    animation: wall-pulse 2s ease-in-out infinite;
}
@keyframes wall-pulse {
    50% {
        opacity: 0.35;
    }
}
.wall-scope,
.wall-at {
    color: var(--ds-text-muted);
    font-size: 26px;
    white-space: nowrap;
}
.wall-at {
    margin-inline-start: auto;
    font-variant-numeric: tabular-nums;
}
.wall-clock {
    font-size: 40px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.wall-grid {
    flex: 1;
    min-height: 0;
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 18px;
    align-content: start;
    padding: 26px 36px;
}
.wall-w {
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    border-radius: 14px;
    background: var(--ds-panel-bg);
    outline: 1px solid var(--ds-border);
    outline-offset: -1px;
}
.is-contrast .wall-w {
    outline-width: 3px;
    outline-offset: -3px;
}
.wall-w.is-warning {
    background: var(--ds-warn-bg);
    outline: 2px solid var(--ds-warn-border);
    outline-offset: -2px;
}
.wall-w.is-bad {
    background: var(--ds-danger-bg);
    outline: 2px solid var(--ds-danger-border);
    outline-offset: -2px;
}
.wall-w.is-warning > *,
.wall-w.is-bad > * {
    background: none;
}
.wall .wall-w.is-warning .label,
.wall .wall-w.is-warning .note {
    color: var(--ds-warn-text);
}
.wall .wall-w.is-bad .label,
.wall .wall-w.is-bad .note {
    color: var(--ds-danger-text);
}
.wall-amiss {
    padding: 22px 26px;
    color: var(--ds-text-muted);
    font-size: 26px;
}
.wall-amiss h2 {
    margin: 0 0 10px;
    font-size: 30px;
    font-weight: 600;
    color: var(--ds-text-primary);
}
.wall-amiss p {
    margin: 0;
}
.wall-w > * {
    height: 100%;
    box-sizing: border-box;
    border: 0;
}
/* Read from across the room: nothing on a wall is set smaller than this. The unit stands in the line above the chart. */
.wall .wall-w .metric-keys {
    gap: 6px 34px;
    font-size: 24px;
}
.wall .wall-w .delta-chip {
    font-size: 24px;
}
.wall .wall-w .series-mark {
    zoom: 1.7;
}
.wall .wall-w .is-card {
    padding-block: 16px;
}
/* a low card: the number and its name, nothing that would be cut in half */
.wall .wall-w.is-low .note,
.wall .wall-w.is-low .scale,
.wall .wall-w.is-low .band {
    display: none;
}
.wall .wall-w .live-mark:not(.is-bare) {
    display: none; /* the mark stands in the head of the wall */
}
.wall .wall-w .live-mark .dot {
    width: 14px;
    height: 14px;
}
.wall .wall-w .spark {
    zoom: 1.8;
}
.wall .wall-w .missing {
    font-size: 28px;
}
.wall .wall-w svg .unit {
    display: none;
}
.wall-lock {
    display: flex;
    align-items: center;
    gap: 26px;
    padding: 24px 30px;
    color: var(--ds-text-muted);
    font-size: 26px;
}
.wall-lock span {
    font-size: 40px;
}
.wall-lock p {
    margin: 0;
}
.wall-none {
    margin: auto;
    color: var(--ds-text-muted);
    font-size: 40px;
}
.wall-f {
    height: 70px;
    flex: none;
    display: flex;
    align-items: center;
    gap: 20px;
    padding: 0 36px;
    border-block-start: 1px solid var(--ds-border);
    color: var(--ds-text-muted);
    font-size: 24px;
    font-variant-numeric: tabular-nums;
}
.wall-bars {
    display: inline-flex;
    gap: 10px;
}
.wall-bars i {
    width: 22px;
    height: 8px;
    border-radius: 4px;
    background: var(--ds-border-strong);
}
.wall-bars i.on {
    width: 56px;
    background: var(--ds-text-primary);
}
.is-contrast .wall-bars i:not(.on) {
    background: transparent;
    outline: 2px solid var(--ds-text-primary);
    outline-offset: -2px;
}
.wall-next {
    margin-inline-start: auto;
}
.wall-page-enter-active {
    transition: opacity 400ms ease;
}
.wall-page-enter-from {
    opacity: 0;
}
.wall-page-leave-active {
    display: none;
}
/* B5-D06: pages cut, the dot is a still ring. */
.is-still .wall-page-enter-active {
    transition: none;
}
.is-still .wall-live i {
    animation: none;
    background: transparent;
    box-shadow: inset 0 0 0 4px var(--ds-health-healthy);
}
.is-still * {
    animation: none !important;
    transition: none !important;
}
@media (prefers-reduced-motion: reduce) {
    .wall-live i {
        background: transparent;
        box-shadow: inset 0 0 0 4px var(--ds-health-healthy);
    }
}
</style>
