<script setup lang="ts">
// Doc 15 §8 (B5-S04): the door to the report families, and the one screen that says how much to trust the numbers behind
// it right now. Historical figures only: nothing here moves while you watch (BR-03).
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import VerifiedBadge from '../../Components/Reports/shell/VerifiedBadge.vue';
import FamilyCard from '../../Components/Reports/home/FamilyCard.vue';
import FeedPanel from '../../Components/Reports/home/FeedPanel.vue';
import { zoneName } from '../../Components/Reports/format';
import type { ChartCopy, Panel } from '../../Components/Reports/types';
import { knock, wasStopped } from '../../Components/Reports/shell/doors';
import type { Health } from '../../Components/Reports/shell/health';
import { sayer, type Copy } from '../../Components/Reports/shell/words';

const props = defineProps<{
    copy: Copy;
    charts: ChartCopy;
    can: Record<string, boolean>;
    timezone: string;
    health: Health;
    families: string[];
    kept: { pinned: string[]; recent: string[] };
}>();

const say = sayer(props.copy);
const zone = zoneName(props.timezone);
const health = ref(props.health);
/** B5-E01 draws the eight families; the platform's own page is in the menu. */
const eight = props.families.filter((family) => family !== 'platform');
const cards = ref<Record<string, Panel | undefined>>({});
const failed = ref<Record<string, boolean>>({});

let stop: AbortController | null = null;

/** All cards with one question; a single one again after it failed. */
async function load(only?: string): Promise<void> {
    stop ??= new AbortController();
    const wanted = only === undefined ? eight : [only];
    for (const family of wanted) {
        cards.value[family] = undefined;
        failed.value[family] = false;
    }
    try {
        const answer = await knock<{ cards: Record<string, Panel | undefined>; health: Health }>(
            '/reports/data/cards' + (only === undefined ? '' : '?family=' + only),
            { signal: stop.signal },
        );
        health.value = answer.health;
        for (const family of wanted) {
            cards.value[family] = answer.cards[family];
            failed.value[family] = answer.cards[family] === undefined;
        }
    } catch (error) {
        if (wasStopped(error)) return;
        for (const family of wanted) failed.value[family] = true;
    }
}
onMounted(() => load());
onBeforeUnmount(() => stop?.abort());

/** E06: nothing in this week and nothing in the week before, in any family this person may see. */
const noHistory = computed(() => {
    const all = eight.map((family) => cards.value[family]);
    return (
        all.some((panel) => panel?.state === 'empty') &&
        all.every(
            (panel) =>
                panel !== undefined &&
                panel.state !== 'ok' &&
                panel.state !== 'error' &&
                (panel.metrics ?? []).every((one) => (one.before?.n ?? 0) === 0),
        )
    );
});
const name = (family: string): string => say(`family.${family}.title`);
</script>

<template>
    <ReportShell :copy="copy" active="home" :title="say('home.title')">
        <template #sub>
            <span class="rp-wide-only">{{ say('home.sub', { zone }) }}</span>
            <span class="rp-narrow-only">{{ say('home.sub_short', { zone }) }}</span>
        </template>
        <template #actions>
            <VerifiedBadge :health="health" :copy="copy" :timezone="timezone" wide />
            <a v-if="can['reports.schedule']" href="/reports/schedules" class="rp-btn">
                <span class="rp-act-g" aria-hidden="true">⧖</span>
                <span class="rp-act-t">{{ say('nav.schedules') }}</span>
            </a>
        </template>

        <section :aria-label="say('home.cards')" class="rp-fams" data-testid="family-cards">
            <FamilyCard
                v-for="family in eight"
                :key="family"
                :family="family"
                :panel="cards[family] ?? null"
                :failed="failed[family] ?? false"
                :provisional="health.state === 'drift' && health.families.includes(family)"
                :charts="charts"
                :say="say"
                @retry="load(family)"
            />
        </section>
        <div v-if="noHistory" class="rp-card rp-none" data-testid="no-history">
            <b>{{ say('home.empty') }}</b>
            <p>{{ say('home.empty_text') }}</p>
        </div>
        <div class="rp-two">
            <FeedPanel :say="say" />
            <div class="rp-keeps">
                <section
                    v-for="part in ['pinned', 'recent'] as const"
                    :key="part"
                    class="rp-card rp-kept"
                    :data-testid="'reports-' + part"
                >
                    <h2>{{ say('home.' + part) }}</h2>
                    <ul v-if="kept[part].length > 0">
                        <li v-for="family in kept[part]" :key="family">
                            <a :href="'/reports/' + family">{{ name(family) }}</a>
                        </li>
                    </ul>
                    <p v-else class="rp-hint">{{ say(`home.${part}_none`) }}</p>
                </section>
            </div>
        </div>
    </ReportShell>
</template>

<style>
.rp-fams {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 13px;
}
.rp-two {
    display: grid;
    grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
    gap: 14px;
}
.rp-keeps {
    display: grid;
    align-content: start;
    gap: 14px;
}
.rp-kept ul {
    margin: 0;
    padding: 0;
    list-style: none;
}
.rp-kept li + li {
    border-block-start: 1px solid var(--ds-border-soft);
}
.rp-kept a {
    display: flex;
    align-items: center;
    min-height: 34px;
    padding: 6px 13px;
    color: var(--ds-text-primary);
    text-decoration: none;
}
.rp-kept a:hover {
    background: var(--ds-row-hover);
}
.rp-kept .rp-hint {
    margin: 0;
    padding: 11px 13px;
}
.rp-none {
    padding: 22px;
    text-align: center;
}
.rp-none b {
    font-size: 13.5px;
}
.rp-none p {
    max-width: 460px;
    margin: 4px auto 0;
    color: var(--ds-text-muted);
}
@media (max-width: 1100px) {
    .rp-fams {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .rp-two {
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 639px) {
    .rp-fams {
        gap: 10px;
    }
    .rp-kept a {
        min-height: 44px;
    }
}
</style>
