<script setup lang="ts">
// The staff app, small, in the look that is being edited (B7-S12 §A, B7-S18 R04). It draws every kind
// of color once: what the company changes, and beside it the marks that carry a meaning and stay.
import { text, type Texts } from '../Settings/screens';
import BrandMark from './BrandMark.vue';
import type { Facts } from './types';

const props = defineProps<{ look: Facts; copy: Texts; small?: boolean }>();
const m = (key: string): string => text(props.copy, 'mock.' + key);
</script>

<template>
    <div class="mk" :class="{ small }" aria-hidden="true">
        <div class="mk-top"><BrandMark :look="look" :height="18" still /></div>
        <div class="mk-body">
            <div class="mk-rail">
                <b>{{ m('inbox') }}</b
                ><span class="on">{{ m('mine') }}</span
                ><span>{{ m('open') }}</span>
            </div>
            <div class="mk-chat">
                <p class="mk-h">
                    <b>{{ m('ticket') }}</b>
                    <span class="mk-pill">● {{ m('state_open') }}</span>
                    <span class="mk-late">▲ {{ m('late') }}</span>
                </p>
                <p class="mk-in">{{ m('said') }}</p>
                <p class="mk-out">{{ m('answer') }}</p>
                <p v-if="!small" class="mk-ai">✦ {{ m('ai') }}</p>
                <p v-if="!small" class="mk-note">🔒 {{ m('note') }}</p>
                <span class="mk-send">{{ m('send') }}</span>
            </div>
        </div>
    </div>
</template>

<style>
.mk {
    border: 1px solid var(--ds-border);
    border-radius: 9px;
    overflow: hidden;
    background: var(--ds-page-bg);
    color: var(--ds-text-primary);
    font-size: 11.5px;
    line-height: 1.5;
    pointer-events: none;
}
.mk-top {
    padding: 7px 10px;
    background: var(--ds-panel-bg);
    border-block-end: 1px solid var(--ds-border);
    border-block-start: 3px solid var(--ds-brand-accent);
}
.mk-top .bm-t {
    font-size: 12px;
}
.mk-body {
    display: grid;
    grid-template-columns: 34% 1fr;
}
.mk-rail {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 9px 7px;
    border-inline-end: 1px solid var(--ds-border);
}
.mk-rail > * {
    padding: 3px 6px;
    overflow-wrap: anywhere;
}
.mk-rail .on {
    border-radius: 5px;
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
}
.mk-chat {
    padding: 9px;
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: flex-start;
}
.mk p {
    margin: 0;
}
.mk-h {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    align-items: center;
}
.mk-pill,
.mk-late {
    padding: 0 6px;
    border-radius: 99px;
    font-size: 10px;
    font-weight: 600;
    background: var(--ds-status-open-bg);
    color: var(--ds-status-open-fg);
}
.mk-late {
    background: var(--ds-sla-breach-bg);
    color: var(--ds-sla-breach-fg);
}
.mk-in,
.mk-out {
    max-width: 88%;
    padding: 6px 9px;
    border-radius: 9px;
    background: var(--ds-panel-bg);
    border: 1px solid var(--ds-border);
}
.mk-out {
    align-self: flex-end;
    background: var(--ds-accent);
    border-color: var(--ds-accent);
    color: var(--ds-accent-contrast);
}
.mk-ai {
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--ds-ai-bg, #f1edfe);
    color: var(--ds-ai-fg, #5b3fd6);
}
.mk-note {
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--ds-note-bg, #fbf3d6);
    color: var(--ds-note-fg, #7e650f);
}
.mk-send {
    align-self: flex-end;
    padding: 4px 11px;
    border-radius: 7px;
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-weight: 600;
}
.mk.small {
    font-size: 9.5px;
}
</style>
