<script setup lang="ts">
import { computed } from 'vue';
import { formatValue, say } from '../format';
import type { ChartCopy, Drill, Panel } from '../types';
import FigureValue from './FigureValue.vue';
import { looksFor, slotsOf, SLOTS } from './look';
import SeriesMark from './SeriesMark.vue';
import { written } from './words';

// B5-S01 A03: a ring with a marker, a name and a number for every part. The number is the server's; a share in per cent is
// shown only where the server sends one, and never worked out here (BR-01). The size of an arc is a position.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    drill?: boolean;
    tv?: boolean;
}>();
defineEmits<{ drill: [payload: Drill] }>();

const R = 44;
const ROUND = 2 * Math.PI * R;
const head = computed(() => props.panel.metrics?.[0]);

const parts = computed(() => {
    const metric = head.value;
    if (!metric) return [];
    const rows = (props.panel.rows ?? []).slice(0, SLOTS);
    const slots = looksFor(
        slotsOf(props.panel),
        rows.map((row) => row.group[0]?.id ?? '—'),
    );
    const values = rows.map((row) => Math.max(0, row.cells[metric.key]?.value ?? 0));
    const sum = values.reduce((all, one) => all + one, 0);
    const whole = Math.max(sum, metric.total?.value ?? 0) || 1;
    let before = 0;
    return rows.map((row, index) => {
        const arc = ((values[index] ?? 0) / whole) * ROUND;
        const gap = arc > 4 && rows.length > 1 ? 1.5 : 0;
        const out = {
            key: row.group[0]?.id ?? '—',
            group: row.group[0],
            cell: row.cells[metric.key],
            slot: slots[index] ?? 0,
            dash: `${Math.max(0, arc - gap)} ${ROUND - Math.max(0, arc - gap)}`,
            offset: -before,
        };
        before += arc;
        return out;
    });
});
const hidden = computed(() =>
    Math.max(0, (props.panel.count ?? parts.value.length) - parts.value.length),
);
const share = (value: number | null | undefined): string =>
    value === null || value === undefined
        ? ''
        : formatValue(value, 'percent', { locale: props.copy.locale });
</script>

<template>
    <div v-if="head" class="pie" :class="{ 'is-tv': tv }">
        <svg viewBox="0 0 110 110" aria-hidden="true">
            <circle cx="55" cy="55" :r="R" class="track" />
            <circle
                v-for="part in parts"
                :key="part.key"
                cx="55"
                cy="55"
                :r="R"
                class="part"
                :stroke="`var(--ds-chart-${part.slot + 1})`"
                :stroke-dasharray="part.dash"
                :stroke-dashoffset="part.offset"
                transform="rotate(-90 55 55)"
            />
            <!-- The palest parts end where the panel begins; the two rings say where that is (B5-A16). -->
            <circle cx="55" cy="55" :r="R + 8" class="rim" />
            <circle cx="55" cy="55" :r="R - 8" class="rim" />
            <text x="55" y="59" text-anchor="middle" class="whole">
                {{ written(head, head.total?.value, copy) }}
            </text>
        </svg>
        <ul class="parts">
            <li v-for="part in parts" :key="part.key">
                <SeriesMark :slot-index="part.slot" />
                <span class="name" :class="{ 'is-none': part.group?.id === null }">{{
                    part.group?.label
                }}</span>
                <span v-if="part.group?.deleted" class="rc-chip">{{ copy.deleted }}</span>
                <strong class="rc-num"
                    ><FigureValue
                        :head="head"
                        :cell="part.cell"
                        :copy="copy"
                        :drill="drill"
                        :group="part.group ? { [part.group.dimension]: part.group.id } : undefined"
                        :of="part.group?.label"
                        @drill="$emit('drill', $event)"
                /></strong>
                <span v-if="share(part.cell?.share)" class="rc-num share">{{
                    share(part.cell?.share)
                }}</span>
            </li>
            <li v-if="hidden" class="hidden-parts">
                {{ say(copy.not_drawn, { count: hidden }) }}
                <span v-if="panel.rest" class="rc-num share"
                    >{{ written(head, panel.rest.value, copy) }} ·
                    {{ share(panel.rest.share) }}</span
                >
            </li>
        </ul>
    </div>
</template>

<style scoped>
.pie {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px 18px;
}
svg {
    flex: none;
    width: 120px;
    height: 120px;
}
circle {
    fill: none;
    stroke-width: 16;
}
.track {
    stroke: var(--ds-chart-track);
}
.rim {
    stroke: var(--ds-chart-edge);
    stroke-width: 0.6;
}
.whole {
    fill: var(--ds-text-primary);
    font-size: 13px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
}
.parts {
    display: grid;
    gap: 7px;
    flex: 1 1 150px;
    min-width: 0;
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: 11.5px;
    color: var(--ds-text-secondary);
}
.parts li {
    min-height: 18px; /* with the gap 24 from one number to the next (WCAG 2.5.8) */
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
}
.name {
    min-width: 0;
    overflow-wrap: anywhere;
    line-height: 1.35;
}
.is-none {
    font-style: italic;
}
strong {
    font-weight: 600;
}
.share,
.hidden-parts {
    color: var(--ds-text-muted);
}
.is-tv svg {
    width: 220px;
    height: 220px;
}
.is-tv .parts {
    gap: 12px;
    font-size: 26px;
}
</style>
