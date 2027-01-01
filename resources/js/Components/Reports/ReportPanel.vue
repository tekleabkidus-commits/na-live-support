<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import ActivityFeed from './charts/ActivityFeed.vue';
import BarChart from './charts/BarChart.vue';
import './charts/charts.css';
import DataTable from './charts/DataTable.vue';
import HeatMap from './charts/HeatMap.vue';
import KpiCard from './charts/KpiCard.vue';
import KpiGroup from './charts/KpiGroup.vue';
import LineChart from './charts/LineChart.vue';
import { SLOTS } from './charts/look';
import MetricKeys from './charts/MetricKeys.vue';
import PanelNotice from './charts/PanelNotice.vue';
import PieChart from './charts/PieChart.vue';
import { useWidth } from './charts/points';
import SeriesTable from './charts/SeriesTable.vue';
import StepsChart from './charts/StepsChart.vue';
import StripChart from './charts/StripChart.vue';
import { dimensionName, nameOf, summaryOf, trend } from './charts/words';
import DeltaChip from './DeltaChip.vue';
import FormulaButton from './FormulaButton.vue';
import { formatBucket, formatTick, formatValue, say, zoneName } from './format';
import LiveMark from './LiveMark.vue';
import FigureValue from './charts/FigureValue.vue';
import type { ChartCopy, Drill, Panel } from './types';

// The one frame of every number of Document 15: report pages, dashboards, the builder's preview and the wall all draw a
// panel with this, in every type and every state. It shows what PanelReader said and works nothing out (BR-01).
const props = defineProps<{
    /** null = not here yet: the skeleton. */
    panel: Panel | null;
    copy: ChartCopy;
    timezone: string;
    /** What the page calls it. Without one the panel's own title counts, then the names of its numbers. */
    title?: string;
    sub?: string;
    compact?: boolean;
    tv?: boolean;
    /** Numbers open the list behind them. */
    drill?: boolean;
    /** The id of the full breakdown table on the page, for "Showing 6 of 9 queues" where the panel does not hold the rest. */
    breakdown?: string;
    /** The frame without its border, for a widget that already has one. */
    bare?: boolean;
    /** The place has a height of its own (a widget, a wall): the panel fills it, and a line chart takes what is left. */
    fit?: boolean;
}>();
const emit = defineEmits<{
    drill: [payload: Drill];
    retry: [];
    clock: [payload: { key: string }];
}>();

const id = useId();
const root = ref<HTMLElement | null>(null);
const width = useWidth(root, 900);
/** Below this a chart is a headline, a line and its table (B5-F17). */
const narrow = computed(() => width.value < 372);
const brief = computed(() => !props.tv && (narrow.value || props.compact === true));

// ── a chart as high as its place ──
const chart = ref<{ $el: HTMLElement } | null>(null);
const room = ref(0);
let ruler: ResizeObserver | null = null;
watch(chart, (now) => {
    ruler?.disconnect();
    if (!now || !props.fit) return;
    ruler = new ResizeObserver(([entry]) => {
        if (entry) room.value = entry.contentRect.height;
    });
    ruler.observe(now.$el);
});
onBeforeUnmount(() => ruler?.disconnect());
/** The line under a compared plot belongs to the plot and needs its own room. */
const plotHeight = computed(() =>
    props.fit && room.value > 0
        ? Math.max(
              props.tv ? 180 : 96,
              Math.floor(room.value) - (compared.value ? (props.tv ? 44 : 24) : 0),
          )
        : undefined,
);

const table = ref(false);
watch(
    () => [props.panel?.type, props.panel?.by.join()],
    () => (table.value = false),
);

const state = computed(() => props.panel?.state ?? null);
const drawn = computed(() => state.value === 'ok');
const heads = computed(() => props.panel?.metrics ?? []);
const only = computed(() => (heads.value.length === 1 ? heads.value[0] : undefined));
const card = computed(() => props.panel?.type === 'kpi_card');
const triad = computed(
    () => card.value && heads.value.some((head) => head.formula.companions.length > 0),
);
const oneUnit = computed(() => new Set(heads.value.map((head) => head.unit)).size === 1);
const drawnAs = computed(() => props.panel?.options.draw);

