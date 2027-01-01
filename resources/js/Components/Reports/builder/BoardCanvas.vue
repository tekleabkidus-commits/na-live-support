<script setup lang="ts">
// B5-H01, H09, H11, H12, H14: the board. In view it is a grid of panels; while building, every widget can be taken with
// the mouse, or chosen and moved with the arrow keys (Shift changes the size). What a widget shows, and every state it
// can be in, is drawn by ReportPanel: here stand only the two states somebody can repair on the spot.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import ReportPanel from '../ReportPanel.vue';
import type { ChartCopy, Drill, Panel } from '../types';
import type { Say } from '../shell/words';
import { emptied } from './panels';
import { COLUMNS, put, reading, rowsOf, step } from './layout';
import type { Entry, Grid, Place, Spec, Widget } from './types';

const props = defineProps<{
    widgets: Widget[];
    panels: Record<string, Panel | null>;
    wrong: Record<string, { code: string; text: string }[]>;
    building: boolean;
    /** one column, every card as high as it likes */
    phone?: boolean;
    selected: string | null;
    grid: Grid;
    dictionary: Map<string, Entry>;
    charts: ChartCopy;
    timezone: string;
    title: (widget: Widget) => string;
    say: Say;
    /** may this person open the live floor? Behind a live number stands no list, the floor itself does */
    floor?: boolean;
}>();
const emit = defineEmits<{
    select: [id: string];
    change: [widgets: Widget[]];
    spec: [id: string, spec: Spec];
    remove: [id: string];
    drop: [type: string, place: Place];
    drill: [payload: Drill, id: string];
    retry: [id: string];
}>();

const ROW = 44;
const GAP = 10;
const canvas = ref<HTMLElement | null>(null);
const width = ref(1100);
let watcher: ResizeObserver | null = null;
onMounted(() => {
    watcher = new ResizeObserver(([entry]) => {
        if (entry) width.value = entry.contentRect.width;
    });
    if (canvas.value) watcher.observe(canvas.value);
});
const column = computed(() => (width.value + GAP) / COLUMNS);

/** What the board would look like if the mouse were let go now. */
const draft = ref<Widget[] | null>(null);
const shown = computed(() => reading(draft.value ?? props.widgets));
const rows = computed(() => rowsOf(draft.value ?? props.widgets));
const said = ref('');

const least = (type: string): [number, number] => props.grid.sizes[type]?.min ?? [2, 2];
const cell = (clientX: number, clientY: number): { x: number; y: number } => {
    const box = canvas.value?.getBoundingClientRect();
    return {
        x: (clientX - (box?.left ?? 0)) / column.value,
        y: (clientY - (box?.top ?? 0)) / (ROW + GAP),
    };
};

// ── the mouse ──
let hold: { id: string; kind: 'move' | 'size'; from: Place; at: { x: number; y: number } } | null =
    null;
const held = ref<string | null>(null);

function take(event: PointerEvent, widget: Widget, kind: 'move' | 'size'): void {
    emit('select', widget.id);
    if (event.button !== 0 || event.pointerType === 'touch') return;
    hold = { id: widget.id, kind, from: { ...widget }, at: cell(event.clientX, event.clientY) };
    window.addEventListener('pointermove', drag);
    window.addEventListener('pointerup', release);
    window.addEventListener('pointercancel', stop);
    window.addEventListener('keydown', escape, true);
}
function drag(event: PointerEvent): void {
    if (!hold) return;
    const now = cell(event.clientX, event.clientY);
    const dx = Math.round(now.x - hold.at.x);
    const dy = Math.round(now.y - hold.at.y);
    if (!draft.value && dx === 0 && dy === 0) return;
    held.value = hold.id;
    const type = props.widgets.find((widget) => widget.id === hold?.id)?.spec.type ?? '';
    draft.value = put(
        props.widgets,
        hold.id,
        hold.kind === 'move'
            ? { x: hold.from.x + dx, y: hold.from.y + dy }
            : { w: hold.from.w + dx, h: hold.from.h + dy },
        least(type),
    );
}
function release(): void {
    const made = draft.value;
    stop();
    if (made) emit('change', made);
}
function escape(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.stopPropagation();
        stop();
    }
}
function stop(): void {
    hold = null;
    held.value = null;
    draft.value = null;
    window.removeEventListener('pointermove', drag);
    window.removeEventListener('pointerup', release);
    window.removeEventListener('pointercancel', stop);
    window.removeEventListener('keydown', escape, true);
}
onBeforeUnmount(() => {
    stop();
    watcher?.disconnect();
});

