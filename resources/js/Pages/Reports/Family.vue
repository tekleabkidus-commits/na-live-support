<script setup lang="ts">
// Doc 15 FR-07, FR-08 (B5-S05, B5-S06): one page for all report families. The server says which numbers and panels stand
// on it; here is the anatomy: head with range, comparison, time zone, grain and scope in words; the filter bar; the key
// figures; the primary chart; the breakdown; the rest. No number is calculated here (BR-01).
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import ReportPanel from '../../Components/Reports/ReportPanel.vue';
import TrustBadge from '../../Components/Reports/shell/TrustBadge.vue';
import FilterBar from '../../Components/Reports/filters/FilterBar.vue';
import ListBehind from '../../Components/Reports/drill/ListBehind.vue';
import { formatDay, formatRange, zoneName } from '../../Components/Reports/format';
import type { ChartCopy, Drill, Panel, Range, Side } from '../../Components/Reports/types';
import {
    DEFAULT_PRESET,
    askBody,
    askQuery,
    readAsk,
    type Ask,
    type Chosen,
    type Compare,
} from '../../Components/Reports/shell/ask';
import ExportDialog from '../../Components/Reports/exports/ExportDialog.vue';
import type { Target } from '../../Components/Reports/exports/exports';
import { knock } from '../../Components/Reports/shell/doors';
import { stamp, type Health } from '../../Components/Reports/shell/health';
import { layoutOf } from '../../Components/Reports/shell/layout';
import { usePanels, type Clock, type Spec } from '../../Components/Reports/shell/usePanels';
import { ownSteps } from '../../lib/historySteps';
import '../../../css/reports-print.css';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import {
    isRate,
    openList,
    readState,
    writeState,
    type ListState,
} from '../../Components/Reports/drill/list';

const props = defineProps<{
    copy: Copy;
    charts: ChartCopy;
    can: Record<string, boolean>;
    timezone: string;
    scope: string;
    presets: string[];
    health: Health;
    family: string;
    ask: Ask;
    filters: string[];
    chosen: Chosen[];
    kpis: Record<string, Spec>;
    panels: Record<string, Spec>;
    pinned: boolean;
    /** Whose printout it is (F18). */
    viewer?: string;
    /** The words of the export dialog (lang reports_exports), for those who may export. */
    exports?: Copy;
}>();

const say = sayer(props.copy);
const layout = layoutOf(props.family, Object.keys(props.panels));
const here = new URL(window.location.href).searchParams;

const ask = ref<Ask>(readAsk(props.ask));
const names = ref<Chosen[]>(props.chosen);
const clock = ref<Clock>(here.get('clock') === 'calendar' ? 'calendar' : 'business');

const numbers = usePanels({
    family: props.family,
    kpis: props.kpis,
    panels: props.panels,
    ask,
    clock,
    health: props.health,
});
const {
    panels: shown,
    failed,
    range,
    before,
    grain,
    health: trust,
    refused,
    signedOut,
    twoClocks,
} = numbers;

// ── the address: a link opens the same view for a colleague, with the numbers of their own scope ──
const list = ref<ListState | null>(readState(here.get('list')));
function address(withList: ListState | null = list.value): string {
    return `/reports/${props.family}?${askQuery(ask.value, {
        ...(clock.value === 'calendar' ? { clock: 'calendar' } : {}),
        ...(withList === null ? {} : { list: writeState(withList) }),
    })}`;
}

// ── filters ──
const kept = ref<'saved' | 'saving' | 'failed' | 'none'>(here.size === 0 ? 'saved' : 'none');
let keeping: ReturnType<typeof setTimeout> | undefined;

function changed(): void {
    router.replace({ url: address(null), preserveState: true, preserveScroll: true });
    numbers.load();
    kept.value = 'saving';
    clearTimeout(keeping);
    keeping = setTimeout(() => void keep(), 300);
}
async function keep(): Promise<void> {
    keeping = undefined;
    const body = { ask: askBody(ask.value) };
    try {
        await knock(`/reports/preferences/${props.family}`, {
            method: 'PUT',
            body,
            keepalive: true,
        });
        if (keeping === undefined) kept.value = 'saved';
    } catch {
        kept.value = 'failed';
    }
}
function setRange(next: Range): void {
    ask.value = { ...ask.value, ...next };
    if (next.preset === 'custom') range.value = next; // its days are known before the answer
    changed();
}
function setCompare(compare: Compare): void {
    ask.value = { ...ask.value, compare };
    changed();
}
function setValues(dimension: string, values: Chosen[]): void {
    const filters = { ...ask.value.filters };
    delete filters[dimension];
    if (values.length > 0) filters[dimension] = values.map((one) => one.id);
    names.value = [...names.value.filter((one) => one.dimension !== dimension), ...values];
    ask.value = { ...ask.value, filters };
    changed();
}
function setClock(next: Clock): void {
    if (clock.value === next) return;
    clock.value = next;
    router.replace({ url: address(), preserveState: true, preserveScroll: true });
    numbers.load();
}
function reset(): void {
    names.value = [];
    clock.value = 'business';
    ask.value = {
        preset: DEFAULT_PRESET,
        from: '',
        to: '',
        compare: 'previous',
        filters: {},
    };
    changed();
}