const titled = computed(() => {
    if (props.title) return props.title;
    if (props.panel?.title) return props.panel.title;
    const names = heads.value.map((head) => nameOf(head, heads.value));
    const by = (props.panel?.by ?? []).map((one) => dimensionName(one, props.copy)).filter(Boolean);
    if (names.length > 2 && by.length)
        return say(props.copy.by_dimension, { dimension: by.join(' · ') });
    const all = names.length > 3 ? [names[0], '…'] : names;
    return [all.join(', '), ...by].filter(Boolean).join(' · ');
});
/** Under the title: how it was counted, in what, how fine, and by whose clock (Doc 15 §9, B5-F04). */
const below = computed(() => {
    if (props.sub !== undefined) return props.sub;
    if (!drawn.value || !props.panel) return '';
    const head = only.value ?? heads.value[0];
    if (!head) return '';
    const said: string[] = [];
    if (only.value && head.full_label.startsWith(`${head.label} · `)) {
        said.push(head.full_label.slice(head.label.length + 3));
    }
    if (pictured.value && oneUnit.value && head.unit !== 'seconds') {
        said.push(say(props.copy[`unit_${head.unit}`], { currency: head.currency ?? '' }));
    }
    if (props.panel.type === 'line')
        said.push(props.copy[`grain_${props.panel.grain ?? 'day'}`] ?? '');
    if (props.panel.type === 'line' || props.panel.type === 'heatmap') {
        said.push(
            say(props.copy.zone, { zone: zoneName(props.timezone, props.panel.buckets?.[0]?.at) }),
        );
    }
    return said.filter(Boolean).join(' · ');
});

// ── six and no more (owner decision, Batch 5): what is left out is said beside the title ──
const cut = computed(() => {
    const panel = props.panel;
    if (!drawn.value || !panel || drawnAs.value === 'steps') return null;
    if (panel.type === 'line') {
        const shown = panel.series?.length ?? 0;
        return panel.by.length && (panel.more ?? 0) > 0
            ? { shown, all: shown + (panel.more ?? 0), here: false }
            : null;
    }
    if (panel.type !== 'bar' && panel.type !== 'pie') return null;
    const held = new Set((panel.rows ?? []).map((row) => row.group[0]?.id ?? '—')).size;
    const all = panel.by.length > 1 ? held : Math.max(held, panel.count ?? held);
    return all > SLOTS ? { shown: Math.min(held, SLOTS), all, here: held >= all } : null;
});
const things = computed(() => dimensionName(props.panel?.by[0], props.copy, true));

const pictured = computed(() => {
    const type = props.panel?.type;
    return (
        drawn.value &&
        (type === 'line' ||
            type === 'bar' ||
            type === 'pie' ||
            type === 'heatmap' ||
            drawnAs.value === 'steps')
    );
});
const listed = computed(() => props.panel?.type === 'table' && drawnAs.value !== 'steps');
const goneText = computed(() =>
    (props.panel?.gone ?? [])
        .map((one) =>
            say(props.copy.gone_filter, {
                label: one.label,
                dimension: dimensionName(one.dimension, props.copy),
            }),
        )
        .join(' · '),
);
/** A table on a phone is a list first; the whole table is one press away. */
const switches = computed(
    () =>
        !props.tv &&
        (pictured.value || (listed.value && drawn.value && narrow.value && heads.value.length > 1)),
);
/** A narrow panel has its switch below the picture; one that must fit its card has no room there and keeps it on top. */
const foot = computed(() => switches.value && narrow.value && !props.compact && !props.fit);
const summary = computed(() =>
    pictured.value && props.panel && !props.tv && drawnAs.value !== 'strip'
        ? summaryOf(props.panel, props.copy, props.timezone)
        : '',
);
const stripSummary = computed(() => {
    const panel = props.panel;
    if (!drawn.value || !panel || drawnAs.value !== 'strip' || props.tv) return '';
    const said = (panel.series ?? []).flatMap((one) => {
        const known = one.values.filter((value): value is number => value !== null);
        const hit = known.filter((value) => value < 100).length;
        return hit
            ? [say(props.copy.sum_strip, { name: one.label, count: hit, all: known.length })]
            : [];
    });
    return said.length ? said.join(' ') : (props.copy.sum_strip_none ?? '');
});

