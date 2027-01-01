<script setup lang="ts">
// The frame of Doc 17's pages: the Backoffice, their tabs, the alarm when a day does not match
// its seal (section 8), and the one style sheet they share (au-*, tokens only).
import { computed } from 'vue';
import BackofficeShell from '../Backoffice/BackofficeShell.vue';
import { copy, type Break, type Copy } from './audit';
import { day } from './auditTime';
import './timeline.css';

export type Tab = { key: string; href: string; label: string };

const props = withDefaults(
    defineProps<{
        t: Copy;
        section?: 'audit' | 'privacy';
        tabs: Tab[];
        active: string;
        title: string;
        sub: string;
        breaks?: Break[];
    }>(),
    { section: 'audit', breaks: () => [] },
);
const s = copy(props.t, 'shell');
const nav = computed(() => props.t.shell as Record<string, string>);
</script>

<template>
    <BackofficeShell :t="nav" :active="section" :title="s('title')" width="full">
        <template #sub>{{ s('subtitle') }}</template>
        <template v-if="breaks.length" #banner>
            <div class="bo-banner danger" role="alert" data-testid="audit-mismatch">
                <div>
                    <b>{{
                        breaks.length === 1
                            ? s('break_title', { day: day(breaks[0]!.day) })
                            : s('break_more', { count: breaks.length, day: day(breaks[0]!.day) })
                    }}</b>
                    <p>{{ s('break_body') }}</p>
                    <a href="/admin/audit/integrity">{{ s('break_link') }}</a>
                </div>
            </div>
        </template>
        <nav class="au-tabs" :aria-label="s('sections')">
            <a
                v-for="tab in tabs"
                :key="tab.key"
                :href="tab.href"
                :aria-current="tab.key === active ? 'page' : undefined"
                :data-testid="'tab-' + tab.key"
                >{{ tab.label }}</a
            >
        </nav>
        <p class="bo-readnote au-small-screen">{{ s('small_screen') }}</p>
        <div class="au-page">
            <header class="au-head">
                <div>
                    <h3>{{ title }}</h3>
                    <p class="au-muted">{{ sub }}</p>
                </div>
                <div class="au-row"><slot name="actions" /></div>
            </header>
            <slot />
        </div>
    </BackofficeShell>
</template>

