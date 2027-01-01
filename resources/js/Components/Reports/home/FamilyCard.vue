<script setup lang="ts">
// E01: the door to one family — its leading number, how it moved against the 7 days before, and its line. The card is
// there before its number, at the same size, so nothing jumps. A family whose last check found differences carries the
// amber on its own card too (E05), so the warning survives being scrolled past.
import { computed } from 'vue';
import DeltaChip from '../DeltaChip.vue';
import SparkLine from '../charts/SparkLine.vue';
import { formatValue } from '../format';
import type { ChartCopy, Panel } from '../types';
import type { Say } from '../shell/words';

const props = defineProps<{
    family: string;
    panel: Panel | null;
    failed: boolean;
    provisional: boolean;
    charts: ChartCopy;
    say: Say;
}>();
defineEmits<{ retry: [] }>();

const head = computed(() => props.panel?.metrics?.[0] ?? null);
const value = computed(() =>
    head.value?.total
        ? formatValue(head.value.total.value, head.value.unit, { currency: head.value.currency })
        : '',
);
/** BR-05: the AI's resolution rate never stands alone, not even on its card. */
const beside = computed(() =>
    (props.panel?.metrics ?? []).slice(1).map((one) => ({
        key: one.key,
        text: `${one.label} ${formatValue(one.total?.value, one.unit, { currency: one.currency })}`,
    })),
);
const trouble = computed(() => {
    if (props.failed || props.panel?.state === 'error') return 'home.card_failed';
    switch (props.panel?.state) {
        case 'restricted':
            return 'home.card_restricted';
        case 'company_only':
        case 'no_scope':
            return 'home.card_scope';
        case 'empty':
            return 'home.card_none';
        case 'ok':
        case undefined:
            return '';
        default:
            return 'home.card_failed';
    }
});
const broken = computed(() => trouble.value === 'home.card_failed');
</script>

<template>
    <article
        class="rp-card rp-fam"
        :class="{ provisional, 'is-triad': family === 'ai' }"
        :data-testid="'card-' + family"
        :aria-busy="panel === null && !failed"
    >
        <h2>
            <a :href="'/reports/' + family">{{ say(`family.${family}.name`) }}</a>
            <span v-if="family === 'ai'" class="rp-ai" aria-hidden="true">✦</span>
        </h2>
        <span v-if="provisional" class="rp-fam-warn"
            ><span aria-hidden="true">◷</span> {{ say('home.withheld') }}</span
        >
        <DeltaChip v-else-if="trouble === ''" :delta="head?.delta" :copy="charts" />
        <template v-if="trouble">
            <p class="rp-fam-t">{{ say(trouble) }}</p>
            <button v-if="broken" type="button" class="rp-btn" @click="$emit('retry')">
                {{ say('home.retry') }}
            </button>
        </template>
        <template v-else-if="head">
            <strong>{{ value }}</strong>
            <p class="rp-fam-c">
                {{ say(`family.${family}.caption`)
                }}<template v-if="provisional"> · {{ say('home.provisional') }}</template>
            </p>
            <p v-if="beside.length > 0" class="rp-fam-c" data-testid="card-triad">
                <span v-for="one in beside" :key="one.key">{{ one.text }}</span>
            </p>
            <SparkLine
                :values="(head.spark ?? []).map((one) => one.value)"
                :width="180"
                :height="22"
                wide
            />
        </template>
        <template v-else>
            <i class="rp-bone big" aria-hidden="true"></i>
            <i class="rp-bone small" aria-hidden="true"></i>
            <i class="rp-bone wide" aria-hidden="true"></i>
        </template>
    </article>
</template>

<style>
.rp-fam {
    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    /* The lines of one row of cards stand on one height, also beside the taller card of the AI. */
    grid-template-rows: auto auto auto 1fr;
    gap: 2px 8px;
    min-height: 128px;
    padding: 13px 14px 14px;
}
/* the companions of the AI's rate take a line or two more, also while they are on their way */
.rp-fam.is-triad {
    min-height: 164px;
}
.rp-fam > .spark {
    align-self: end;
}
.rp-fam > .delta-chip {
    align-self: start;
}
.rp-fam:hover {
    border-color: var(--ds-border-strong);
}
.rp-fam h2 {
    display: flex;
    align-items: center;
    gap: 7px;
    margin: 0;
    font-size: 13.5px;
    font-weight: 600;
}
.rp-fam h2 a {
    color: inherit;
    text-decoration: none;
}
/* the whole card is the link; the retry button stands above it */
.rp-fam h2 a::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: 10px;
}
.rp-fam h2 a:focus-visible {
    outline: none;
}
.rp-fam h2 a:focus-visible::after {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}
.rp-fam > strong,
.rp-fam > p,
.rp-fam > svg,
.rp-fam > .rp-bone,
.rp-fam > .rp-btn {
    grid-column: 1 / -1;
}
.rp-fam > .rp-btn {
    position: relative;
    justify-self: start;
    margin-top: 6px;
}
.rp-fam > strong {
    font-size: 22px;
    font-weight: 600;
    line-height: 1.25;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.01em;
}
.rp-fam-c,
.rp-fam-t {
    margin: 0;
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.rp-fam-c span + span::before {
    content: ' · ';
}
.rp-fam > svg {
    margin-top: 8px;
}
.rp-fam.provisional {
    border-color: var(--ds-warn-border);
}
.rp-fam.provisional > strong,
.rp-fam.provisional .rp-fam-c {
    color: var(--ds-warn-text);
}
.rp-fam-warn {
    align-self: start;
    padding: 1px 8px;
    border-radius: 999px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
    font-size: 11px;
    font-weight: 600;
}
.rp-ai {
    padding: 0 6px;
    border-inline-start: 3px solid var(--ds-ai-edge);
    border-radius: 4px;
    background: var(--ds-ai-bg);
    color: var(--ds-ai-fg);
    font-size: 10.5px;
    font-weight: 600;
    line-height: 16px;
}
.rp-fam .rp-bone.big {
    width: 45%;
    height: 22px;
    margin-top: 5px;
}
.rp-fam .rp-bone.small {
    width: 65%;
    height: 10px;
    margin-top: 5px;
}
.rp-fam .rp-bone.wide {
    height: 22px;
    margin-top: 10px;
}
@media (max-width: 639px) {
    .rp-fam {
        padding: 11px 12px;
    }
    .rp-fam > strong {
        font-size: 19px;
    }
    .rp-fam-warn {
        font-size: 0;
    }
    .rp-fam-warn span {
        font-size: 11px;
    }
}
</style>