/** The hour that comes twice, explained once (EC-01). */
const twice = computed(() => {
    const bucket =
        props.panel?.grain === 'hour' ? props.panel.buckets?.find((one) => one.twice) : undefined;
    if (!drawn.value || !bucket) return '';
    const hour = formatTick(bucket, 'hour', props.timezone, props.copy.locale).slice(0, 2);
    return say(props.copy.hour_twice, {
        day: formatBucket({ at: bucket.at }, 'day', props.timezone, props.copy.locale),
        hour,
        houra: `${hour}a`,
        hourb: `${hour}b`,
    });
});
/** The hour that the clock left out in spring: the axis goes on without it, and this says why (B5-K08). */
const skipped = computed(() => {
    const buckets = props.panel?.grain === 'hour' ? (props.panel.buckets ?? []) : [];
    const hour = (at: string): number =>
        Number(formatTick({ at }, 'hour', props.timezone, props.copy.locale).slice(0, 2));
    const before = buckets.find((one, i) => {
        const next = buckets[i + 1];
        return next !== undefined && (hour(next.at) - hour(one.at) + 24) % 24 === 2;
    });
    if (!drawn.value || !before) return '';
    return say(props.copy.hour_missing, {
        day: formatBucket({ at: before.at }, 'day', props.timezone, props.copy.locale),
        hour: String((hour(before.at) + 1) % 24).padStart(2, '0'),
    });
});
const money = computed(() =>
    card.value
        ? ''
        : heads.value
              .flatMap((head) => head.other_currencies ?? [])
              .map((one) =>
                  formatValue(one.amount, 'money', {
                      currency: one.currency,
                      locale: props.copy.locale,
                  }),
              )
              .filter((text, at, all) => all.indexOf(text) === at)
              .join(', '),
);
const keyed = computed(
    () => pictured.value && heads.value.length > 1 && (oneUnit.value || drawnAs.value === 'steps'),
);
const compared = computed(() => props.panel?.series?.some((one) => one.earlier) === true);
/** A phone says the headline first and draws a small line under it. */
const headline = computed(() =>
    brief.value && drawn.value && props.panel?.type === 'line' && drawnAs.value !== 'strip'
        ? only.value
        : undefined,
);
const said = computed(() =>
    headline.value && props.compact
        ? trend(headline.value, heads.value, props.copy)
        : summary.value,
);
</script>

