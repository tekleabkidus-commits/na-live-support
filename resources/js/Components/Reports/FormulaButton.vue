<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId } from 'vue';
import { formatDay, say } from './format';
import type { Calendar, ChartCopy, Formula } from './types';

// FR-03, B5-A13, B5-F06 … F08: the disclosure every number carries. A button that opens a panel, not a hover: it works
// with the keyboard and on a phone. The panel is a native popover, so it is never cut off by a table that scrolls, Escape
// closes it and the focus goes back to the button.
const props = defineProps<{ formula: Formula; copy: ChartCopy }>();
const emit = defineEmits<{ clock: [payload: { key: string }] }>();

const id = `formula-${useId()}`;
const open = ref(false);
const button = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const place = ref<Record<string, string>>({});

function put(): void {
    const at = button.value?.getBoundingClientRect();
    if (!at) return;
    const wide = document.documentElement.clientWidth;
    const high = window.innerHeight;
    const width = Math.min(460, wide - 16);
    const left = Math.min(Math.max(8, at.left - 14), wide - width - 8);
    const below = high - at.bottom;
    const down = below >= 340 || below >= at.top;
    place.value = {
        width: `${width}px`,
        left: `${left}px`,
        maxHeight: `${Math.max(160, (down ? below : at.top) - 18)}px`,
        ...(down ? { top: `${at.bottom + 8}px` } : { bottom: `${high - at.top + 8}px` }),
    };
}
function follow(event: Event): void {
    if (!panel.value?.contains(event.target as Node)) put();
}
function before(event: Event): void {
    open.value = (event as ToggleEvent).newState === 'open';
    const change = open.value ? 'addEventListener' : 'removeEventListener';
    window[change]('scroll', follow, true);
    window[change]('resize', put);
    if (open.value) put();
}
onBeforeUnmount(() => {
    window.removeEventListener('scroll', follow, true);
    window.removeEventListener('resize', put);
});

function switchClock(): void {
    const other = props.formula.other_clock;
    if (!other) return;
    panel.value?.hidePopover();
    emit('clock', { key: other.key });
}

const list = (calendars: Calendar[]): string =>
    calendars.map((one) => (one.hours ? `${one.name}, ${one.hours}` : one.name)).join(' · ');

const calendars = computed(() => props.formula.calendars);
const lines = computed(() => {
    const f = props.formula;
    const c = props.copy;
    const now = calendars.value?.now ?? [];
    const all: [string | undefined, string | null][] = [
        [c.formula_counts, f.counts],
        [c.formula_of, f.of],
        [c.formula_per, f.per],
        [c.formula_how, f.aggregation],
        [
            f.clock === 'business' ? c.formula_calendar : c.formula_clock,
            [f.clock_text, list(now)].filter(Boolean).join(' '),
        ],
        [c.formula_excluded, f.excluded],
        [c.formula_tier, f.tier_text],
        [c.formula_people, f.per_agent ? (c.formula_people_text ?? null) : null],
        [c.formula_beside, f.companions.map((one) => one.label).join(', ')],
        [
            c.formula_split,
            f.dimensions
                .map((name) => c[`dim_${name}`] ?? '')
                .filter(Boolean)
                .join(', '),
        ],
    ];
    return all.filter((line): line is [string, string] => Boolean(line[0]) && Boolean(line[1]));
});

/** Both calendars are named whenever they differ; why they differ is said only from a recorded change (owner decision). */
const calendarNote = computed(() => {
    const both = calendars.value;
    if (!both?.differ) return null;
    const c = props.copy;
    return [
        say(c.calendars_now, { list: list(both.now) }),
        say(c.calendars_before, { list: list(both.before) }),
        both.changed
            ? say(c.calendars_changed, {
                  name: both.changed.name,
                  day: formatDay(both.changed.at, c.locale, true),
                  from: both.changed.from,
                  to: both.changed.to,
              })
            : (c.calendars_valid ?? ''),
    ].join(' ');
});
</script>