const gone = computed(() => names.value.filter((one) => one.deleted));
const goneNames = computed(() => gone.value.map((one) => one.label).join(', '));
function dropGone(): void {
    const filters = Object.fromEntries(
        Object.entries(ask.value.filters).flatMap(([dimension, values]) => {
            const left = values.filter(
                (id) => !gone.value.some((one) => one.dimension === dimension && one.id === id),
            );
            return left.length > 0 ? [[dimension, left]] : [];
        }),
    );
    names.value = names.value.filter((one) => !one.deleted);
    ask.value = { ...ask.value, filters };
    changed();
}

// ── the list behind a number. Back closes it or goes one step back; the page below stays as it was. ──
const depth = ref(0);
const listPanel = computed<Panel | null>(() =>
    list.value === null ? null : (shown.value[list.value.panel] ?? null),
);
const pageAsk = computed<Ask>(() => ({ ...ask.value, from: range.value.from, to: range.value.to }));

function goTo(next: ListState): void {
    depth.value += 1;
    list.value = next;
    window.history.pushState(
        { ...(window.history.state as object | null), reportDepth: depth.value },
        '',
        address(),
    );
}
function onDrill(name: string, drill: Drill): void {
    const head = shown.value[name]?.metrics?.find((one) => one.key === drill.metric);
    goTo(openList(name, drill, isRate(head)));
}
function half(side: Side | null): void {
    if (side === null && depth.value > 1) window.history.back();
    else if (list.value) goTo({ ...list.value, side });
}
function widen(next: ListState): void {
    list.value = next;
    window.history.replaceState(window.history.state, '', address());
}
function closeList(): void {
    if (depth.value > 0) {
        window.history.go(-depth.value);
        return;
    }
    list.value = null;
    window.history.replaceState(window.history.state, '', address());
}
function onStep(event: PopStateEvent): boolean {
    const next = readState(new URL(window.location.href).searchParams.get('list'));
    if (next === null && list.value === null) return false;
    const state = event.state as { reportDepth?: unknown } | null;
    depth.value = typeof state?.reportDepth === 'number' ? state.reportDepth : 0;
    list.value = next;
    return true;
}
const notMine = ownSteps(onStep);

// ── what stands around the numbers ──
const zone = computed(() => zoneName(props.timezone));
const rangeText = computed(() =>
    range.value.from === '' ? '' : formatRange(range.value, undefined, true),
);
/** What the assistant solves alone has no department, so for a part of the company its rates tell only half. */
const ofPart = computed(
    () =>
        props.scope !== 'All' ||
        ['department', 'queue', 'priority', 'tag'].some((one) => ask.value.filters[one]?.length),
);
const shortRange = computed(() => (range.value.from === '' ? '' : formatRange(range.value)));
const nameOf = (dimension: string): string =>
    say(`filter.dim_family.${props.family}.${dimension}`) || say('filter.dim.' + dimension);

/** EC-09: said once for the page, not in every formula only. */
const calendars = computed(() => {
    for (const panel of Object.values(shown.value)) {
        for (const head of panel?.metrics ?? []) {
            if (head.formula.calendars?.differ) return head.formula.calendars;
        }
    }
    return null;
});
const calendarText = computed(() => {
    const both = calendars.value;
    if (!both) return '';
    const named = (all: { name: string; hours: string }[]): string =>
        all.map((one) => say('banner.calendar', one)).join(' · ');
    return [
        say('banner.calendars_named', { now: named(both.now), before: named(both.before) }),
        say('banner.calendars_valid'),
        // The sentence that explains appears only against a recorded change (owner decision, B5-S05 F08).
        both.changed
            ? say('banner.calendars_changed', { ...both.changed, day: formatDay(both.changed.at) })
            : '',
    ]
        .filter((one) => one !== '')
        .join(' ');
});
const lag = computed(() => {
    if (!trust.value.lagging) return '';
    const minutes = Math.ceil(trust.value.lag_seconds / 60);
    return minutes < 120
        ? say('banner.lag', { minutes })
        : say('banner.lag_hours', { hours: Math.round(minutes / 60) });
});

