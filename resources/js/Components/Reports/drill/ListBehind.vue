<script setup lang="ts">
// F11 … F16: the list behind a number, over the page it came from. It says what it is cut to and lets each cut be taken
// away; a rate shows its two halves first, because the argument is nearly always about the denominator (BR-06); it says
// where it stops (EC-07); and without the right to people's figures the names of colleagues are absent, not the work.
import { computed, onBeforeUnmount, ref, toRef, useId, watch } from 'vue';
import { formatBucket, formatNumber, formatRange, formatValue } from '../format';
import type { Head, Panel, Side } from '../types';
import type { Ask } from '../shell/ask';
import { askQuery } from '../shell/ask';
import { DoorError, knock, wasStopped } from '../shell/doors';
import { useDialog } from '../shell/useDialog';
import type { Say } from '../shell/words';
import { NONE, askOf, cellOf, isRate, type ListPage, type ListState } from './list';
import LineRow from './LineRow.vue';

const props = defineProps<{
    state: ListState | null;
    /** The panel the number came from; null while it is still being read. */
    panel: Panel | null;
    /** The question of the page, with its first and last day. */
    page: Ask;
    timezone: string;
    canExport: boolean;
    say: Say;
    nameOf: (dimension: string) => string;
}>();
const emit = defineEmits<{
    close: [];
    /** A cut was taken away: the same list, wider. */
    widen: [state: ListState];
    /** One half of a rate was opened, or the reader goes back to both. */
    half: [side: Side | null];
    export: [payload: { metric: string; side: Side; ask: Ask; label: string }];
}>();

const id = useId();
const open = computed(() => props.state !== null);
const box = ref<HTMLElement | null>(null);
useDialog(toRef(open), box, () => emit('close'));

const head = computed<Head | null>(
    () => props.panel?.metrics?.find((one) => one.key === props.state?.metric) ?? null,
);
const rate = computed(() => isRate(head.value));
const ask = computed(() =>
    props.state && props.panel ? askOf(props.state, props.page, props.panel.grain ?? 'day') : null,
);

type Loaded = { page: ListPage | null; error: DoorError | Error | null };
const main = ref<Loaded>({ page: null, error: null });
const halves = ref<{ of: Loaded; per: Loaded }>({
    of: { page: null, error: null },
    per: { page: null, error: null },
});
const lines = ref<ListPage['rows']>([]);
const next = ref<string | null>(null);
const growing = ref(false);
const growFailed = ref(false);

let stop: AbortController | null = null;

const door = (side: Side, cursor?: string): string =>
    `/reports/data/list?${askQuery(ask.value as Ask, {
        metric: props.state?.metric ?? '',
        side,
        ...(cursor === undefined ? {} : { cursor }),
    })}`;

async function fetchPage(side: Side, signal: AbortSignal): Promise<Loaded> {
    try {
        return { page: await knock<ListPage>(door(side), { signal }), error: null };
    } catch (error) {
        if (wasStopped(error)) throw error;
        return { page: null, error: error instanceof Error ? error : new Error() };
    }
}

async function load(): Promise<void> {
    stop?.abort();
    main.value = { page: null, error: null };
    halves.value = { of: { page: null, error: null }, per: { page: null, error: null } };
    lines.value = [];
    next.value = null;
    growing.value = false;
    growFailed.value = false;
    if (!props.state || !ask.value) return;
    const mine = (stop = new AbortController());
    try {
        if (props.state.side === null) {
            const [of, per] = await Promise.all([
                fetchPage('of', mine.signal),
                fetchPage('per', mine.signal),
            ]);
            halves.value = { of, per };
            return;
        }
        const loaded = await fetchPage(props.state.side, mine.signal);
        main.value = loaded;
        lines.value = loaded.page?.rows ?? [];
        next.value = loaded.page?.next ?? null;
    } catch {
        // another list was opened meanwhile
    }
}

async function more(): Promise<void> {
    if (next.value === null || growing.value || !props.state?.side) return;
    growing.value = true;
    growFailed.value = false;
    const signal = stop?.signal;
    try {
        const page = await knock<ListPage>(door(props.state.side, next.value), { signal });
        lines.value = [...lines.value, ...page.rows];
        next.value = page.next;
    } catch (error) {
        if (wasStopped(error)) return;
        growFailed.value = true;
    }
    growing.value = false;
}

const key = computed(() =>
    props.state && ask.value
        ? `${props.state.metric}|${props.state.side}|${askQuery(ask.value)}`
        : '',
);
watch(key, () => void load(), { immediate: true });
onBeforeUnmount(() => stop?.abort());

