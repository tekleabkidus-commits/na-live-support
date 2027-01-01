<script setup lang="ts">
import { formatInstant } from '../format';
import type { ChartCopy, FeedEntry } from '../types';

// B5-A06: the activity feed as a widget. Whoever holds the live door fills in the entries; this only lists them, in the
// table conventions of the system: time, sign, one sentence.
defineProps<{ entries: FeedEntry[]; copy: ChartCopy; timezone: string; tv?: boolean }>();
const GLYPHS = { good: '✓', warning: '◷', bad: '▲', neutral: '·' } as const;
</script>

<template>
    <p v-if="!entries.length" class="none" :class="{ 'is-tv': tv }">{{ copy.feed_empty }}</p>
    <ol v-else class="feed" :class="{ 'is-tv': tv }">
        <li v-for="entry in entries" :key="entry.id">
            <time :datetime="entry.at" class="rc-num">{{
                formatInstant(entry.at, 'hour', timezone, copy.locale).split(', ').pop()
            }}</time>
            <div>
                <span class="sign" :class="`is-${entry.tone}`"
                    ><span class="glyph" aria-hidden="true">{{ GLYPHS[entry.tone] }}</span
                    >{{ entry.title }}</span
                >
                <p>{{ entry.text }}</p>
                <a v-if="entry.href && entry.action" :href="entry.href">{{ entry.action }}</a>
            </div>
        </li>
    </ol>
</template>

<style scoped>
.feed {
    margin: 0;
    padding: 0;
    list-style: none;
}
.feed li {
    display: flex;
    gap: 10px;
    padding: 9px 0;
    border-top: 1px solid var(--ds-border-soft);
}
.feed li:first-child {
    border-top: 0;
    padding-top: 0;
}
time {
    flex: none;
    font-size: 10.5px;
    line-height: 1.9;
    color: var(--ds-text-muted);
}
.sign {
    display: inline-block;
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 600;
    background: var(--ds-status-closed-bg);
    color: var(--ds-status-closed-fg);
}
.is-good {
    background: var(--ds-success-bg);
    color: var(--ds-success-text);
}
.is-warning {
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.is-bad {
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.glyph {
    margin-inline-end: 3px;
}
p {
    margin: 3px 0 0;
    font-size: 11.5px;
    line-height: 1.5;
    color: var(--ds-text-secondary);
}
a {
    font-size: 11px;
    font-weight: 600;
    color: var(--ds-text-primary);
}
.none {
    margin: 0;
    color: var(--ds-text-muted);
}
.none.is-tv {
    font-size: 28px;
}
.is-tv li {
    gap: 20px;
    padding: 14px 0;
}
.is-tv p {
    font-size: 28px;
    line-height: 1.35;
}
.is-tv .sign {
    padding: 3px 16px;
}
.is-tv .glyph {
    margin-inline-end: 8px;
}
.is-tv .sign,
.is-tv time {
    font-size: 24px;
}
</style>