/** What a panel shows: its answer, nothing yet, or that it could not be read, with a way to try again. */
function drawn(name: string): Panel | null {
    const type = (props.kpis[name] ?? props.panels[name])?.type ?? 'line';
    return failed.value[name]
        ? { type, by: [], options: {}, state: 'error', named: props.kpis[name]?.named }
        : (shown.value[name] ?? null);
}
const title = (name: string): string => say(`page.${props.family}.${name}.title`);
function sub(name: string): string {
    const spec = props.panels[name];
    const heads = shown.value[name]?.metrics ?? [];
    const said = [say(`page.${props.family}.${name}.sub`)];
    // How it was counted and how fine, under every line (B5-S05 §A: "median, business hours · daily").
    const by = heads.find((head) => head.clock !== null)?.clock;
    if (by) said.push(say('clock.' + by).toLocaleLowerCase());
    if (spec?.type === 'line' && shown.value[name]?.grain)
        said.push(say('grain.' + shown.value[name].grain));
    const words = said.filter((one) => one !== '').join(' · ');
    if (spec?.by?.[0] !== 'agent') return words;
    return `${words} · ${say(props.can['reports.agents.individual'] ? 'actions.people_visible' : 'actions.people_hidden')}`;
}
/** The table that has every row of a chart cut to six series. */
const breakdown = computed(
    () => Object.entries(props.panels).find(([, one]) => one.role === 'breakdown')?.[0],
);

const notes = computed(() => layout.notes);
const rates = computed(() => {
    if (props.family === 'ai' && props.can['ai.providers.manage'])
        return { href: '/admin/ai/providers', text: say('note.cost_ai') };
    if (props.family === 'sms' && props.can['sms.gateways.view'])
        return { href: '/admin/sms/gateways', text: say('note.cost_sms') };
    return null;
});

// ── export and schedule: what the page shows now is what goes into the file ──
const exporting = ref<{ target: Target; ask: Ask } | null>(null);
const exportOpen = ref(false);
const mayExport = props.can['reports.export'] === true && props.exports !== undefined;
function sendOut(target: Target, what: Ask): void {
    exporting.value = { target, ask: what };
    exportOpen.value = true;
}
const scheduleHref = computed(
    () => `/reports/schedules?${askQuery(ask.value, { kind: 'report', key: props.family })}`,
);

// ── pin ──
const pinned = ref(props.pinned);
const pinWords = ref('');
async function pin(): Promise<void> {
    const next = !pinned.value;
    pinned.value = next;
    try {
        await knock(`/reports/preferences/${props.family}`, {
            method: 'PUT',
            body: { pinned: next },
        });
        pinWords.value = say(next ? 'actions.pinned' : 'actions.unpinned');
    } catch {
        pinned.value = !next;
        pinWords.value = say('actions.pin_failed');
    }
}

// ── print: the stamp says when it was printed (F18) ──
const printedAt = ref('');
let lit: string | undefined; // the theme of the screen while a light page goes to the printer
const stampNow = (): void => {
    printedAt.value = stamp(new Date(), props.timezone);
};
/** A sheet is narrower than a screen, and a drawing cannot be measured anew while it is printed: it is made smaller (B5-F18). */
const PAPER = 690;
const plots = (): HTMLElement[] => [...document.querySelectorAll<HTMLElement>('.rp-content .plot')];
function toPaper(): void {
    stampNow();
    for (const plot of plots()) {
        const room = plot.parentElement?.classList.contains('is-split') ? PAPER / 2 - 22 : PAPER;
        plot.style.setProperty('zoom', String(Math.min(1, room / Math.max(1, plot.offsetWidth))));
    }
    lit = document.documentElement.dataset.theme;
    if (lit !== undefined) document.documentElement.dataset.theme = 'light';
}
function toScreen(): void {
    for (const plot of plots()) plot.style.removeProperty('zoom');
    if (lit !== undefined) document.documentElement.dataset.theme = lit;
}
const filterStamp = computed(() =>
    names.value.length === 0
        ? say('print.no_filters')
        : names.value.map((one) => `${nameOf(one.dimension)}: ${one.label}`).join(' · '),
);