<template>
    <!-- loading: the frame is there before the numbers are (B5-F19) -->
    <div
        v-if="panel === null"
        ref="root"
        role="group"
        class="panel is-loading"
        :class="{ 'is-tv': tv, 'is-bare': bare }"
        aria-busy="true"
    >
        <h3 v-if="title" class="title">{{ title }}</h3>
        <div class="bone is-short" aria-hidden="true"></div>
        <div class="bone" aria-hidden="true"></div>
        <div v-if="!compact" class="bone is-tall" aria-hidden="true"></div>
        <span class="sr-only">{{ copy.loading }}</span>
    </div>

    <!-- the numbers that stand together: one frame, no parts (BR-05) -->
    <div
        v-else-if="triad && (drawn || state === 'empty')"
        ref="root"
        role="group"
        class="whole"
        :class="{ 'is-fit': fit }"
        :aria-label="titled"
    >
        <KpiGroup
            :panel="title ? { ...panel, title } : panel"
            :copy="copy"
            :compact="compact"
            :tv="tv"
            :drill="drill"
            @drill="emit('drill', $event)"
            @clock="emit('clock', $event)"
        />
    </div>

    <!-- one number -->
    <div
        v-else-if="card && only && (drawn || state === 'empty' || state === 'live')"
        ref="root"
        role="group"
        class="panel is-card"
        :class="{ 'is-tv': tv, 'is-bare': bare, 'is-compact': compact, 'is-fit': fit }"
        :aria-label="titled"
    >
        <KpiCard
            :head="only"
            :label="title ?? panel.title ?? nameOf(only, [only])"
            :targets="panel.options.targets"
            :missing="only.total?.value == null && state !== 'live' ? copy.empty_title : undefined"
            :live="state === 'live'"
            :gone="goneText"
            :copy="copy"
            :compact="compact"
            :tv="tv"
            :drill="drill"
            @drill="emit('drill', $event)"
            @clock="emit('clock', $event)"
        />
    </div>

    <component
        :is="pictured ? 'figure' : 'div'"
        v-else
        ref="root"
        :role="pictured ? undefined : 'group'"
        class="panel"
        :class="{
            'is-tv': tv,
            'is-bare': bare,
            'is-compact': compact,
            'is-narrow': narrow,
            'is-fit': fit,
        }"
        :aria-labelledby="titled ? `${id}-title` : undefined"
    >
        <div v-if="titled || $slots.actions || switches" class="header">
            <div class="naming">
                <h3 v-if="titled" :id="`${id}-title`" class="title">{{ titled }}</h3>
                <FormulaButton
                    v-if="only && pictured && !tv"
                    :formula="only.formula"
                    :copy="copy"
                    @clock="emit('clock', $event)"
                />
                <LiveMark v-if="state === 'live'" :label="copy.live ?? ''" />
                <span v-if="cut" class="rc-chip">{{
                    say(copy.showing, { shown: cut.shown, all: cut.all, things })
                }}</span>
                <span v-if="below" class="sub">{{ below }}</span>
            </div>
            <div class="actions">
                <button
                    v-if="cut?.here && !table && !tv"
                    type="button"
                    class="all"
                    @click="table = true"
                >
                    {{ say(copy.see_all, { all: cut.all }) }} <span aria-hidden="true">→</span>
                </button>
                <a
                    v-else-if="cut && !cut.here && breakdown && !tv"
                    :href="`#${breakdown}`"
                    class="all"
                    >{{ say(copy.see_all, { all: cut.all }) }} <span aria-hidden="true">→</span></a
                >
                <button
                    v-if="switches && !foot"
                    type="button"
                    class="rc-button"
                    :aria-pressed="table"
                    @click="table = !table"
                >
                    {{ copy.table_view }}
                </button>
                <slot name="actions" />
            </div>
        </div>

        <ul v-if="panel.gone?.length" class="gone">
            <li v-for="one in panel.gone" :key="one.dimension + one.label" class="rc-chip">
                <span aria-hidden="true">⌫</span>
                {{
                    say(copy.gone_filter, {
                        label: one.label,
                        dimension: dimensionName(one.dimension, copy),
                    })
                }}
            </li>
        </ul>

        <template v-if="drawn">
            <div v-if="headline && !table" class="headline">
                <span class="value"
                    ><FigureValue
                        :head="headline"
                        :cell="headline.total"
                        :copy="copy"
                        :drill="drill"
                        @drill="emit('drill', $event)"
                /></span>
                <DeltaChip :delta="headline.delta" :copy="copy" />
            </div>
            <MetricKeys
                v-if="keyed"
                :heads="heads"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                :marks="
                    table || drawnAs === 'steps' || panel.by.length > 1
                        ? undefined
                        : panel.type === 'line'
                          ? 'line'
                          : 'fill'
                "
                :solid="compared"
                :figures="panel.type === 'line'"
                @drill="emit('drill', $event)"
                @clock="emit('clock', $event)"
            />
            <template v-if="table && !tv">
                <SeriesTable
                    v-if="panel.type === 'line' || panel.type === 'heatmap'"
                    :panel="panel"
                    :copy="copy"
                    :timezone="timezone"
                    :title="titled"
                    :drill="drill"
                    @drill="emit('drill', $event)"
                />
                <DataTable
                    v-else
                    :panel="panel"
                    :copy="copy"
                    :drill="drill"
                    @drill="emit('drill', $event)"
                    @clock="emit('clock', $event)"
                />
            </template>
            <StripChart
                v-else-if="panel.type === 'line' && drawnAs === 'strip'"
                :panel="panel"
                :copy="copy"
                :timezone="timezone"
                :title="titled"
                :brief="narrow"
                :drill="drill"
                @drill="emit('drill', $event)"
            />
            <LineChart
                v-else-if="panel.type === 'line'"
                ref="chart"
                :class="{ 'fit-chart': fit && oneUnit }"
                :height="oneUnit ? plotHeight : undefined"
                :panel="panel"
                :copy="copy"
                :timezone="timezone"
                :title="titled"
                :brief="brief"
                :tv="tv"
                :drill="drill"
                @drill="emit('drill', $event)"
                @clock="emit('clock', $event)"
            />
            <StepsChart
                v-else-if="drawnAs === 'steps' && (panel.type === 'bar' || panel.type === 'table')"
                :panel="panel"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                @drill="emit('drill', $event)"
            />
            <BarChart
                v-else-if="panel.type === 'bar'"
                :panel="panel"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                @drill="emit('drill', $event)"
            />
            <PieChart
                v-else-if="panel.type === 'pie'"
                :panel="panel"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                @drill="emit('drill', $event)"
            />
            <HeatMap
                v-else-if="panel.type === 'heatmap'"
                :panel="panel"
                :copy="copy"
                :upright="width < 760"
                :tv="tv"
                :drill="drill"
                @drill="emit('drill', $event)"
            />
            <KpiGroup
                v-else-if="card"
                :panel="panel"
                :copy="copy"
                :compact="compact"
                :tv="tv"
                :drill="drill"
                @drill="emit('drill', $event)"
                @clock="emit('clock', $event)"
            />
            <DataTable
                v-else
                :panel="panel"
                :copy="copy"
                :drill="drill"
                :tv="tv"
                :list="narrow"
                :ranked="panel.type === 'leaderboard'"
                :first="compact ? 5 : undefined"
                @drill="emit('drill', $event)"
                @clock="emit('clock', $event)"
            />
        </template>
        <template v-else-if="state === 'live'">
            <ActivityFeed
                v-if="panel.type === 'activity_feed'"
                :entries="panel.feed ?? []"
                :copy="copy"
                :timezone="timezone"
                :tv="tv"
            />
            <KpiGroup
                v-else
                :panel="panel"
                :copy="copy"
                :compact="compact"
                :tv="tv"
                :drill="drill"
                @drill="emit('drill', $event)"
                @clock="emit('clock', $event)"
            />
        </template>
        <PanelNotice
            v-else
            :panel="panel"
            :copy="copy"
            :tv="tv"
            :card="card && compact"
            @retry="emit('retry')"
        />

        <component
            :is="pictured ? 'figcaption' : 'div'"
            v-if="said || stripSummary || twice || skipped || money"
            class="caption"
        >
            <p v-if="said || stripSummary">{{ said || stripSummary }}</p>
            <p v-if="twice" class="quiet">{{ twice }}</p>
            <p v-if="skipped" class="quiet">{{ skipped }}</p>
            <p v-if="money" class="quiet">{{ say(copy.other_currency, { amount: money }) }}</p>
        </component>

        <button
            v-if="foot"
            type="button"
            class="rc-button wide"
            :aria-pressed="table"
            @click="table = !table"
        >
            {{
                !pictured
                    ? table
                        ? copy.show_less
                        : copy.table_view
                    : table
                      ? copy.see_chart
                      : copy.see_figures
            }}
        </button>
    </component>
