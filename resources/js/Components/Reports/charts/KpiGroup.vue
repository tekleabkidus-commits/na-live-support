<script setup lang="ts">
import { computed } from 'vue';
import type { ChartCopy, Drill, Head, Panel } from '../types';
import KpiCard from './KpiCard.vue';
import { nameOf, trend } from './words';

// BR-05, B5-G06: a number that may mislead alone stands with its companions in one frame. The group takes the whole panel
// and nothing else, so no page can show a part of it; without all companions it shows nothing but the reason.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    compact?: boolean;
    tv?: boolean;
    drill?: boolean;
}>();
defineEmits<{ drill: [payload: Drill]; clock: [payload: { key: string }] }>();

const heads = computed(() => props.panel.metrics ?? []);
const together = computed(() => {
    const leader = heads.value.find((head) => head.formula.companions.length > 0);
    const keys = leader ? [leader.key, ...leader.formula.companions.map((one) => one.key)] : [];
    return keys.length > 1
        ? { keys, whole: keys.every((key) => heads.value.some((head) => head.key === key)) }
        : null;
});
const members = computed<Head[]>(() =>
    together.value
        ? heads.value.filter((head) => together.value?.keys.includes(head.key))
        : heads.value,
);
/** A further number of the same kind is written beside the member it compares with: "4.3, against 4.7 · people". */
const besides = computed(() => {
    const out = new Map<string, Head>();
    if (!together.value) return out;
    for (const head of heads.value) {
        if (together.value.keys.includes(head.key)) continue;
        const partner = members.value.find((one) => one.unit === head.unit && !out.has(one.key));
        if (partner) out.set(partner.key, head);
    }
    return out;
});
const missing = (head: Head): string =>
    head.unit === 'score' ? (props.copy.triad_no_ratings ?? '') : (props.copy.triad_no_data ?? '');
const said = computed(() =>
    members.value
        .filter((head) => head.delta && head.total?.value !== null)
        .map((head) => trend(head, members.value, props.copy))
        .join(' '),
);
</script>

<template>
    <div v-if="together" class="group" :class="{ 'is-tv': tv }">
        <div class="heading">
            <strong>{{ panel.title ?? copy.triad_title }}</strong>
            <span>{{ copy.triad_note }}</span>
        </div>
        <template v-if="together.whole">
            <div class="cards">
                <KpiCard
                    v-for="head in members"
                    :key="head.key"
                    class="card"
                    :head="head"
                    :label="nameOf(head, members)"
                    :beside="besides.get(head.key)"
                    :missing="missing(head)"
                    :copy="copy"
                    :compact="compact"
                    :tv="tv"
                    :drill="drill"
                    @drill="$emit('drill', $event)"
                    @clock="$emit('clock', $event)"
                />
            </div>
            <p v-if="said && !tv && !compact" class="said">{{ said }}</p>
        </template>
        <p v-else class="said">{{ copy.needs_update }}</p>
    </div>
    <div v-else class="cards is-loose">
        <KpiCard
            v-for="head in heads"
            :key="head.key"
            class="card"
            :head="head"
            :label="nameOf(head, heads)"
            :live="panel.state === 'live'"
            :copy="copy"
            :compact="compact"
            :tv="tv"
            :drill="drill"
            @drill="$emit('drill', $event)"
            @clock="$emit('clock', $event)"
        />
    </div>
</template>

<style scoped>
.group {
    padding: 13px;
    border: 2px solid var(--ds-text-ink);
    border-radius: 9px;
    background: var(--ds-panel-bg);
}
.heading {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 1px 8px;
    margin-bottom: 9px;
    font-size: 11px;
    color: var(--ds-text-muted);
}
.heading strong {
    font-size: 12.5px;
    font-weight: 600;
    color: var(--ds-text-primary);
}
.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 170px), 1fr));
    gap: 10px;
}
.is-loose {
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 130px), 1fr));
}
.card {
    padding: 11px 12px;
    border: 1px solid var(--ds-border);
    border-radius: 8px;
}
.said {
    margin: 9px 0 0;
    font-size: 11.5px;
    line-height: 1.55;
    color: var(--ds-text-secondary);
}
.is-tv .card {
    padding: 20px 24px;
}
.is-tv.group {
    padding: 20px 24px;
}
.is-tv .heading {
    font-size: 24px;
}
.is-tv .heading strong {
    font-size: 30px;
}
</style>