onMounted(() => {
    stampNow();
    window.addEventListener('beforeprint', toPaper);
    window.addEventListener('afterprint', toScreen);
    // The remembered filters go into the address too: a copied link must not open with the colleague's own.
    if (here.size === 0) router.replace({ url: address(), preserveState: true });
    numbers.load();
});
onBeforeUnmount(() => {
    window.removeEventListener('beforeprint', toPaper);
    window.removeEventListener('afterprint', toScreen);
    notMine();
});
</script>

<template>
    <ReportShell :copy="copy" :active="family" :title="say(`family.${family}.title`)">
        <template #sub>
            <span data-testid="report-sub"
                ><span class="rp-wide-only"
                    >{{ rangeText
                    }}<template v-if="before">
                        ·
                        {{
                            say('compare.with', { range: formatRange(before, undefined, true) })
                        }}</template
                    >
                    · {{ say('zone', { zone })
                    }}<template v-if="grain"> · {{ say('grain.' + grain) }}</template> ·
                    {{ say('scope.' + scope) }}</span
                ><!-- a phone says it in few words; that not the whole company is shown is never left out (FR-08, B5-F14) --><span
                    class="rp-narrow-only"
                    >{{ shortRange
                    }}<template v-if="before">
                        · {{ say('compare.vs_range', { range: formatRange(before) }) }}</template
                    >
                    · {{ zone
                    }}<template v-if="scope !== 'All'">
                        · {{ say('scope.' + scope) }}</template
                    ></span
                ><template v-if="clock === 'calendar' && twoClocks">
                    · {{ say('clock.calendar') }}</template
                ></span
            >
        </template>
        <template #actions>
            <TrustBadge :health="trust" :copy="copy" :timezone="timezone" />
            <button
                type="button"
                class="rp-btn rp-no-print"
                :aria-pressed="pinned"
                data-testid="report-pin"
                @click="pin"
            >
                <span aria-hidden="true">{{ pinned ? '★' : '☆' }}</span>
                <span class="rp-act-t">{{ say(pinned ? 'actions.unpin' : 'actions.pin') }}</span>
            </button>
            <button
                v-if="mayExport"
                type="button"
                class="rp-btn rp-no-print"
                data-testid="report-export"
                @click="sendOut({ kind: 'report', key: family }, ask)"
            >
                <span class="rp-act-g" aria-hidden="true">⇩</span>
                <span class="rp-act-t">{{ say('actions.export') }}</span>
            </button>
            <a
                v-if="can['reports.schedule']"
                :href="scheduleHref"
                class="rp-btn rp-no-print"
                data-testid="report-schedule"
            >
                <span class="rp-act-g" aria-hidden="true">⧖</span>
                <span class="rp-act-t">{{ say('actions.schedule') }}</span>
            </a>
            <span class="sr-only" role="status">{{ pinWords }}</span>
        </template>
        <template #bar>
            <FilterBar
                class="rp-no-print"
                :ask="{ ...ask, from: range.from, to: range.to }"
                :chosen="names"
                :dimensions="filters"
                :family="family"
                :presets="presets"
                :grain="grain ?? 'day'"
                :range-text="rangeText"
                :kept="kept"
                :clock="twoClocks ? clock : null"
                :say="say"
                @range="setRange"
                @compare="setCompare"
                @values="setValues"
                @clock="setClock"
                @reset="reset"
            />
        </template>

        <div class="rp-stamp" aria-hidden="true" data-testid="print-stamp">
            <p>
                {{ rangeText
                }}<template v-if="before">
                    ·
                    {{
                        say('compare.with', { range: formatRange(before, undefined, true) })
                    }}</template
                >
                · {{ zone }} · {{ say('print.excluded') }}
            </p>
            <p>{{ filterStamp }}</p>
            <p>
                {{ say('print.generated', { when: printedAt })
                }}<template v-if="viewer"> · {{ viewer }}</template>
            </p>
        </div>

        <div v-if="signedOut" class="rp-banner bad" role="alert">
            <b>{{ say('banner.signed_out') }}</b>
            <a href="/login" class="rp-btn">{{ say('banner.sign_in') }}</a>
        </div>
        <div v-if="refused" class="rp-banner bad" role="alert" data-testid="banner-refused">
            <p>
                <b>{{ say('banner.refused') }}</b> {{ refused }}
            </p>
            <button type="button" class="rp-btn" @click="reset">{{ say('filter.reset') }}</button>
        </div>
        <div v-if="trust.renewing" class="rp-banner" role="status" data-testid="banner-renewing">
            <p>
                <b>◌ {{ say('banner.renewing', { percent: trust.renewing.percent }) }}</b>
                {{ say('banner.renewing_text') }}
            </p>
        </div>
        <div v-if="lag" class="rp-banner warn" role="status" data-testid="banner-lag">
            <p>
                <b>◷ {{ lag }}</b> {{ say('banner.lag_text') }}
            </p>
        </div>
        <div v-if="gone.length > 0" class="rp-banner warn" data-testid="banner-gone">
            <p>◷ {{ say('banner.gone', { names: goneNames }) }}</p>
            <button type="button" class="rp-btn rp-no-print" @click="dropGone">
                {{ say('banner.gone_drop') }}
            </button>
        </div>
        <div v-if="calendars" class="rp-banner warn" data-testid="banner-calendars">
            <p>
                <b>◷ {{ say('banner.calendars') }}</b> {{ calendarText }}
            </p>
        </div>

        <p v-if="say(`family.${family}.why`)" class="rp-why" data-testid="report-why">
            {{ say(`family.${family}.why`) }}
        </p>

        <!-- BR-05: the triad is one bordered group and stands first -->
        <section
            v-if="panels.triad"
            class="rp-triad"
            :class="{ waits: shown.triad === null }"
            data-testid="panel-triad"
        >
            <ReportPanel
                :panel="drawn('triad')"
                :title="title('triad')"
                :sub="sub('triad')"
                :copy="charts"
                :timezone="timezone"
                drill
                @drill="(one) => onDrill('triad', one)"
                @retry="numbers.retry('triad')"
                @clock="setClock(clock === 'business' ? 'calendar' : 'business')"
            />
            <p v-if="shown.triad?.state === 'ok'" class="rp-say" data-testid="triad-say">
                <template v-if="ofPart"
                    ><span aria-hidden="true">◷ </span>{{ say('triad.part') }}</template
                ><template v-else>{{ say('triad.say') }}</template>
            </p>
        </section>

        <section :aria-label="say('kpis')" class="rp-kpis" data-testid="kpi-row">
            <div
                v-for="(spec, name) in kpis"
                :key="name"
                class="rp-kpi"
                :class="{ lead: layout.lead !== null && spec.metrics.includes(layout.lead) }"
                :data-testid="'panel-' + name"
            >
                <ReportPanel
                    :panel="drawn(name)"
                    :copy="charts"
                    :timezone="timezone"
                    drill
                    compact
                    @drill="(one) => onDrill(name, one)"
                    @retry="numbers.retry(name)"
                    @clock="setClock(clock === 'business' ? 'calendar' : 'business')"
                />
            </div>
        </section>

        <div class="rp-grid">
            <section
                v-for="[name, width] in layout.order"
                :id="'panel-' + name"
                :key="name"
                :class="[
                    'rp-card rp-cell',
                    width,
                    shown[name] === null ? `waits for-${panels[name]?.type}` : '',
                    {
                        tall:
                            panels[name]?.type === 'line' &&
                            (panels[name]?.metrics.length ?? 0) > 1,
                    },
                    { blank: shown[name]?.state === 'empty' },
                ]"
                :data-testid="'panel-' + name"
            >
                <ReportPanel
                    :panel="drawn(name)"
                    :title="title(name)"
                    :sub="sub(name)"
                    :copy="charts"
                    :timezone="timezone"
                    bare
                    :breakdown="breakdown === undefined ? undefined : 'panel-' + breakdown"
                    drill
                    @drill="(one) => onDrill(name, one)"
                    @retry="numbers.retry(name)"
                    @clock="setClock(clock === 'business' ? 'calendar' : 'business')"
                />
                <p
                    v-if="say(`page.${family}.${name}.say`) && shown[name]?.state === 'ok'"
                    class="rp-say"
                >
                    {{ say(`page.${family}.${name}.say`) }}
                </p>
            </section>
        </div>

        <aside
            v-if="notes.length > 0 || scope !== 'All'"
            class="rp-notes"
            :aria-label="say('note.title')"
            data-testid="report-notes"
        >
            <b>{{ say('note.title') }}</b>
            <ul>
                <li v-if="scope !== 'All'">{{ say('note.scope') }}</li>
                <li v-for="note in notes" :key="note">
                    {{ say('note.' + note) }}
                    <a v-if="note === 'cost' && rates" :href="rates.href" class="rp-link">{{
                        rates.text
                    }}</a>
                </li>
            </ul>
        </aside>

        <ListBehind
            :state="list"
            :panel="listPanel"
            :page="pageAsk"
            :timezone="timezone"
            :can-export="mayExport"
            :say="say"
            :name-of="nameOf"
            @close="closeList"
            @widen="widen"
            @half="half"
            @export="(one) => sendOut({ kind: 'list', key: one.metric, side: one.side }, one.ask)"
        />
        <!-- stays after it is closed: the file is made while the page is used (B5-I13) -->
        <ExportDialog
            v-if="exporting && exports"
            :key="JSON.stringify(exporting.target)"
            :target="exporting.target"
            :ask="exporting.ask"
            :copy="exports"
            :open="exportOpen"
            @close="exportOpen = false"
        />
    </ReportShell>