// ── the keyboard ──
function key(event: KeyboardEvent, widget: Widget): void {
    const arrows: Record<string, [number, number]> = {
        ArrowLeft: [-1, 0],
        ArrowRight: [1, 0],
        ArrowUp: [0, -1],
        ArrowDown: [0, 1],
    };
    const by = arrows[event.key];
    if (event.key === 'Delete') {
        event.preventDefault();
        emit('remove', widget.id);
        return;
    }
    if (!by) return;
    event.preventDefault();
    const min = least(widget.spec.type);
    const next = event.shiftKey
        ? put(props.widgets, widget.id, { w: widget.w + by[0], h: widget.h + by[1] }, min)
        : by[0] !== 0
          ? put(props.widgets, widget.id, { x: widget.x + by[0] }, min)
          : step(props.widgets, widget.id, by[1] as -1 | 1);
    emit('change', next);
    tell(next, widget);
}
function tell(next: Widget[], widget: Widget): void {
    const now = next.find((one) => one.id === widget.id);
    if (now)
        said.value = props.say('canvas.moved', {
            name: props.title(widget),
            row: now.y + 1,
            from: now.x + 1,
            to: now.x + now.w,
        });
}

// ── a widget that comes from the palette ──
const coming = ref<Place | null>(null);
function hover(type: string, clientX: number, clientY: number): void {
    const box = canvas.value?.getBoundingClientRect();
    const [w, h] = props.grid.sizes[type]?.start ?? [3, 2];
    if (
        !box ||
        clientX < box.left ||
        clientX > box.right ||
        clientY < box.top ||
        clientY > Math.max(box.bottom, box.top + 200)
    ) {
        coming.value = null;
        return;
    }
    const at = cell(clientX, clientY);
    coming.value = {
        x: Math.max(0, Math.min(COLUMNS - w, Math.round(at.x - w / 2))),
        y: Math.max(0, Math.floor(at.y)),
        w,
        h,
    };
}
function letGo(type: string): void {
    const place = coming.value;
    coming.value = null;
    if (place) emit('drop', type, place);
}
defineExpose({ hover, letGo, tell });

// ── what can be put right on the card itself ──
const retired = (widget: Widget): { key: string; next: string; name: string } | null => {
    const fault = props.panels[widget.id]?.faults?.find((one) => one.code === 'metric_deprecated');
    const next = fault?.needs?.[0];
    return fault?.metric && next
        ? { key: fault.metric, next, name: props.dictionary.get(next)?.label ?? next }
        : null;
};
function swap(widget: Widget, from: string, to: string): void {
    emit('spec', widget.id, {
        ...widget.spec,
        metrics: widget.spec.metrics.map((one) => (one === from ? to : one)),
    });
}
/** Only where nothing is left to show: a deleted queue keeps its past, and ReportPanel says so beside it. */
const goneOf = (widget: Widget): string => {
    const panel = props.panels[widget.id];
    return emptied(panel) ? (panel?.gone ?? []).map((one) => one.label).join(', ') : '';
};

const isLow = (widget: Widget): boolean => !props.phone && widget.h <= 2;
const place = (at: Place): Record<string, string> => ({
    gridColumn: `${at.x + 1} / span ${at.w}`,
    gridRow: `${at.y + 1} / span ${at.h}`,
});
</script>