const label = computed(() => {
    const it = head.value;
    if (!it) return '';
    if (it.formula.list && props.state?.side) return it.formula.list;
    if (props.state?.side === 'of') return it.formula.of ?? it.label;
    if (props.state?.side === 'per') return it.formula.per ?? it.label;
    return it.label;
});
/** How many there are in all, where the number that was pressed says it: "the first 10,000 of 34,812" (B5-F13). */
const whole = computed<number | null>(() => {
    const { state, panel } = props;
    const page = main.value.page;
    if (!state || !panel || !page?.capped || state.without.length > 0) return null;
    const found = cellOf(state, panel);
    const count =
        state.side === 'of' || state.side === 'per'
            ? found?.cell?.[state.side]
            : found?.unit === 'count'
              ? found.cell?.value
              : found?.cell?.n;
    return typeof count === 'number' && count > page.cap ? count : null;
});
const total = (page: ListPage): string => formatNumber(page.total) + (page.capped ? '+' : '');
const counted = (page: ListPage): string =>
    page.total === 1
        ? props.say('drill.count_one.' + page.list)
        : props.say('drill.count.' + page.list, { count: total(page) });

const title = computed(() => {
    if (props.state?.side === null && head.value) {
        const found = props.panel ? cellOf(props.state, props.panel) : null;
        const value = found?.cell
            ? formatValue(found.cell.value, found.unit, { currency: head.value.currency })
            : '';
        return `${head.value.label} ${value}`.trim();
    }
    return main.value.page
        ? props.say('drill.title', { total: total(main.value.page), label: label.value })
        : props.say('drill.title_loading', { label: label.value });
});

/** The cuts of this list. The range of the page itself has no ✕: there is no list without a range. */
const chips = computed(() => {
    const { state, panel } = props;
    if (!state || !ask.value) return [];
    const out: { key: string; text: string; aria: string; drop: (() => ListState) | null }[] = [];
    const range = formatRange(ask.value, undefined, true);
    out.push({
        key: '@range',
        text:
            state.at !== null && panel?.grain === 'hour'
                ? formatBucket(
                      panel.buckets?.find((one) => one.at === state.at) ?? { at: state.at },
                      'hour',
                      props.timezone,
                  )
                : range,
        aria: props.say('range.label'),
        drop: state.at === null ? null : () => ({ ...state, at: null }),
    });
    const names = main.value.page?.chosen ?? halves.value.of.page?.chosen ?? [];
    for (const [dimension, values] of Object.entries(ask.value.filters)) {
        if (dimension === 'moment') continue; // said with the range
        const labels = values.map(
            (value) =>
                names.find((one) => one.dimension === dimension && one.id === value)?.label ??
                panel?.rows
                    ?.flatMap((row) => row.group)
                    .find((one) => one.dimension === dimension && (one.id ?? NONE) === value)
                    ?.label,
        );
        const known = labels.filter((one): one is string => one !== undefined);
        out.push({
            key: dimension,
            text: known.join(', ') || props.nameOf(dimension),
            aria: props.nameOf(dimension),
            drop: () => {
                if (state.group[dimension] === undefined) {
                    return { ...state, without: [...state.without, dimension] };
                }
                const group = { ...state.group };
                delete group[dimension];
                return { ...state, group };
            },
        });
    }
    return out;
});
const reason = (error: Error | null): string =>
    error instanceof DoorError && error.status < 500 && error.message !== ''
        ? error.message
        : props.say('drill.failed_text');

function sendOut(): void {
    if (props.state?.side && ask.value) {
        emit('export', {
            metric: props.state.metric,
            side: props.state.side,
            ask: ask.value,
            label: title.value,
        });
    }
}
</script>