</template>

<style>
.rp-stamp {
    display: none;
}
.rp-why {
    margin: 0;
    color: var(--ds-text-muted);
    font-size: 12px;
    text-align: end;
}
.rp-banner {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 14px;
    border: 1px solid var(--ds-border-strong);
    border-radius: 8px;
    background: var(--ds-panel-bg);
    font-size: 12.5px;
}
.rp-banner p {
    margin: 0;
    flex: 1;
    min-width: 0;
}
.rp-banner.warn {
    border-color: var(--ds-warn-border);
    background: var(--ds-warn-bg);
    color: var(--ds-warn-text);
}
.rp-banner.bad {
    border-color: var(--ds-danger-surface-border);
    background: var(--ds-danger-bg);
    color: var(--ds-danger-text);
}
.rp-kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 12px;
}
.rp-kpi {
    display: grid;
    min-width: 0;
    border-radius: 9px;
}
/* the number that leads the page (B5-S06) */
.rp-kpi.lead {
    outline: 1px solid var(--ds-accent);
}
.rp-grid {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 14px;
}
.rp-cell {
    grid-column: span 6;
    display: flex;
    flex-direction: column;
    min-width: 0;
    padding: 13px 14px;
    scroll-margin-top: 16px;
}
.rp-cell.full {
    grid-column: 1 / -1;
}
.rp-cell.wide {
    grid-column: span 7;
}
.rp-cell.narrow {
    grid-column: span 5;
}
/* What is on its way already has about its height, so that nothing below jumps when it comes (B5-F19). */
.waits {
    min-height: 290px;
}
/* Two lines bring a legend with both totals. */
.waits.tall {
    min-height: 380px;
}
.blank {
    justify-content: start;
    min-height: 240px;
}
.waits.for-bar,
.waits.for-pie {
    min-height: 250px;
}
.waits.for-table,
.waits.for-heatmap {
    min-height: 330px;
}
.waits.for-kpi_card {
    min-height: 130px;
}
.rp-triad.waits {
    min-height: 201px;
}
.rp-say {
    margin: 9px 0 0;
    color: var(--ds-text-secondary);
    font-size: 12px;
}
.rp-notes {
    padding: 11px 14px;
    border-inline-start: 3px solid var(--ds-accent);
    border-radius: 0 8px 8px 0;
    background: var(--ds-panel-soft);
    color: var(--ds-text-secondary);
    font-size: 12px;
}
.rp-notes ul {
    margin: 4px 0 0;
    padding: 0;
    list-style: none;
}
.rp-notes li + li {
    margin-top: 4px;
}
@media (max-width: 1023px) {
    .rp-cell,
    .rp-cell.wide,
    .rp-cell.narrow {
        grid-column: 1 / -1;
    }
    .rp-why {
        text-align: start;
    }
}
@media (max-width: 639px) {
    .waits,
    .waits.for-bar,
    .waits.for-pie {
        min-height: 320px;
    }
    .waits.for-table {
        min-height: 420px;
    }
    .waits.for-heatmap {
        min-height: 800px;
    }
    .waits.for-kpi_card {
        min-height: 270px;
    }
    .rp-triad.waits {
        min-height: 524px;
    }
    .rp-kpi {
        min-height: 70px;
    }
    .rp-kpis {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }
    .rp-grid {
        gap: 12px;
    }
    .rp-banner {
        flex-wrap: wrap;
    }
}
</style>