<template>
    <div
        ref="canvas"
        class="rb-canvas"
        :class="{ 'is-building': building, 'is-held': held !== null }"
        :role="building ? 'group' : undefined"
        :aria-label="building ? say('canvas.label') : undefined"
        data-testid="board-canvas"
    >
        <article
            v-for="widget in shown"
            :key="widget.id"
            class="rb-widget"
            :class="{
                'is-selected': building && selected === widget.id,
                'is-wrong': building && (wrong[widget.id]?.length ?? 0) > 0,
                'is-held': held === widget.id,
                'is-low': isLow(widget),
            }"
            :style="place(widget)"
            :data-widget="widget.id"
            :data-type="widget.spec.type"
        >
            <span v-if="building && selected === widget.id" class="rb-flag">{{
                say('canvas.selected')
            }}</span>

            <div v-if="retired(widget)" class="rb-card is-old" data-testid="needs-update">
                <header>
                    <h3>{{ title(widget) }}</h3>
                    <span class="rb-badge is-warn"
                        ><span aria-hidden="true">◷</span> {{ charts.needs_update }}</span
                    >
                </header>
                <p class="is-warn">
                    {{ say('canvas.retired', { name: retired(widget)?.name ?? '' }) }}
                </p>
                <div v-if="building" class="rb-row rb-over-all">
                    <button
                        type="button"
                        class="rp-btn p"
                        data-testid="switch-metric"
                        @click="
                            swap(widget, retired(widget)?.key ?? '', retired(widget)?.next ?? '')
                        "
                    >
                        {{ say('canvas.switch', { name: retired(widget)?.name ?? '' }) }}
                    </button>
                    <button type="button" class="rp-btn" @click="emit('remove', widget.id)">
                        {{ say('canvas.remove') }}
                    </button>
                </div>
                <p>{{ say('canvas.retired_note') }}</p>
            </div>

            <div v-else-if="goneOf(widget)" class="rb-card" data-testid="filter-gone">
                <header>
                    <h3>{{ title(widget) }}</h3>
                    <span class="rb-badge"
                        ><span aria-hidden="true">◌</span> {{ say('canvas.gone') }}</span
                    >
                </header>
                <p>{{ say('canvas.gone_text', { names: goneOf(widget) }) }}</p>
                <div v-if="building" class="rb-row rb-over-all">
                    <button type="button" class="rp-btn" @click="emit('select', widget.id)">
                        {{ say('canvas.gone_choose') }}
                    </button>
                </div>
            </div>

            <button
                v-else-if="widget.spec.metrics.length === 0 && widget.spec.type !== 'activity_feed'"
                type="button"
                class="rb-card is-blank"
                @click="emit('select', widget.id)"
            >
                <strong>{{ say(`type.${widget.spec.type}`) }}</strong>
                <span>{{ say('canvas.choose_text') }}</span>
            </button>

            <ReportPanel
                v-else
                class="rb-panel"
                :fit="!phone"
                :panel="panels[widget.id] ?? null"
                :copy="charts"
                :timezone="timezone"
                :title="title(widget)"
                :compact="widget.w <= 3 && widget.spec.type !== 'kpi_card'"
                :drill="!building && (panels[widget.id]?.state !== 'live' || floor)"
                @drill="emit('drill', $event, widget.id)"
                @retry="emit('retry', widget.id)"
            />

            <!-- while building, the whole card is the handle: nothing in it answers but the repairs above -->
            <button
                v-if="building"
                type="button"
                class="rb-cover"
                :aria-label="say('canvas.edit', { name: title(widget) })"
                :aria-pressed="selected === widget.id"
                :data-testid="`cover-${widget.id}`"
                @pointerdown="take($event, widget, 'move')"
                @click="emit('select', widget.id)"
                @keydown="key($event, widget)"
            ></button>
            <span
                v-if="building"
                class="rb-corner"
                aria-hidden="true"
                :data-testid="`corner-${widget.id}`"
                @pointerdown.stop="take($event, widget, 'size')"
            ></span>
        </article>

        <div v-if="coming" class="rb-coming" :style="place(coming)" aria-hidden="true"></div>
        <div
            v-if="building && widgets.length"
            class="rb-drop"
            :style="{ gridColumn: '1 / -1', gridRow: `${rows + 1} / span 2` }"
        >
            {{ say('canvas.drop') }}
        </div>
        <p class="sr-only" aria-live="polite">{{ said }}</p>
    </div>
</template>
