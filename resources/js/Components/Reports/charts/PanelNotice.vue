<script setup lang="ts">
import { computed } from 'vue';
import { formatDay, say } from '../format';
import type { ChartCopy, Panel } from '../types';
import { dimensionName } from './words';

// B5-A15, FR-14, FS-05, T-07: what stands in place of numbers. Never a part of the data, never a broken chart, never a
// line at zero; always the reason and what can be done.
const props = defineProps<{
    panel: Panel;
    copy: ChartCopy;
    tv?: boolean;
    /** In the place of one card: the name of the number and the reason, without the long words. */
    card?: boolean;
}>();
defineEmits<{ retry: [] }>();

const state = computed(() => props.panel.state);
const locked = computed(() => ['restricted', 'no_scope', 'company_only'].includes(state.value));
const lines = computed(() => {
    const c = props.copy;
    const range = props.panel.range;
    switch (state.value) {
        case 'empty': {
            const from = range ? formatDay(range.from, c.locale) : '';
            const to = range ? formatDay(range.to, c.locale) : '';
            const text = range && range.from === range.to ? c.empty_day : c.empty_text;
            return { title: c.empty_title, text: range ? say(text, { from, to }) : '' };
        }
        case 'restricted':
            return { title: c.restricted, text: c.restricted_text };
        case 'no_scope':
            return { title: c.no_scope, text: c.no_scope_text };
        case 'company_only':
            return { title: c.company_only, text: c.company_only_text };
        case 'unavailable':
            return {
                title: say(c.unavailable, {
                    dimension:
                        dimensionName(props.panel.dimension, c) || (props.panel.dimension ?? ''),
                }),
                text: c.unavailable_text,
            };
        case 'needs_update':
            return { title: c.needs_update, text: '' };
        case 'error':
            return { title: c.error_title, text: c.error_text };
        default:
            return { title: '', text: '' };
    }
});
/** What the registry says took the place of an old number. It is offered, never put in (T-07). */
const replacements = computed(() =>
    (props.panel.faults ?? [])
        .filter((fault) => fault.code === 'metric_deprecated')
        .flatMap((fault) => fault.needs ?? []),
);
</script>

<template>
    <div
        class="notice"
        :class="[`is-${state}`, { 'is-locked': locked, 'is-tv': tv, 'is-card': card }]"
    >
        <svg
            v-if="locked"
            class="lock"
            viewBox="0 0 16 16"
            width="16"
            height="16"
            aria-hidden="true"
        >
            <path
                d="M4.75 7V5a3.25 3.25 0 0 1 6.5 0v2"
                fill="none"
                stroke="currentColor"
                stroke-width="1.5"
            />
            <rect x="3" y="7" width="10" height="7" rx="1.6" fill="currentColor" />
        </svg>
        <div class="words">
            <p v-if="card && panel.named?.length" class="name">{{ panel.named.join(', ') }}</p>
            <p class="title">
                <span v-if="state === 'error' || state === 'needs_update'" aria-hidden="true"
                    >▲ </span
                >{{ lines.title }}
            </p>
            <ul v-if="state === 'needs_update'" class="faults">
                <li v-for="(fault, at) in panel.faults ?? []" :key="at">{{ fault.text }}</li>
            </ul>
            <p v-if="replacements.length" class="text">
                {{ say(copy.replacement, { metric: replacements.join(', ') }) }}
            </p>
            <p v-if="lines.text && !(card && (locked || state === 'unavailable'))" class="text">
                {{ lines.text }}
            </p>
            <p v-if="state === 'needs_update'" class="text">{{ copy.needs_update_text }}</p>
            <template v-if="state === 'error'">
                <p class="keys">{{ (panel.keys ?? []).join(', ') }}</p>
                <button v-if="!tv" type="button" class="rc-button" @click="$emit('retry')">
                    {{ copy.retry }}
                </button>
            </template>
        </div>
    </div>
</template>

<style scoped>
.notice {
    display: flex;
    gap: 9px;
    font-size: 11.5px;
    line-height: 1.5;
    color: var(--ds-text-secondary);
}
.words {
    min-width: 0;
}
p,
ul {
    margin: 0;
}
.title {
    font-size: 12.5px;
    font-weight: 600;
    color: var(--ds-text-primary);
}
.text {
    margin-top: 3px;
}
.is-empty,
.is-unavailable {
    justify-content: center;
    padding: 18px 12px;
    text-align: center;
}
.is-empty .words,
.is-unavailable .words {
    max-width: 400px;
}
.is-card.is-unavailable {
    justify-content: start;
    padding: 0;
    text-align: start;
}
.name {
    margin-bottom: 4px;
    font-size: 11px;
    line-height: 1.35;
    color: var(--ds-text-muted);
}
.is-locked:not(.is-card) {
    padding: 11px 12px;
    border: 1px dashed var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-soft);
}
.lock {
    flex: none;
    margin-top: 1px;
    color: var(--ds-text-muted);
}
.is-needs_update {
    padding: 11px 12px;
    border: 1px solid var(--ds-warn-border);
    border-radius: 8px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.is-needs_update .title,
.is-error .title {
    color: inherit;
}
.faults {
    margin-top: 3px;
    padding-inline-start: 16px;
    list-style: disc;
}
.is-error {
    padding: 11px 12px;
    border: 1px solid var(--ds-danger-surface-border);
    border-radius: 8px;
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.is-error .rc-button {
    margin-top: 6px;
    background: var(--ds-panel-bg);
    border-color: var(--ds-danger-border);
    color: var(--ds-danger-text);
}
.keys {
    margin-top: 2px;
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10.5px;
    overflow-wrap: anywhere;
}
.is-tv {
    font-size: 26px;
}
.is-tv .title {
    font-size: 30px;
}
</style>