<template>
    <Teleport to="body">
        <div v-if="state" class="rp-veil slide" @click.self="emit('close')">
            <section
                ref="box"
                class="rp-slide"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="id + 'title'"
                tabindex="-1"
                data-testid="list-behind"
            >
                <header class="rp-slide-h">
                    <button
                        v-if="rate && state.side !== null"
                        type="button"
                        class="rp-x"
                        :aria-label="say('drill.back')"
                        data-testid="list-back"
                        @click="emit('half', null)"
                    >
                        <span aria-hidden="true">‹</span>
                    </button>
                    <div class="rp-slide-t">
                        <h2 :id="id + 'title'" data-testid="list-title">{{ title }}</h2>
                        <p>
                            {{
                                state.side === null
                                    ? say('drill.halves_text')
                                    : say('drill.behind.' + (main.page?.list ?? 'none'))
                            }}
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rp-x"
                        :aria-label="say('drill.close')"
                        data-testid="list-close"
                        @click="emit('close')"
                    >
                        <span aria-hidden="true">✕</span>
                    </button>
                </header>
                <ul class="rp-cuts" :aria-label="say('drill.context')">
                    <li v-for="chip in chips" :key="chip.key" :data-testid="'cut-' + chip.key">
                        <span>{{ chip.text }}</span>
                        <button
                            v-if="chip.drop"
                            type="button"
                            :aria-label="
                                say('filter.remove', { name: `${chip.aria}, ${chip.text}` })
                            "
                            @click="emit('widen', chip.drop())"
                        >
                            <span aria-hidden="true">✕</span>
                        </button>
                    </li>
                </ul>

                <div class="rp-slide-b">
                    <!-- F12: the two halves -->
                    <div v-if="state.side === null" class="rp-halves" data-testid="list-halves">
                        <button
                            v-for="side in ['of', 'per'] as const"
                            :key="side"
                            type="button"
                            class="rp-half"
                            :disabled="halves[side].page === null"
                            :data-testid="'half-' + side"
                            @click="emit('half', side)"
                        >
                            <span>{{ say('drill.' + side) }}</span>
                            <b>{{ head?.formula[side] ?? '' }}</b>
                            <span v-if="halves[side].page" class="rp-half-s">{{
                                say('drill.see', {
                                    count: counted(halves[side].page as ListPage),
                                })
                            }}</span>
                            <span v-else-if="halves[side].error" class="rp-wrong">{{
                                reason(halves[side].error)
                            }}</span>
                            <i v-else class="rp-bone" aria-hidden="true"></i>
                        </button>
                    </div>

                    <div v-else-if="main.error" class="rp-slide-e" role="alert">
                        <b>▲ {{ say('drill.failed') }}</b>
                        <p>{{ reason(main.error) }}</p>
                        <button type="button" class="rp-btn" @click="load">
                            {{ say('drill.retry') }}
                        </button>
                    </div>

                    <div v-else-if="!main.page" role="status" class="rp-bones">
                        <span class="sr-only">{{ say('drill.loading') }}</span>
                        <i v-for="n in 8" :key="n" class="rp-bone line" aria-hidden="true"></i>
                    </div>

                    <template v-else>
                        <div v-if="main.page.capped" class="rp-warn" data-testid="list-capped">
                            <p>
                                <b>{{
                                    say(whole === null ? 'drill.capped' : 'drill.capped_of', {
                                        cap: formatNumber(main.page.cap),
                                        total: formatNumber(whole ?? 0),
                                    })
                                }}</b>
                                {{ say('drill.capped_text') }}
                            </p>
                            <button v-if="canExport" type="button" class="rp-btn" @click="sendOut">
                                {{ say('drill.export_all') }}
                            </button>
                        </div>
                        <p
                            v-if="!main.page.agents"
                            class="rp-slide-n"
                            data-testid="list-agents-hidden"
                        >
                            <span aria-hidden="true">🔒</span>
                            <b>{{ say('drill.agent_hidden') }}.</b>
                            {{ say('drill.agent_hidden_text') }}
                        </p>
                        <div v-if="lines.length === 0" class="rp-slide-e">
                            <b>{{ say('drill.empty') }}</b>
                            <p>{{ say('drill.empty_text') }}</p>
                        </div>
                        <ul v-else class="rp-lines">
                            <LineRow
                                v-for="line in lines"
                                :key="line.id"
                                :line="line"
                                :kind="main.page.list"
                                :unit="main.page.value_unit"
                                :timezone="timezone"
                                :with-agent="main.page.agents && line.agent !== undefined"
                                :say="say"
                            />
                        </ul>
                        <div v-if="next !== null" class="rp-slide-m">
                            <p v-if="growFailed" class="rp-wrong" role="alert">
                                {{ say('drill.failed') }}
                            </p>
                            <button
                                type="button"
                                class="rp-btn"
                                :aria-disabled="growing"
                                data-testid="list-more"
                                @click="more"
                            >
                                {{ say(growing ? 'drill.loading_more' : 'drill.more') }}
                            </button>
                        </div>
                    </template>
                </div>

                <footer v-if="main.page" class="rp-slide-f">
                    <span role="status" data-testid="list-count">{{
                        next === null && !main.page.capped
                            ? counted(main.page)
                            : say('drill.shown', {
                                  shown: formatNumber(lines.length),
                                  total: total(main.page),
                              })
                    }}</span>
                    <button
                        v-if="canExport"
                        type="button"
                        class="rp-btn"
                        data-testid="list-export"
                        @click="sendOut"
                    >
                        {{ say('drill.export') }}
                    </button>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<style>