</template>

<style scoped>
.panel {
    min-width: 0;
    margin: 0;
    padding: 13px 14px;
    border: 1px solid var(--ds-border);
    border-radius: 9px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font-size: 12px;
}
.is-card {
    padding: 11px 12px;
}
.is-bare {
    padding: 0;
    border: 0;
    border-radius: 0;
    background: none;
}
.whole {
    min-width: 0;
}
.header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 10px;
}
.naming {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 2px 8px;
    min-width: 0;
}
.title {
    margin: 0;
    font-size: 12.5px;
    font-weight: 600;
    line-height: 1.5;
    color: var(--ds-text-primary);
    overflow-wrap: anywhere;
}
.sub {
    font-size: 11px;
    line-height: 1.5;
    color: var(--ds-text-muted);
}
.is-narrow .header {
    flex-wrap: wrap;
}
.is-narrow .sub {
    flex-basis: 100%;
}
.actions {
    display: flex;
    flex: none;
    align-items: center;
    gap: 6px;
}
.all {
    padding: 0 4px;
    min-height: 24px;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    border: 0;
    border-radius: 3px;
    background: none;
    color: var(--ds-text-primary);
    font: inherit;
    font-size: 11px;
    font-weight: 600;
    text-decoration: none;
    cursor: pointer;
}
.all:hover {
    text-decoration: underline;
}
.all:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.gone {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    margin: 0 0 10px;
    padding: 0;
    list-style: none;
}
.gone .rc-chip {
    white-space: normal;
    border-style: dashed;
    border-radius: 8px;
}
.headline {
    display: flex;
    align-items: baseline;
    gap: 8px;
}
.headline .value {
    font-size: 24px;
    font-weight: 600;
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
}
.caption {
    margin-top: 8px;
}
.caption p {
    margin: 0;
    font-size: 11.5px;
    line-height: 1.55;
    color: var(--ds-text-secondary);
}
.caption .quiet {
    margin-top: 4px;
    font-size: 11px;
    color: var(--ds-text-muted);
}
.wide {
    display: block;
    width: 100%;
    min-height: 48px;
    margin-top: 12px;
    border-radius: 8px;
    font-size: 12px;
    color: var(--ds-text-primary);
}

