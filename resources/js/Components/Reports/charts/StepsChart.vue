<script setup lang="ts">
import { computed } from 'vue';
import { formatDay, formatRange, formatValue, say } from '../format';
import type { Cell, ChartCopy, Drill, Head, Panel, Row } from '../types';
import FigureValue from './FigureValue.vue';
import { SLOTS } from './look';
import { nameOf } from './words';

// `draw: 'steps'`: values that have an order of their own (stars, confidence, a promised wait, the age of open work) are
// drawn in that order and never by size. B5-S06: age profile, satisfaction, calibration, promise against wait.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    drill?: boolean;
    tv?: boolean;
}>();
defineEmits<{ drill: [payload: Drill] }>();

const heads = computed(() => props.panel.metrics ?? []);
const dimension = computed(() => props.panel.by[0] ?? '');
const aged = computed(() => dimension.value === 'opened');

/** The number the bar shows: a rate where there is one, because its track is the whole. A count beside it is the size. */
const lead = computed<Head | undefined>(
    () =>
        heads.value.find((head) => head.key.endsWith('_kept')) ??
        heads.value.find((head) => head.unit === 'percent') ??
        heads.value[0],
);
/** What was promised for the step, drawn as a thin line on the same track. */
const claim = computed(() =>
    heads.value.find((head) => head.key.endsWith('_claimed') && head.key !== lead.value?.key),
);
const size = computed(() =>
    heads.value.find((head) => head.unit === 'count' && head.key !== lead.value?.key),
);

const WAITS = ['now', 'short', 'medium', 'long'];
function rank(row: Row): number {
    const id = row.group[0]?.id;
    if (id === null || id === undefined) return Number.POSITIVE_INFINITY;
    if (WAITS.includes(id)) return WAITS.indexOf(id);
    const value = Number(id);
    return Number.isNaN(value) ? Number.MAX_SAFE_INTEGER : -value; // five stars and 90–100% stand on top
}

interface Step {
    key: string;
    name: string;
    cell: Pick<Cell, 'value' | 'n'>;
    claim: number | null;
    size: Cell | null;
    risk: boolean;
    slot: number;
    group?: Record<string, string | null>;
}

// ── the age of open work: the rows are the days on which it was opened ──
const AGES: [string, number][] = [
    ['age_under_1', 1],
    ['age_1_3', 3],
    ['age_3_7', 7],
    ['age_7_30', 31],
    ['age_over_30', Number.POSITIVE_INFINITY],
];
const day = (text: string): number => Date.parse(`${text.slice(0, 10)}T00:00:00Z`) / 86_400_000;
const ages = computed<Step[]>(() => {
    const metric = lead.value;
    const end = day(props.panel.range?.to ?? '');
    if (!metric || Number.isNaN(end)) return [];
    const sums = AGES.map(() => 0);
    for (const row of props.panel.rows ?? []) {
        const opened = day(row.group[0]?.id ?? '');
        if (Number.isNaN(opened)) continue;
        const at = AGES.findIndex(([, upto]) => end - opened < upto);
        sums[at] = (sums[at] ?? 0) + (row.cells[metric.key]?.value ?? 0);
    }
    return AGES.map(([key], index) => {
        const value = sums[index] ?? 0;
        return {
            key,
            name: props.copy[key] ?? '',
            cell: { value, n: value },
            claim: null,
            size: null,
            risk: index === AGES.length - 1 && value > 0,
            slot: index,
        };
    });
});

const steps = computed<Step[]>(() => {
    if (aged.value) return ages.value;
    const metric = lead.value;
    if (!metric) return [];
    const rows = [...(props.panel.rows ?? [])].sort((a, b) => rank(a) - rank(b));
    return rows.map((row, index) => {
        const id = row.group[0]?.id ?? null;
        const cell = row.cells[metric.key];
        const said = claim.value ? (row.cells[claim.value.key]?.value ?? null) : null;
        // A confidence step of 70–80% that was kept less than 70 times in a hundred promises more than it holds.
        const edge = dimension.value === 'step' && id !== null ? Number(id) * 10 : null;
        return {
            key: id ?? '—',
            name: row.group[0]?.label ?? '',
            cell: { value: cell?.value ?? null, n: cell?.n ?? 0 },
            claim: said,
            size: size.value ? (row.cells[size.value.key] ?? null) : null,
            risk:
                edge !== null &&
                metric.unit === 'percent' &&
                cell?.value !== null &&
                cell?.value !== undefined &&
                cell.value < edge,
            slot: index,
            group: { [dimension.value]: id },
        };
    });
});

const rate = computed(() => lead.value?.unit === 'percent');
const most = computed(() => Math.max(0, ...steps.value.map((step) => step.cell.value ?? 0)) || 1);
const part = (value: number): number =>
    Math.max(0, Math.min(1, value / (rate.value ? 100 : most.value)));