.rp-veil.slide {
    display: flex;
    justify-content: flex-end;
}
.rp-slide {
    display: flex;
    flex-direction: column;
    width: min(600px, 100%);
    height: 100%;
    background: var(--ds-panel-bg);
    border-inline-start: 1px solid var(--ds-border);
    outline: none;
}
.rp-slide-h {
    display: flex;
    align-items: flex-start;
    gap: 6px;
    padding: 12px 8px 8px 16px;
    padding-inline: 16px 8px;
}
.rp-slide-h > .rp-x:first-child {
    margin-inline-start: -12px;
    font-size: 18px;
}
.rp-slide-t {
    flex: 1;
    min-width: 0;
    padding-block-start: 3px;
}
.rp-slide-t h2 {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.rp-slide-t p {
    margin: 1px 0 0;
    color: var(--ds-text-muted);
    font-size: 12px;
}
.rp-cuts {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    list-style: none;
    margin: 0;
    padding: 0 16px 12px;
    border-block-end: 1px solid var(--ds-border);
}
.rp-cuts li {
    display: inline-flex;
    align-items: center;
    min-height: 26px;
    padding-inline: 10px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 999px;
    background: var(--ds-panel-soft);
    font-size: 11.5px;
}
.rp-cuts li:has(button) {
    padding-inline-end: 0;
}
.rp-cuts button {
    min-width: 28px;
    min-height: 26px;
    border: 0;
    background: none;
    color: var(--ds-text-muted);
    font: inherit;
    font-size: 10.5px;
    cursor: pointer;
}
.rp-slide-b {
    flex: 1;
    overflow-y: auto;
}
.rp-lines {
    list-style: none;
    margin: 0;
    padding: 0;
}
.rp-halves {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 10px;
    padding: 14px 16px;
}
.rp-half {
    display: grid;
    align-content: start;
    gap: 3px;
    min-height: 88px;
    padding: 11px 13px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-soft);
    color: var(--ds-text-primary);
    font: inherit;
    text-align: start;
    cursor: pointer;
}
.rp-half:disabled {
    cursor: default;
}
.rp-half:not(:disabled):hover {
    background: var(--ds-row-hover);
}
.rp-half > span:first-child {
    color: var(--ds-text-muted);
    font-size: 11px;
}
.rp-half b {
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.rp-half-s {
    font-size: 11.5px;
    text-decoration: underline;
    text-underline-offset: 2px;
}
.rp-warn {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 12px 16px;
    padding: 10px 13px;
    border: 1px solid var(--ds-warn-border);
    border-radius: 8px;
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
    font-size: 12px;
}
.rp-warn p {
    margin: 0;
    flex: 1;
}
.rp-slide-n {
    margin: 0;
    padding: 9px 16px;
    border-block-end: 1px solid var(--ds-border-soft);
    background: var(--ds-panel-soft);
    color: var(--ds-text-muted);
    font-size: 11.5px;
}
.rp-slide-e {
    padding: 36px 24px;
    text-align: center;
    color: var(--ds-text-muted);
}
.rp-slide-e b {
    color: var(--ds-text-primary);
}
.rp-slide-e p {
    margin: 4px 0 12px;
}
.rp-slide-m {
    padding: 12px 16px 18px;
    text-align: center;
}
.rp-slide-f {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 16px;
    border-block-start: 1px solid var(--ds-border);
    background: var(--ds-panel-soft);
}
.rp-slide-f span {
    margin-inline-end: auto;
    color: var(--ds-text-muted);
    font-variant-numeric: tabular-nums;
}
.rp-bones {
    padding: 8px 16px;
}
.rp-bone.line {
    height: 20px;
    margin-block: 14px;
}
@media (prefers-reduced-motion: no-preference) {
    .rp-slide {
        animation: rp-slide-in 160ms ease-out;
    }
    @keyframes rp-slide-in {
        from {
            transform: translateX(24px);
            opacity: 0;
        }
    }
}
@media (max-width: 639px) {
    .rp-cuts li,
    .rp-cuts button {
        min-height: 36px;
    }
    .rp-cuts button {
        min-width: 40px;
    }
    .rp-slide-f .rp-btn {
        min-height: 48px;
    }
}
</style>