/* a widget or a card on the wall: the place decides how high the panel is */
.is-fit {
    height: 100%;
    box-sizing: border-box;
}
.panel.is-fit:not(.is-card) {
    display: flex;
    flex-direction: column;
}
.panel.is-fit > * {
    flex: none;
}
.panel.is-fit > .fit-chart {
    flex: 1 1 0;
    min-height: 96px;
}
.is-card.is-fit {
    padding-block: 8px;
}
.whole.is-fit > :deep(*) {
    height: 100%;
    box-sizing: border-box;
    overflow: auto;
}

.is-loading {
    display: grid;
    gap: 8px;
    align-content: start;
}
.bone {
    height: 22px;
    width: 62%;
    border-radius: 4px;
    background: linear-gradient(
        100deg,
        var(--ds-inset-bg) 40%,
        var(--ds-panel-soft) 50%,
        var(--ds-inset-bg) 60%
    );
    background-size: 220% 100%;
    animation: sweep 1.4s linear infinite;
}
.bone.is-short {
    height: 9px;
    width: 42%;
    border-radius: 999px;
}
.bone.is-tall {
    height: 92px;
    width: 100%;
}
@keyframes sweep {
    from {
        background-position: 120% 0;
    }
    to {
        background-position: -100% 0;
    }
}
/* Addendum §C: the skeleton stays, the sweep goes. */
@media (prefers-reduced-motion: reduce) {
    .bone {
        animation: none;
        background: var(--ds-inset-bg);
    }
}

.panel.is-tv {
    padding: 22px 26px;
}
.is-tv .title {
    font-size: 30px;
}
.is-tv .sub {
    font-size: 24px;
}
.is-tv .rc-chip {
    font-size: 24px;
}

@media print {
    .panel {
        break-inside: avoid;
    }
    .actions,
    .wide {
        display: none;
    }
}
</style>
