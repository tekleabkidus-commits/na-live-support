<script setup lang="ts">
// B5-B01: one of the six tiles. Dimmed with its age when it is old (B15), a card of its own when it failed (B17).
import { computed } from 'vue';
import FormulaButton from '../FormulaButton.vue';
import LiveMark from '../LiveMark.vue';
import type { ChartCopy, Formula } from '../types';
import type { Tile, TileKey } from './types';
import { useWords } from './words';

const props = defineProps<{
    name: TileKey;
    tile: Tile | null;
    stale: boolean;
    age: number;
    polling: boolean;
    oneDepartment: boolean;
    formula?: Formula;
    charts: ChartCopy;
}>();
defineEmits<{ retry: [] }>();
const { say, time } = useWords();

const value = computed(() => {
    const v = props.tile?.value;
    if (v === null || v === undefined) return '—';
    return props.name === 'oldest_wait' ? time(v) : v.toLocaleString('en');
});
const tone = computed(() => {
    const t = props.tile;
    if (t?.state !== 'ok') return '';
    if (props.name === 'oldest_wait' && t.past_cap) return 'warn';
    if (props.name === 'breaches_today' && (t.value ?? 0) > 0) return 'bad';
    return '';
});
const change = computed(() => (props.tile?.value ?? 0) - (props.tile?.yesterday ?? 0));
const riskiest = computed(() =>
    Object.keys(props.tile?.stages ?? {})
        .map((stage) => say(`stage.${stage}`))
        .join(', '),
);
const people = computed(() => {
    const t = props.tile;
    const parts = [];
    if (t?.away) parts.push(say('tile.away', { count: t.away }));
    if (t?.lost) parts.push(say('tile.lost', { count: t.lost }));
    return parts.join(' · ') || say('tile.all_there');
});
</script>

<template>
    <div
        v-if="tile === null"
        class="lf-tile"
        :data-testid="`tile-${name}`"
        data-state="loading"
        aria-hidden="true"
    >
        <span class="lf-bone" style="width: 60%"></span>
        <span class="lf-bone tall" style="width: 45%"></span>
    </div>
    <div
        v-else-if="tile.state === 'error'"
        class="lf-tile failed"
        :data-testid="`tile-${name}`"
        data-state="error"
    >
        <span class="lf-tile-failed"
            ><span aria-hidden="true">▲</span> {{ say('tile.failed') }}</span
        >
        <span class="lf-tile-key">{{ tile.key }}</span>
        <button type="button" class="lf-btn small" @click="$emit('retry')">
            {{ say('retry') }}
        </button>
    </div>
    <div
        v-else
        class="lf-tile"
        :class="[tone, { stale }]"
        :data-testid="`tile-${name}`"
        data-state="ok"
    >
        <div class="lf-tile-top">
            <span class="lf-tile-name">{{ say(`tile.${name}`) }}</span>
            <FormulaButton v-if="formula" :formula="formula" :copy="charts" />
            <span v-if="stale" class="lf-old">
                <span aria-hidden="true">◌ {{ say('old', { seconds: age }) }}</span>
                <span class="sr-only">{{ say('old_words', { seconds: age }) }}</span>
            </span>
            <LiveMark
                v-else
                bare
                :label="say(polling ? 'mark.polling' : 'mark.live')"
                :state="polling ? 'polling' : 'live'"
            />
        </div>
        <p class="lf-tile-value">
            <span data-testid="tile-value">{{ value }}</span>
            <span v-if="name === 'agents_online'" class="lf-tile-of"> / {{ tile.of }}</span>
            <span v-if="name === 'sla_at_risk' && (tile.value ?? 0) > 0" class="lf-chip warn">
                <span aria-hidden="true">◷</span> {{ say('tile.warned') }}
            </span>
            <span
                v-if="name === 'breaches_today' && change !== 0"
                class="lf-chip"
                :class="change > 0 ? 'bad' : 'good'"
            >
                <span aria-hidden="true">{{ change > 0 ? `▲ +${change}` : `▼ −${-change}` }}</span>
                <span class="sr-only">{{
                    say(change > 0 ? 'tile.more_than' : 'tile.less_than', {
                        count: Math.abs(change),
                    })
                }}</span>
            </span>
        </p>
        <p class="lf-tile-sub">
            <template v-if="name === 'waiting'">{{
                say(oneDepartment ? 'tile.waiting_sub_one' : 'tile.waiting_sub')
            }}</template>
            <template v-else-if="name === 'oldest_wait'">
                <template v-if="tile.value === null">{{ say('tile.nobody_waits') }}</template>
                <template v-else-if="tile.past_cap"
                    ><span aria-hidden="true">◷ </span
                    >{{ say('tile.cap', { minutes: tile.cap_minutes ?? 0 }) }}</template
                >
                <template v-else>{{
                    say('tile.cap_ok', { minutes: tile.cap_minutes ?? 0 })
                }}</template>
            </template>
            <template v-else-if="name === 'active_chats'">{{ say('tile.active_sub') }}</template>
            <template v-else-if="name === 'agents_online'">{{ people }}</template>
            <template v-else-if="name === 'sla_at_risk'">{{
                riskiest || say('tile.no_risk')
            }}</template>
            <template v-else>{{ say('tile.yesterday', { count: tile.yesterday ?? 0 }) }}</template>
        </p>
    </div>
</template>