<template>
    <button
        ref="button"
        type="button"
        class="formula-button"
        :class="{ 'is-open': open }"
        :popovertarget="id"
        :aria-expanded="open"
        :aria-controls="id"
        :aria-label="say(copy.formula_open, { metric: formula.full_label })"
    >
        <span aria-hidden="true">?</span>
    </button>
    <div
        :id="id"
        ref="panel"
        popover="auto"
        role="dialog"
        class="formula-panel"
        :aria-label="say(copy.formula_open, { metric: formula.full_label })"
        :style="place"
        @beforetoggle="before"
    >
        <template v-if="open">
            <p class="name">{{ formula.full_label }}</p>
            <p class="sentence">{{ formula.sentence }}</p>
            <div v-if="calendarNote" class="calendars">
                <strong><span aria-hidden="true">◷ </span>{{ copy.calendars_differ }}</strong>
                <span>{{ calendarNote }}</span>
            </div>
            <dl class="lines">
                <div v-for="line in lines" :key="line[0]">
                    <dt>{{ line[0] }}</dt>
                    <dd>{{ line[1] }}</dd>
                </div>
                <div v-if="formula.notes.length">
                    <dt>{{ copy.formula_notes }}</dt>
                    <dd>
                        <span v-for="note in formula.notes" :key="note" class="note">{{
                            note
                        }}</span>
                    </dd>
                </div>
                <div v-if="formula.sources.length">
                    <dt>{{ copy.formula_sources }}</dt>
                    <dd class="mono">{{ formula.sources.join(', ') }}</dd>
                </div>
                <div v-if="formula.replaced_by">
                    <dt>{{ copy.needs_update }}</dt>
                    <dd>{{ say(copy.formula_replaced, { key: formula.replaced_by }) }}</dd>
                </div>
            </dl>
            <div class="foot">
                <span class="mono"
                    >{{ formula.key }} ·
                    {{ say(copy.formula_version, { version: formula.version }) }}</span
                >
                <button
                    v-if="formula.other_clock"
                    type="button"
                    class="switch"
                    @click="switchClock"
                >
                    {{
                        formula.clock === 'business'
                            ? copy.formula_to_calendar
                            : copy.formula_to_business
                    }}
                </button>
            </div>
        </template>
    </div>
</template>

<style scoped>
.formula-button {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: none;
    width: 14px;
    height: 14px;
    padding: 0;
    border: 1px solid var(--ds-border-strong);
    border-radius: 50%;
    background: none;
    color: var(--ds-text-muted);
    font: inherit;
    font-size: 9px;
    font-weight: 400;
    line-height: 1;
    cursor: pointer;
}
/* The circle stays as small as it is drawn; the place to press is larger. */
.formula-button::after {
    content: '';
    position: absolute;
    inset: -6px;
}
@media (pointer: coarse) {
    .formula-button {
        width: 18px;
        height: 18px;
        font-size: 11px;
    }
    .formula-button::after {
        inset: -14px;
    }
}
.formula-button:hover,
.formula-button.is-open {
    border-color: var(--ds-text-ink);
    color: var(--ds-text-ink);
}
.formula-button:focus-visible {
    outline: 2px solid var(--ds-focus-ring);
    outline-offset: 2px;
}

.formula-panel {
    position: fixed;
    inset: auto;
    margin: 0;
    box-sizing: border-box;
    overflow-y: auto;
    border: 0;
    border-radius: 8px;
    padding: 13px 14px;
    background: var(--ds-reveal-bg);
    color: var(--ds-reveal-fg);
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 400;
    line-height: 1.5;
    letter-spacing: normal;
    text-align: start;
    text-transform: none;
    white-space: normal;
}
.formula-panel::backdrop {
    background: transparent;
}
.name {
    margin: 0;
    font-size: 12.5px;
    font-weight: 600;
}
.sentence {
    margin: 5px 0 0;
    font-size: 12px;
    line-height: 1.55;
    color: var(--ds-reveal-soft);
}
.calendars {
    display: grid;
    gap: 3px;
    margin-top: 10px;
    padding: 9px 11px;
    border: 1px solid var(--ds-warn-border);
    border-radius: 7px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.lines {
    display: grid;
    gap: 7px;
    margin: 10px 0 0;
    padding-top: 10px;
    border-top: 1px solid var(--ds-reveal-line);
}
.lines > div {
    display: flex;
    gap: 10px;
}
.lines dt {
    flex: none;
    width: 88px;
    font-size: 11px;
    color: var(--ds-reveal-faint);
}
.lines dd {
    margin: 0;
    min-width: 0;
    overflow-wrap: anywhere;
}
.note {
    display: block;
}
.mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 10px;
    color: var(--ds-reveal-faint);
    overflow-wrap: anywhere;
}
.foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px solid var(--ds-reveal-line);
}
.switch {
    margin-inline-start: auto;
    padding: 5px 10px;
    min-height: 28px;
    border: 1px solid var(--ds-reveal-border);
    border-radius: 6px;
    background: transparent;
    color: var(--ds-reveal-fg);
    font: inherit;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
}
.switch:focus-visible {
    outline: 2px solid var(--ds-reveal-fg);
    outline-offset: 2px;
}
@media (pointer: coarse) {
    .switch {
        min-height: 44px;
    }
}
</style>