/** Ordered steps walk down the ramp; a rate is one thing measured several times, so it has one ink (B5-S06). */
const fill = (step: Step): string =>
    step.risk ? 'rc-fill-risk' : `rc-fill-${rate.value ? 0 : Math.min(step.slot, SLOTS - 1)}`;

const oldest = computed(() => {
    const last = aged.value ? steps.value[steps.value.length - 1] : undefined;
    return last?.risk
        ? say(props.copy.age_oldest, {
              value: formatValue(last.cell.value, 'count', { locale: props.copy.locale }),
          })
        : '';
});
const sized = (step: Step): string =>
    step.size && size.value
        ? say(props.copy.n, {
              count: formatValue(step.size.value, size.value.unit, { locale: props.copy.locale }),
          })
        : '';
</script>

<template>
    <div v-if="lead" class="steps" :class="{ 'is-rate': rate, 'is-tv': tv }">
        <ul class="list">
            <li
                v-for="step in steps"
                :key="step.key"
                class="step"
                :class="{ 'is-risk': step.risk }"
            >
                <span class="name"
                    ><span v-if="step.risk" aria-hidden="true">◷ </span>{{ step.name
                    }}<span v-if="step.risk && !aged" class="sr-only">
                        ({{ copy.claim_over_words }})</span
                    ></span
                >
                <span class="bar">
                    <span v-if="rate" class="track" aria-hidden="true">
                        <span
                            class="fill"
                            :class="fill(step)"
                            :style="{ width: `${part(step.cell.value ?? 0) * 100}%` }"
                        ></span>
                        <span
                            v-if="step.claim !== null"
                            class="claim"
                            :style="{ insetInlineStart: `${part(step.claim) * 100}%` }"
                        ></span>
                    </span>
                    <span
                        v-else-if="step.cell.value"
                        class="fill"
                        :class="fill(step)"
                        :style="{
                            width: `calc((100% - 72px) * ${part(step.cell.value).toFixed(4)})`,
                        }"
                        aria-hidden="true"
                    ></span>
                    <span class="figure rc-num"
                        ><FigureValue
                            :head="lead"
                            :cell="step.cell"
                            :copy="copy"
                            :drill="drill && step.group !== undefined"
                            :group="step.group"
                            :of="step.name"
                            @drill="$emit('drill', $event)"
                        /><small v-if="step.claim !== null && claim">{{
                            say(copy.claimed, {
                                value: formatValue(step.claim, claim.unit, { locale: copy.locale }),
                            })
                        }}</small
                        ><small v-if="sized(step)">{{ sized(step) }}</small></span
                    >
                </span>
            </li>
        </ul>
        <p v-if="aged && panel.range" class="rc-note">
            <template v-if="oldest">{{ oldest }} </template>
            {{ say(copy.age_note, { day: formatDay(panel.range.to, copy.locale) }) }}
        </p>
        <p v-if="claim" class="rc-note">
            {{ copy.claim_mark }}
            <template v-if="steps.some((step) => step.risk)">{{ copy.claim_over }}</template>
        </p>
        <span class="sr-only"
            >{{ nameOf(lead, heads) }},
            {{ panel.range ? formatRange(panel.range, copy.locale) : '' }}</span
        >
    </div>
</template>

<style scoped>
.list {
    display: grid;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.step {
    display: grid;
    align-items: center;
    gap: 10px;
    font-size: 11.5px;
}
/* The names form one column, whatever the longest of them is. */
.list {
    grid-template-columns: fit-content(38%) minmax(0, 1fr);
    column-gap: 10px;
}
.step {
    grid-column: 1 / -1;
    grid-template-columns: subgrid;
}
.name {
    color: var(--ds-text-secondary);
    font-variant-numeric: tabular-nums;
    line-height: 1.35;
}
.is-risk .name,
.is-risk .figure {
    font-weight: 600;
    color: var(--ds-warn-text);
}
.bar {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}
.track {
    position: relative;
    flex: 1;
    min-width: 0;
    height: 14px;
    border-radius: 3px;
    background: var(--ds-chart-track);
}
.fill {
    display: block;
    flex: none;
    height: 14px;
    min-width: 2px;
    border-radius: 2px;
}
.track .fill {
    border-radius: 3px 0 0 3px;
}
.claim {
    position: absolute;
    inset-block: -3px;
    width: 2px;
    margin-inline-start: -1px;
    background: var(--ds-text-ink);
    box-shadow: 0 0 0 1px var(--ds-panel-bg);
}
.figure {
    flex: none;
    font-size: 11px;
    white-space: nowrap;
}
.is-rate .figure {
    min-width: 46px;
    text-align: end;
}
.figure small {
    margin-inline-start: 7px;
    font-size: 10px;
    font-weight: 400;
    color: var(--ds-text-muted);
}
.steps {
    container-type: inline-size;
}
@container (max-width: 380px) {
    .figure small {
        display: block;
        margin-inline-start: 0;
        line-height: 1.3;
    }
}
.is-tv .step,
.is-tv .figure {
    font-size: 18px;
}
.is-tv .track,
.is-tv .fill {
    height: 24px;
}
</style>
