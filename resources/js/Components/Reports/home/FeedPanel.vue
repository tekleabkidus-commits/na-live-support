<script setup lang="ts">
// FR-09, E02: what the assistant wrote about yesterday, and the unusual changes it found. Each one opens the report at the
// range that shows the same thing. When this panel fails, it fails alone (FS-05).
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { formatDay, formatNumber } from '../format';
import { askQuery, readAsk, type Compare } from '../shell/ask';
import { knock, wasStopped } from '../shell/doors';
import type { Say } from '../shell/words';

interface Anomaly {
    at_us: number;
    kind: string;
    intent: string | null;
    /** The topic in the reader's language, as the charts name it. */
    topic: string | null;
    delta_pct: number | null;
    current: number;
    baseline: number;
    report: string;
    query: {
        preset: string;
        from: string;
        to: string;
        compare: Compare;
        filters?: Record<string, string[]>;
    };
}
interface Feed {
    digest: { day: string; bullets: string[]; source: string; left_out: boolean } | null;
    anomalies: Anomaly[];
}

const props = defineProps<{ say: Say }>();

const feed = ref<Feed | null>(null);
const failed = ref(false);
let stop: AbortController | null = null;

async function load(): Promise<void> {
    stop?.abort();
    stop = new AbortController();
    feed.value = null;
    failed.value = false;
    try {
        feed.value = await knock<Feed>('/reports/data/feed', { signal: stop.signal });
    } catch (error) {
        if (!wasStopped(error)) failed.value = true;
    }
}
onMounted(load);
onBeforeUnmount(() => stop?.abort());

const anomalies = computed(() =>
    (feed.value?.anomalies ?? []).map((one) => {
        const fill = {
            intent: one.topic ?? '',
            pct: Math.abs(one.delta_pct ?? 0),
            current: formatNumber(one.current, undefined, 1),
            baseline: formatNumber(one.baseline, undefined, 1),
        };
        const words =
            one.kind === 'volume'
                ? 'home.anomaly_volume'
                : one.kind === 'intent'
                  ? one.delta_pct === null
                      ? 'home.anomaly_new'
                      : 'home.anomaly_intent'
                  : 'home.anomaly_sentiment';
        return {
            key: `${one.at_us}|${one.kind}|${one.intent}`,
            // twice the usual, or something never seen, is the louder kind
            loud: one.delta_pct === null || one.delta_pct >= 100,
            text: props.say(words, fill),
            href: `/reports/${one.report}?${askQuery(readAsk(one.query))}`,
            link: props.say('home.anomaly_link', {
                report: props.say(`family.${one.report}.title`),
                day: formatDay(one.query.from),
            }),
        };
    }),
);
</script>

<template>
    <section class="rp-card rp-feed" :aria-label="say('home.digest')" data-testid="reports-feed">
        <div v-if="failed" class="rp-feed-e" role="alert" data-testid="feed-failed">
            <b><span aria-hidden="true">▲</span> {{ say('home.feed_failed') }}</b>
            <p>{{ say('home.feed_failed_text') }}</p>
            <button type="button" class="rp-btn" data-testid="feed-retry" @click="load">
                {{ say('home.retry') }}
            </button>
        </div>
        <template v-else>
            <h2>
                {{ say('home.digest') }}
                <span class="rp-ai"
                    ><span aria-hidden="true">✦</span> {{ say('home.digest_ai') }}</span
                >
                <time v-if="feed?.digest" :datetime="feed.digest.day">{{
                    say('home.digest_for', { day: formatDay(feed.digest.day) })
                }}</time>
            </h2>
            <div v-if="feed === null" class="rp-feed-b" aria-hidden="true">
                <i class="rp-bone"></i><i class="rp-bone"></i><i class="rp-bone line"></i>
            </div>
            <div v-else class="rp-feed-b">
                <ul v-if="feed.digest && feed.digest.bullets.length > 0" class="rp-digest">
                    <li v-for="(line, index) in feed.digest.bullets" :key="index">{{ line }}</li>
                </ul>
                <p v-else class="rp-hint">{{ say('home.digest_none') }}</p>
                <p v-if="feed.digest?.left_out" class="rp-hint">
                    {{ say('home.digest_left_out') }}
                </p>
                <ul v-if="anomalies.length > 0" class="rp-anoms">
                    <li v-for="one in anomalies" :key="one.key" data-testid="feed-anomaly">
                        <a :href="one.href">
                            <span class="rp-anom" :class="{ loud: one.loud }"
                                ><span aria-hidden="true">{{ one.loud ? '▲' : '◷' }}</span>
                                {{ say('home.anomaly') }}</span
                            >
                            <span class="rp-anom-t">{{ one.text }}</span>
                            <b>{{ one.link }} <span aria-hidden="true">→</span></b>
                        </a>
                    </li>
                </ul>
                <p class="rp-hint">
                    {{ say(anomalies.length ? 'home.anomaly_note' : 'home.anomaly_none') }}
                </p>
            </div>
        </template>
    </section>
</template>

<style>
.rp-feed h2,
.rp-kept h2 {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0;
    padding: 11px 13px;
    border-block-end: 1px solid var(--ds-border-soft);
    font-size: 13px;
    font-weight: 600;
}
.rp-feed h2 time {
    margin-inline-start: auto;
    color: var(--ds-text-muted);
    font-size: 11.5px;
    font-weight: 400;
}
.rp-feed-b {
    padding: 11px 13px 14px;
}
.rp-feed-b .rp-bone {
    margin-block: 8px;
}
.rp-digest {
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: 12.5px;
    line-height: 1.6;
}
.rp-anoms {
    display: grid;
    gap: 7px;
    margin: 10px 0 0;
    padding: 0;
    list-style: none;
}
.rp-anoms a {
    display: flex;
    align-items: center;
    gap: 9px;
    min-height: 36px;
    padding: 6px 10px;
    border-radius: 7px;
    background: var(--ds-panel-soft);
    color: var(--ds-text-primary);
    text-decoration: none;
}
.rp-anoms a:hover {
    background: var(--ds-row-hover);
}
.rp-anoms b {
    margin-inline-start: auto;
    flex: none;
    font-size: 11.5px;
    font-weight: 600;
}
.rp-anom {
    flex: none;
    padding: 1px 8px;
    border-radius: 999px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
    font-size: 11px;
    font-weight: 600;
}
.rp-anom.loud {
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.rp-feed-e {
    height: 100%;
    padding: 13px 14px;
    border-radius: 9px;
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.rp-feed-e p {
    margin: 2px 0 10px;
}
@media (max-width: 639px) {
    .rp-anoms {
        margin-inline: -13px;
        gap: 0;
    }
    .rp-anoms a {
        flex-wrap: wrap;
        min-height: 52px;
        padding: 9px 13px;
        border-block-start: 1px solid var(--ds-border-soft);
        border-radius: 0;
        background: none;
    }
    .rp-anom-t {
        flex: 1 1 200px;
    }
    .rp-anoms b {
        flex-basis: 100%;
    }
}
</style>