<style>
.au-page {
    padding: 14px 18px 32px;
    display: grid;
    grid-template-columns: minmax(0, 1fr); /* as wide as the screen, never as its longest word */
    overflow-wrap: break-word;
    gap: 14px;
    min-width: 0;
    font-size: 12.5px;
}
.au-page p,
.au-dialog p {
    margin: 0;
}
.au-head {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    justify-content: space-between;
    flex-wrap: wrap;
}
.au-head h3 {
    font-size: 16px;
    font-weight: 600;
    margin: 0 0 2px;
}
.au-row {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
.au-tabs {
    display: flex;
    gap: 2px;
    padding: 12px 18px 0;
    border-block-end: 1px solid var(--ds-border);
    overflow-x: auto;
}
.au-tabs a {
    padding: 8px 12px;
    color: var(--ds-text-secondary);
    text-decoration: none;
    font-weight: 600;
    font-size: 12.5px;
    border-block-end: 2px solid transparent;
    white-space: nowrap;
}
.au-tabs a[aria-current] {
    color: var(--ds-text-primary);
    border-block-end-color: var(--ds-accent);
}
.au-small-screen {
    display: none;
}
.au-form,
.au-under {
    display: grid;
    gap: 14px;
}
.au-under {
    gap: 4px;
    margin-block-start: 6px;
}
.au-table .au-plain,
.au-field .au-plain,
.au-plain {
    font-weight: 400;
}
.au-grow {
    flex: 1;
}
.au-row.au-top {
    align-items: flex-start;
}
.bo-chip.au-long {
    height: auto;
    white-space: normal;
}
.au-start {
    justify-self: start;
}
.au-gap {
    margin-block: 14px;
}
.au-flat {
    margin: 0;
}
.au-title {
    margin: 0;
    font-size: 13px;
    font-weight: 600;
}
.au-filters.au-flush {
    padding-block-start: 0;
}
.au-seal > span + span {
    margin-inline-start: 8px;
}
.au-table .au-actor {
    min-width: 128px;
}
.au-card {
    background: var(--ds-panel-bg);
    border: 1px solid var(--ds-border);
    border-radius: 8px;
    min-width: 0;
}
.au-pad {
    padding: 12px 14px;
}
.au-filters {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: flex-end;
    padding: 12px 14px;
}
.au-field {
    display: grid;
    gap: 4px;
    min-width: 0;
}
.au-field > span,
.au-field > label,
.au-legend {
    font-size: 11.5px;
    font-weight: 600;
    color: var(--ds-text-label);
}
.au-field input:not([type='checkbox']):not([type='radio']),
.au-field select,
.au-field textarea {
    min-height: 34px;
    padding: 5px 9px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 6px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    font: inherit;
    max-width: 100%;
}
.au-field [aria-invalid='true'] {
    border-color: var(--ds-danger-text);
}
.au-error {
    color: var(--ds-danger-text);
}
.au-check {
    display: flex;
    gap: 8px;
    align-items: flex-start;
}
.au-check input {
    margin-top: 2px;
}
.au-choices {
    border: 0;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 8px;
}
.au-picker {
    position: relative;
}
.au-picker > button {
    min-height: 34px;
}
.au-pop {
    position: absolute;
    z-index: 15;
    inset-block-start: calc(100% + 4px);
    inset-inline-start: 0;
    width: min(420px, 90vw);
    max-height: 380px;
    overflow: auto;
    background: var(--ds-panel-bg);
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    padding: 10px;
    display: grid;
    gap: 8px;
}
.au-pop ul {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 2px;
}
.au-pop li label,
.au-pop li button {
    display: flex;
    gap: 8px;
    align-items: flex-start;
    width: 100%;
    padding: 5px 6px;
    border: 0;
    border-radius: 6px;
    background: none;
    color: inherit;
    font: inherit;
    text-align: start;
    cursor: pointer;
}
.au-pop li label:hover,
.au-pop li button:hover {
    background: var(--ds-row-hover);
}
.au-pop h4 {
    margin: 6px 0 2px;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.06em;
    color: var(--ds-text-label);
}
.au-scroll {
    position: relative; /* or a hidden label in a wide table widens the page */
    overflow-x: auto;
}
.au-table {
    width: 100%;
    border-collapse: collapse;
}
.au-table th,
.au-table td {
    text-align: start;
    padding: 8px 12px;
    border-block-end: 1px solid var(--ds-border-soft);
    vertical-align: top;
    overflow-wrap: anywhere;
}
.au-table thead th {
    color: var(--ds-text-label);
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.au-table tbody th[scope='row'] {
    font-weight: 600;
}
.au-table tr.day th {
    background: var(--ds-panel-soft);
    font-weight: 600;
    padding-block: 6px;
}
.au-table tr.day th > span {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    align-items: center;
}
.au-table tr.entry:hover td {
    background: var(--ds-row-hover);
}
.au-table tr.open td {
    background: var(--ds-inset-bg);
}
.au-table time {
    white-space: nowrap;
}
.au-toggle {
    border: 1px solid var(--ds-border);
    border-radius: 6px;
    background: var(--ds-panel-bg);
    color: var(--ds-text-primary);
    width: 26px;
    height: 26px;
    cursor: pointer;
    font: inherit;
}
.au-page a:not(.bo-btn),
.au-dialog a:not(.bo-btn) {
    color: var(--ds-text-primary);
    text-decoration: underline;
    text-underline-offset: 2px;
}
.au-page :focus-visible,
.au-tabs :focus-visible,
.au-dialog :focus-visible {
    outline: 3px solid var(--ds-focus-ring);
    outline-offset: 1px;
}
.bo-btn:disabled {
    opacity: 0.6;
}
@media (max-width: 767px) {
    .au-small-screen {
        display: block;
    }
    .au-page {
        padding-inline: 12px;
    }
    .au-tabs {
        padding-inline: 12px;
    }
    .au-tabs a {
        min-height: 44px;
        display: inline-flex;
        align-items: center;
    }
    .au-pop {
        position: fixed;
        inset: auto 8px 8px;
        width: auto;
        max-height: 70vh;
    }
}
</style>
