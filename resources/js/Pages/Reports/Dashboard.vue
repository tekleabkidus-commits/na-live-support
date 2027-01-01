<script setup lang="ts">
// Doc 15 FR-13 … FR-15 (B5-S07): one dashboard, to look at and to build. Every number is counted for the person who
// looks. While building, the canvas (or the phone's list), the palette and the inspector change one list of widgets;
// what a widget may be is answered by the server, and nothing is stored before "Save".
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import BoardCanvas from '../../Components/Reports/builder/BoardCanvas.vue';
import ConfirmBox from '../../Components/Reports/builder/ConfirmBox.vue';
import PhoneBoard from '../../Components/Reports/builder/PhoneBoard.vue';
import ShareDialog from '../../Components/Reports/builder/ShareDialog.vue';
import WidgetInspector from '../../Components/Reports/builder/WidgetInspector.vue';
import WidgetPalette from '../../Components/Reports/builder/WidgetPalette.vue';
import '../../Components/Reports/builder/builder.css';
import { call, sentence, type Refusal } from '../../Components/Reports/builder/api';
import {
    changes,
    freePlace,
    grow,
    plain,
    put,
    reorder,
    settle,
    step,
} from '../../Components/Reports/builder/layout';
import { useBoardNumbers } from '../../Components/Reports/builder/useBoardNumbers';
import type {
    Audience,
    BoardData,
    Entry,
    FilterNames,
    Grid,
    Offer,
    Place,
    Spec,
    Wall,
    Widget,
} from '../../Components/Reports/builder/types';
import { openList, type ListState } from '../../Components/Reports/drill/list';
import ListBehind from '../../Components/Reports/drill/ListBehind.vue';
import ExportDialog from '../../Components/Reports/exports/ExportDialog.vue';
import type { Target } from '../../Components/Reports/exports/exports';
import RangeChoice from '../../Components/Reports/filters/RangeChoice.vue';
import { formatRange } from '../../Components/Reports/format';
import {
    askBody,
    narrow,
    readAsk,
    type Ask,
    type Compare,
} from '../../Components/Reports/shell/ask';
import type { Health } from '../../Components/Reports/shell/health';
import PopBox from '../../Components/Reports/shell/PopBox.vue';
import ReportShell from '../../Components/Reports/shell/ReportShell.vue';
import { useDialog } from '../../Components/Reports/shell/useDialog';
import TrustBadge from '../../Components/Reports/shell/TrustBadge.vue';
import { sayer, type Copy } from '../../Components/Reports/shell/words';
import TvDialog from '../../Components/Reports/tv/TvDialog.vue';
import type { ChartCopy, Drill, PanelType, Range, Side } from '../../Components/Reports/types';

const props = defineProps<{
    copy: Copy;
    pages: Copy;
    /** EC-05: shared with this person, whose role has no reports any more. Nothing else comes with it. */
    restricted?: { name: string; owner: string };
    charts?: ChartCopy;
    /** The words of the export dialog, for those who may export. */
    exports?: Copy;
    can?: Record<string, boolean>;
    timezone?: string;
    presets?: string[];
    board?: BoardData;
    /** the range and comparison it opens with */
    opens?: Ask;
    shareHealth?: Audience | null;
    teams?: { id: string; name: string; people: number }[];
    roles?: { id: string; name: string }[];
    grid?: Grid;
    names?: FilterNames;
    screens?: Wall[];
    tvChoices?: {
        rotation: number[];
        refresh: number[];
        life: number[];
        pages: number;
        rows: number;
    };
    starters?: { key: string; name: string; text: string }[];
}>();

const say = sayer(props.copy);
const pageSay = sayer(props.pages);
const empty: BoardData = {
    id: null,
    name: '',
    mine: false,
    owner: '',
    version: 0,
    sharing: 'private',
    team_ids: [],
    updated_at: null,
    widgets: [],
    tv: {
        rotation_seconds: 20,
        refresh_seconds: 30,
        high_contrast: false,
        reduce_motion: false,
        theme: 'dark',
        pages: [],
    },
};
const given = props.board ?? empty;
const grid = props.grid ?? { columns: 12, rows: 200, widgets: 24, sizes: {}, types: {} };
const charts = props.charts ?? {};
const timezone = props.timezone ?? 'UTC';
const may = (key: string): boolean => props.can?.[key] === true;
const copyOf = (widgets: Widget[]): Widget[] => JSON.parse(JSON.stringify(widgets)) as Widget[];

// ── what is stored, and what stands on the screen ──
const id = ref(given.id);
const version = ref(given.version);
const sharing = ref(given.sharing);
const teamIds = ref(given.team_ids);
const tv = ref(given.tv);
const health = ref(props.shareHealth ?? null);
const walls = ref<Wall[]>(props.screens ?? []);
const opening = ref<Ask>(
    readAsk(props.opens ?? { preset: 'last_7_days', from: '', to: '', compare: 'none' }),
);
const saved = ref({
    name: given.id === null ? '' : given.name,
    widgets: given.id === null ? [] : copyOf(given.widgets),
});

const name = ref(given.name);
const widgets = ref<Widget[]>(copyOf(given.widgets));
const ask = ref<Ask>({ ...opening.value });
const names = ref<FilterNames>({ ...props.names });
const canBuild = given.mine && may('reports.dashboards.create');
const building = ref(
    canBuild &&
        (given.id === null || new URL(window.location.href).searchParams.get('edit') === '1'),
);
const selected = ref<string | null>(null);
const wrong = ref<Record<string, { code: string; text: string }[]>>({});

const diff = computed(() => changes(widgets.value, saved.value.widgets));
const boardChanged = computed(
    () =>
        name.value.trim() !== saved.value.name ||
        JSON.stringify(plain(askBody(ask.value))) !== JSON.stringify(plain(askBody(opening.value))),
);
const dirty = computed(
    () =>
        building.value &&
        (boardChanged.value || Object.values(diff.value).some((count) => count > 0)),
);

// ── phone or desk ──
const wide = window.matchMedia('(min-width: 768px)');
const phone = ref(!wide.matches);
const onWidth = (event: MediaQueryListEvent): void => {
    phone.value = !event.matches;
};

// ── the numbers ──
const as = ref('');
const {
    panels,
    health: trust,
    range,
    refusal,
    load,
} = useBoardNumbers({
    stored: () => (building.value ? null : id.value),
    widgets: () => widgets.value,
    ask: () => ask.value,
    as: () => as.value,
});
const loadError = computed(() =>
    refusal.value ? sentence(refusal.value, say('page.load_failed'), say('page.signed_out')) : '',
);
const LOCKED = ['restricted', 'no_scope', 'company_only'];
const locked = computed(
    () => widgets.value.filter((one) => LOCKED.includes(panels.value[one.id]?.state ?? '')).length,
);
const settledPanels = computed(() => widgets.value.every((one) => panels.value[one.id] !== null));
const role = computed(() => props.roles?.find((one) => one.id === as.value)?.name ?? '');
watch(as, () => load());
/** A lock says what it hides by name; a locked panel itself has none, so the dictionary is asked. */
watch(locked, (now) => {
    if (now > 0) void readDictionary();
});

function choose(next: Range): void {
    ask.value = { ...ask.value, ...next };
    load();
}
function compare(next: Compare): void {
    ask.value = { ...ask.value, compare: next };
    load();
}
const rangeText = computed(() =>
    ask.value.preset === 'custom' || range.value === null
        ? ask.value.from
            ? formatRange({ preset: '', from: ask.value.from, to: ask.value.to }, undefined, true)
            : ''
        : formatRange(range.value, undefined, true),
);

// ── the dictionary and what the inspector may offer ──
const dictionary = ref(new Map<string, Entry>());
const offer = ref<Offer | null>(null);
const offerFailed = ref(false);
let question = 0;
/** The last change, on its way to come back made sound: what is stored is the sound one. */
let settling: Promise<void> = Promise.resolve();

async function readDictionary(): Promise<boolean> {
    if (dictionary.value.size > 0) return true;
    const answer = await call<{ metrics: Entry[] }>('GET', '/reports/data/dictionary');
    if (answer.ok) dictionary.value = new Map(answer.data.metrics.map((one) => [one.key, one]));
    return answer.ok;
}
/** Asks what may be offered now; with `made` the widget has just changed and comes back made sound. */
async function askOffer(made: boolean): Promise<void> {
    const widget = widgets.value.find((one) => one.id === selected.value);
    if (!widget) return;
    const mine = ++question;
    offerFailed.value = false;
    const [known, answer] = await Promise.all([
        readDictionary(),
        call<{ spec: Spec; offer: Offer }>('POST', '/reports/dashboards/offer', {
            spec: widget.spec,
            settle: made,
        }),
    ]);
    if (mine !== question) return;
    if (!known || !answer.ok) {
        offer.value = null;
        offerFailed.value = true;
        return;
    }
    offer.value = answer.data.offer;
    if (made) {
        const spec = answer.data.spec;
        widgets.value = widgets.value.map((one) =>
            one.id === widget.id ? { ...one, spec: { ...spec, title: one.spec.title } } : one,
        );
        widgets.value = grow(widgets.value, widget.id);
        load([widget.id]);
    }
}
watch(selected, (now) => {
    offer.value = null;
    if (now !== null) void askOffer(false);
});

function changeSpec(of: string, spec: Spec): void {
    const old = widgets.value.find((one) => one.id === of)?.spec;
    widgets.value = widgets.value.map((one) => (one.id === of ? { ...one, spec } : one));
    delete wrong.value[of];
    if (selected.value !== of) selected.value = of;
    const shows = (one?: Spec): string => JSON.stringify(plain({ ...one, title: null }));
    if (shows(old) === shows(spec)) return; // only its title
    settling = nextTick(() => askOffer(true));
}
function remember(
    dimension: string,
    values: { id: string; label: string; deleted: boolean }[],
): void {
    names.value = {
        ...names.value,
        [dimension]: {
            ...names.value[dimension],
            ...Object.fromEntries(
                values.map((one) => [one.id, { label: one.label, deleted: one.deleted }]),
            ),
        },
    };
}

// ── widgets ──
const title = (widget: Widget): string => {
    if (widget.spec.title) return widget.spec.title;
    const labels = widget.spec.metrics.flatMap((key) => {
        const label =
            dictionary.value.get(key)?.label ??
            panels.value[widget.id]?.metrics?.find((head) => head.key === key)?.label;
        return label ? [label] : [];
    });
    if (labels.length > 3)
        return say('canvas.title_more', {
            names: labels.slice(0, 2).join(', '),
            count: labels.length - 2,
        });
    return labels.length ? labels.join(', ') : say(`type.${widget.spec.type}`);
};
const TYPES = [
    'kpi_card',
    'line',
    'bar',
    'pie',
    'heatmap',
    'table',
    'leaderboard',
    'activity_feed',
];
const liveTypes = Object.entries(grid.types)
    .filter(([, rule]) => rule.tier === 'realtime')
    .map(([type]) => type);
const full = computed(() => widgets.value.length >= grid.widgets);
const isLive = (widget: Widget): boolean =>
    widget.spec.type === 'activity_feed' ||
    dictionary.value.get(widget.spec.metrics[0] ?? '')?.tier === 'realtime' ||
    panels.value[widget.id]?.state === 'live';
const isOld = (widget: Widget): boolean =>
    panels.value[widget.id]?.faults?.some((one) => one.code === 'metric_deprecated') === true;

const canvas = ref<InstanceType<typeof BoardCanvas> | null>(null);
const status = ref('');
const adding = ref(false);

function fresh(): string {
    for (let n = widgets.value.length + 1; ; n++)
        if (!widgets.value.some((one) => one.id === `w${n}`)) return `w${n}`;
}
function add(type: string, at?: Place): void {
    if (full.value) return;
    const [w, h] = grid.sizes[type]?.start ?? [3, 2];
    const widget: Widget = {
        id: fresh(),
        ...(at ?? freePlace(widgets.value, w, h)),
        spec: { type: type as PanelType, metrics: [] },
    };
    widgets.value = settle([...widgets.value, widget], widget.id);
    selected.value = widget.id;
    status.value = say('palette.added', { type: say(`type.${type}`) });
    adding.value = false;
    if (type === 'activity_feed') load([widget.id]);
    void nextTick(() =>
        document
            .querySelector(`.rb-canvas [data-widget="${widget.id}"]`)
            ?.scrollIntoView({ block: 'nearest' }),
    );
}
const coming = ref('');
function carry(type: string, event: PointerEvent): void {
    coming.value = type;
    canvas.value?.hover(type, event.clientX, event.clientY);
    const move = (at: PointerEvent): void => canvas.value?.hover(type, at.clientX, at.clientY);
    const drop = (): void => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', drop);
        window.removeEventListener('pointercancel', drop);
        coming.value = '';
        canvas.value?.letGo(type);
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', drop);
    window.addEventListener('pointercancel', drop);
}
const current = computed(() => widgets.value.find((one) => one.id === selected.value) ?? null);
const least = (type: string): [number, number] => grid.sizes[type]?.min ?? [2, 2];
function moveTo(place: Partial<Place>): void {
    if (!current.value) return;
    const { id: of, spec } = current.value;
    widgets.value = put(widgets.value, of, place, least(spec.type));
    const now = current.value;
    if (now) canvas.value?.tell(widgets.value, now);
}
function stepTo(direction: -1 | 1): void {
    if (!current.value) return;
    widgets.value = step(widgets.value, current.value.id, direction);
    const now = current.value;
    if (now) canvas.value?.tell(widgets.value, now);
}

// ── questions before something is taken away ──
const removing = ref<Widget | null>(null);
function remove(of: string): void {
    removing.value = widgets.value.find((one) => one.id === of) ?? null;
}
const shared = computed(() => (sharing.value === 'private' ? 0 : (health.value?.people ?? 0)));
const removeText = computed(() =>
    shared.value === 0
        ? say('ask.remove_plain')
        : say(shared.value === 1 ? 'ask.remove_shared_one' : 'ask.remove_shared', {
              board: saved.value.name,
              people: shared.value,
          }),
);
function removeNow(): void {
    const gone = removing.value?.id;
    removing.value = null;
    if (selected.value === gone) selected.value = null;
    widgets.value = settle(widgets.value.filter((one) => one.id !== gone));
}
const dropping = ref(false);
function restore(): void {
    dropping.value = false;
    selected.value = null;
    wrong.value = {};
    saveError.value = null;
    if (id.value === null) {
        window.location.assign('/reports/dashboards');
        return;
    }
    name.value = saved.value.name;
    widgets.value = copyOf(saved.value.widgets);
    ask.value = { ...opening.value };
    building.value = false;
    load();
}
function startBuilding(): void {
    ask.value = { ...opening.value };
    as.value = '';
    building.value = true;
    void readDictionary();
    load();
}
function stopBuilding(): void {
    if (dirty.value) dropping.value = true;
    else {
        selected.value = null;
        building.value = false;
        load();
    }
}

// ── save ──
const saving = ref(false);
const saveError = ref<Refusal | null>(null);
const nameError = ref(false);
const nameInput = ref<HTMLInputElement | null>(null);

async function save(): Promise<boolean> {
    if (saving.value) return false;
    nameError.value = name.value.trim() === '';
    if (nameError.value) {
        nameInput.value?.focus();
        return false;
    }
    saving.value = true;
    saveError.value = null;
    wrong.value = {};
    await settling;
    // What is sent is what will be stored: a change made while the answer is on its way stays a change.
    const typed = name.value;
    const sent = {
        name: typed.trim(),
        widgets: copyOf(widgets.value),
        ask: { ...ask.value },
    };
    const body = { ...sent, ask: askBody(sent.ask), version: version.value };
    const answer =
        id.value === null
            ? await call<{ id: string; version?: number }>('POST', '/reports/dashboards', body)
            : await call<{ id: string; version?: number }>(
                  'PUT',
                  `/reports/dashboards/${id.value}`,
                  body,
              );
    saving.value = false;
    if (!answer.ok) {
        saveError.value = answer.refusal;
        wrong.value = answer.refusal.widgets ?? {};
        const first = Object.keys(wrong.value)[0];
        if (first) selected.value = first;
        return false;
    }
    const isNew = id.value === null;
    id.value = answer.data.id;
    version.value = answer.data.version ?? 1;
    saved.value = { name: sent.name, widgets: sent.widgets };
    opening.value = sent.ask;
    if (name.value === typed) name.value = sent.name;
    status.value = say('page.saved');
    if (isNew) {
        // The address of what was just made, without drawing the page again.
        window.history.replaceState(
            window.history.state,
            '',
            `/reports/dashboards/${answer.data.id}?edit=1`,
        );
    }
    void renewHealth();
    return true;
}
async function renewHealth(): Promise<void> {
    if (sharing.value === 'private' || !may('reports.dashboards.share')) return;
    const answer = await call<{ audience: Audience }>('POST', '/reports/dashboards/audience', {
        sharing: sharing.value,
        team_ids: teamIds.value,
        widgets: saved.value.widgets,
    });
    if (answer.ok) health.value = answer.data.audience;
}
async function saveCopy(): Promise<void> {
    const answer = await call<{ id: string }>('POST', '/reports/dashboards', {
        name: say('page.copy_of', { name: name.value.trim() }).slice(0, 120),
        widgets: widgets.value,
        ask: askBody(ask.value),
    });
    if (answer.ok) go(`/reports/dashboards/${answer.data.id}?edit=1`);
    else saveError.value = answer.refusal;
}
const saveText = computed(() =>
    saveError.value
        ? sentence(saveError.value, say('page.load_failed'), say('page.signed_out'))
        : '',
);

// ── sharing ──
const sharingOpen = ref(false);
const exporting = ref<{ target: Target; ask: Ask } | null>(null);
const exportOpen = ref(false);
function sendOut(target: Target, what: Ask): void {
    exporting.value = { target, ask: { ...what } };
    exportOpen.value = true;
}

const shareBusy = ref(false);
const shareError = ref('');
async function share(next: BoardData['sharing'], ids: string[]): Promise<void> {
    if (id.value === null) return;
    shareBusy.value = true;
    shareError.value = '';
    const answer = await call<{ version: number }>(
        'PUT',
        `/reports/dashboards/${id.value}/sharing`,
        { version: version.value, sharing: next, team_ids: ids },
    );
    shareBusy.value = false;
    if (!answer.ok) {
        shareError.value = sentence(
            answer.refusal,
            say('page.load_failed'),
            say('page.signed_out'),
        );
        return;
    }
    version.value = answer.data.version;
    sharing.value = next;
    teamIds.value = ids;
    health.value = null;
    sharingOpen.value = false;
    status.value = say('share.done');
    void renewHealth();
}
const sharedWith = computed(() => {
    if (sharing.value !== 'team') return say(`sharing.${sharing.value}`);
    const known = (props.teams ?? []).filter((team) => teamIds.value.includes(team.id));
    return known.length
        ? say('sharing.team', { teams: known.map((team) => team.name).join(', ') })
        : say('sharing.team_none');
});
const warnings = computed(() => {
    const seen = health.value;
    if (!seen || building.value) return [];
    const line = (kind: 'shut_out' | 'partly'): string[] =>
        seen[kind] === 0
            ? []
            : [
                  say(seen[kind] === 1 ? `health.${kind}_one` : `health.${kind}`, {
                      count: seen[kind],
                      people: seen.people,
                  }),
              ];
    return [...line('shut_out'), ...line('partly')];
});

// ── the wall ──
const tvOpen = ref(false);

// ── the list behind a number ──
const list = ref<ListState | null>(null);
function drill(payload: Drill, of: string): void {
    if (panels.value[of]?.state === 'live') return go('/reports/live'); // what it counts stands there, and changes there
    const head = panels.value[of]?.metrics?.find((one) => one.key === payload.metric);
    list.value = openList(of, payload, head !== undefined && head.formula.per !== null);
}
const listAsk = computed<Ask>(() => ({
    ...ask.value,
    from: range.value?.from ?? ask.value.from,
    to: range.value?.to ?? ask.value.to,
    filters: narrow(
        ask.value.filters,
        widgets.value.find((one) => one.id === list.value?.panel)?.spec.filters ?? {},
    ),
}));
function half(side: Side | null): void {
    if (list.value) list.value = { ...list.value, side };
}

// ── leaving with changes that are not saved (B5-H13) ──
const leaving = ref<string | null>(null);
let free = false;
function go(href: string): void {
    free = true;
    window.location.assign(href);
}
function onUnload(event: BeforeUnloadEvent): void {
    if (dirty.value && !free) event.preventDefault();
}
/** Links of the page: our own question, with "Save and leave" in it. The browser asks its own on everything else. */
function onLink(event: MouseEvent): void {
    if (!dirty.value || event.defaultPrevented || event.button !== 0) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!(link instanceof HTMLAnchorElement) || link.target === '_blank') return;
    if (link.getAttribute('href')?.startsWith('#')) return;
    event.preventDefault();
    event.stopPropagation();
    leaving.value = link.href;
}
const leaveText = computed(() => {
    const { added, removed, moved, changed } = diff.value;
    const what = [
        added ? say('ask.leave_added', { count: added }) : '',
        removed ? say('ask.leave_removed', { count: removed }) : '',
        moved ? say('ask.leave_moved', { count: moved }) : '',
        changed ? say('ask.leave_changed', { count: changed }) : '',
        boardChanged.value ? say('ask.leave_board') : '',
    ].filter(Boolean);
    return say('ask.leave_text', { what: what.join(' ') });
});
async function saveAndLeave(): Promise<void> {
    const to = leaving.value;
    if (await save()) go(to ?? '/reports/dashboards');
    else leaving.value = null;
}
const offVisit = router.on('before', (event) => {
    if (!dirty.value || free) return true;
    leaving.value = event.detail.visit.url.href;
    return false;
});

// ── the inspector as a layer on a phone ──
const sheet = ref<HTMLElement | null>(null);
const sheetOpen = computed(() => building.value && phone.value && current.value !== null);
useDialog(sheetOpen, sheet, () => {
    if (removing.value === null) selected.value = null;
});
const addBox = ref<HTMLElement | null>(null);
useDialog(adding, addBox, () => (adding.value = false));

onMounted(() => {
    wide.addEventListener('change', onWidth);
    window.addEventListener('beforeunload', onUnload);
    document.addEventListener('click', onLink, true);
    if (props.restricted) return;
    if (building.value) void readDictionary();
    load();
});
onBeforeUnmount(() => {
    offVisit();
    wide.removeEventListener('change', onWidth);
    window.removeEventListener('beforeunload', onUnload);
    document.removeEventListener('click', onLink, true);
});

const heading = computed(() => name.value.trim() || say('page.new'));
const trusted = computed(() => trust.value as Health | null);
</script>

<template>
    <!-- EC-05: the placeholder. No number, no old picture. -->
    <main v-if="restricted" class="rb-shut" data-testid="board-restricted">
        <span class="rb-lock" aria-hidden="true">🔒</span>
        <h1>{{ say('restricted.title') }}</h1>
        <p>{{ say('restricted.text', { name: restricted.name, owner: restricted.owner }) }}</p>
        <p class="rb-hint">{{ say('restricted.hint') }}</p>
        <a href="/" class="rp-btn">{{ say('restricted.back') }}</a>
    </main>

    <ReportShell
        v-else
        :copy="pages"
        :active="id ? `dashboard:${id}` : 'dashboards'"
        :title="heading"
        :class="{ 'is-building': building }"
    >
        <template #sub>
            <span class="rb-pills">
                <label v-if="building" class="rb-name">
                    <span class="sr-only">{{ say('page.name') }}</span>
                    <input
                        ref="nameInput"
                        v-model="name"
                        type="text"
                        maxlength="120"
                        :placeholder="say('page.name')"
                        :aria-invalid="nameError"
                        data-testid="board-name"
                        @input="nameError = false"
                    />
                </label>
                <span class="rb-badge" data-testid="board-sharing">{{
                    given.mine ? sharedWith : say('sharing.from', { name: given.owner })
                }}</span>
                <span v-if="dirty" class="rb-badge is-warn" data-testid="board-dirty">{{
                    say('page.unsaved')
                }}</span>
                <TrustBadge
                    v-if="trusted && !building"
                    :health="trusted"
                    :timezone="timezone"
                    :copy="pages"
                />
            </span>
        </template>
        <template #actions>
            <label v-if="roles?.length" class="rb-as">
                <span>{{ say('page.view_as') }}</span>
                <select v-model="as" data-testid="view-as">
                    <option value="">{{ say('page.me') }}</option>
                    <option v-for="one in roles" :key="one.id" :value="one.id">
                        {{ one.name }}
                    </option>
                </select>
            </label>
            <template v-if="building">
                <button
                    type="button"
                    class="rp-btn"
                    data-testid="board-discard"
                    @click="stopBuilding"
                >
                    {{ say(dirty ? 'page.discard' : 'page.done') }}
                </button>
                <button
                    type="button"
                    class="rp-btn p"
                    :disabled="saving || !dirty"
                    data-testid="board-save"
                    @click="save"
                >
                    {{ say(saving ? 'page.saving' : 'page.save') }}
                </button>
            </template>
            <template v-else>
                <button
                    v-if="id && exports && may('reports.export')"
                    type="button"
                    class="rp-btn"
                    data-testid="board-export"
                    @click="sendOut({ kind: 'dashboard', key: id }, ask)"
                >
                    {{ say('page.export') }}
                </button>
                <button
                    v-if="given.mine && may('reports.dashboards.share')"
                    type="button"
                    class="rp-btn"
                    data-testid="board-share"
                    @click="sharingOpen = true"
                >
                    {{ say('page.share') }}
                </button>
                <button
                    v-if="may('reports.dashboards.create')"
                    type="button"
                    class="rp-btn"
                    data-testid="board-tv"
                    @click="tvOpen = true"
                >
                    {{ say('page.tv') }}
                </button>
                <button
                    v-if="canBuild"
                    type="button"
                    class="rp-btn p"
                    data-testid="board-edit"
                    @click="startBuilding"
                >
                    {{ say('page.edit') }}
                </button>
            </template>
        </template>

        <template #bar>
            <div class="rb-bar">
                <PopBox :label="pageSay('range.label')" :width="280">
                    <template #button="{ open, toggle }">
                        <button
                            type="button"
                            class="rp-btn"
                            :aria-expanded="open"
                            data-testid="board-range"
                            @click="toggle"
                        >
                            {{ pageSay(`range.${ask.preset}`) }}
                            <span class="rb-hint">{{ rangeText }}</span>
                            <span aria-hidden="true">▾</span>
                        </button>
                    </template>
                    <template #default="{ close }">
                        <RangeChoice
                            :range="ask"
                            :presets="presets ?? []"
                            grain="day"
                            :say="pageSay"
                            @choose="
                                (next: Range) => {
                                    choose(next);
                                    close();
                                }
                            "
                        />
                    </template>
                </PopBox>
                <label class="rb-as">
                    <span>{{ say('page.compare') }}</span>
                    <select
                        :value="ask.compare"
                        data-testid="board-compare"
                        @change="compare(($event.target as HTMLSelectElement).value as Compare)"
                    >
                        <option value="none">{{ say('page.compare_own') }}</option>
                        <option value="previous">{{ pageSay('compare.previous') }}</option>
                        <option value="year">{{ pageSay('compare.year') }}</option>
                    </select>
                </label>
                <button
                    v-if="!building"
                    type="button"
                    class="rp-btn"
                    data-testid="board-reload"
                    @click="load()"
                >
                    {{ say('page.refresh') }}
                </button>
                <span v-if="building" class="rb-hint">{{ say('page.opens_with') }}</span>
            </div>
        </template>

        <p class="sr-only" aria-live="polite">{{ status }}</p>
        <p v-if="nameError" class="rb-note is-bad" role="alert">{{ say('page.name_empty') }}</p>
        <div
            v-if="saveError?.reason === 'conflict'"
            class="rb-note is-warn"
            role="alert"
            data-testid="board-conflict"
        >
            <strong>{{ say('page.conflict') }}</strong>
            <span>{{ say('page.conflict_text') }}</span>
            <span class="rb-row">
                <button type="button" class="rp-btn" @click="go(`/reports/dashboards/${id}`)">
                    {{ say('page.conflict_reload') }}
                </button>
                <button type="button" class="rp-btn p" @click="saveCopy">
                    {{ say('page.conflict_copy') }}
                </button>
            </span>
        </div>
        <p v-else-if="saveText" class="rb-note is-bad" role="alert" data-testid="save-error">
            <strong>{{ say('page.not_saved') }}</strong> {{ saveText }}
        </p>
        <p v-if="loadError" class="rb-note is-bad" role="alert">
            {{ loadError }}
            <button type="button" class="rp-btn" @click="load()">{{ say('page.retry') }}</button>
        </p>
        <div v-if="as" class="rb-note" role="status" data-testid="as-note">
            <span>{{ say('page.as_note', { role }) }}</span>
            <strong v-if="settledPanels">{{
                locked === 0
                    ? say('page.as_hidden_none')
                    : say(locked === 1 ? 'page.as_hidden_one' : 'page.as_hidden', {
                          count: locked,
                          all: widgets.length,
                      })
            }}</strong>
        </div>
        <div v-if="warnings.length" class="rb-note is-warn" data-testid="board-health">
            <strong><span aria-hidden="true">▲</span> {{ say('health.title') }}</strong>
            <span v-for="line in warnings" :key="line">{{ line }}</span>
        </div>

        <div v-if="building" class="rb-build" :class="{ 'is-phone': phone }">
            <WidgetPalette
                v-if="!phone"
                :types="TYPES"
                :live="liveTypes"
                :full="full"
                :max="grid.widgets"
                :say="say"
                @add="add"
                @drag="carry"
            />
            <PhoneBoard
                v-if="phone && widgets.length"
                :widgets="widgets"
                :live="isLive"
                :old="isOld"
                :wrong="wrong"
                :title="title"
                :say="say"
                @select="selected = $event"
                @move="(of, direction) => (widgets = reorder(widgets, of, direction))"
                @add="adding = true"
            />
            <div v-else class="rb-stage" @pointerdown.self="selected = null">
                <!-- H16: an empty board says how to begin -->
                <div v-if="widgets.length === 0" class="rb-empty" data-testid="board-empty">
                    <h2>{{ say('canvas.empty') }}</h2>
                    <p>{{ say(phone ? 'canvas.empty_phone' : 'canvas.empty_text') }}</p>
                    <div class="rb-row">
                        <button
                            type="button"
                            class="rp-btn p"
                            data-testid="add-first"
                            @click="add('kpi_card')"
                        >
                            {{ say('canvas.first') }}
                        </button>
                        <a
                            v-for="one in starters ?? []"
                            :key="one.key"
                            class="rp-btn"
                            :href="`/reports/dashboards/new?from=${one.key}`"
                            >{{ one.name }}</a
                        >
                        <button
                            v-if="phone"
                            type="button"
                            class="rp-btn"
                            data-testid="phone-add"
                            @click="adding = true"
                        >
                            {{ say('palette.add') }}
                        </button>
                    </div>
                </div>
                <BoardCanvas
                    v-if="!phone"
                    ref="canvas"
                    :widgets="widgets"
                    :panels="panels"
                    :wrong="wrong"
                    building
                    :selected="selected"
                    :grid="grid"
                    :dictionary="dictionary"
                    :charts="charts"
                    :timezone="timezone"
                    :title="title"
                    :say="say"
                    @select="selected = $event"
                    @change="widgets = $event"
                    @spec="changeSpec"
                    @remove="remove"
                    @drop="add"
                    @retry="load([$event])"
                />
            </div>
            <aside v-if="!phone" class="rb-side" :aria-label="say('inspect.title')">
                <WidgetInspector
                    v-if="current"
                    :key="current.id"
                    :widget="current"
                    :widgets="widgets"
                    :offer="offer"
                    :failed="offerFailed"
                    :dictionary="dictionary"
                    :names="names"
                    :grid="grid"
                    :faults="wrong[current.id] ?? []"
                    :phone="false"
                    :say="say"
                    :pages="pageSay"
                    @spec="changeSpec(current.id, $event)"
                    @place="moveTo"
                    @step="stepTo"
                    @named="remember"
                    @remove="remove(current.id)"
                    @close="selected = null"
                    @retry="askOffer(false)"
                />
                <p v-else class="rb-hint rb-side-none">{{ say('inspect.none') }}</p>
            </aside>
        </div>

        <template v-else>
            <div v-if="widgets.length === 0" class="rb-empty" data-testid="board-empty">
                <h2>{{ say('page.empty') }}</h2>
                <button v-if="canBuild" type="button" class="rp-btn p" @click="startBuilding">
                    {{ say('page.edit') }}
                </button>
            </div>
            <BoardCanvas
                v-else
                :phone="phone"
                :widgets="widgets"
                :panels="panels"
                :wrong="{}"
                :building="false"
                :selected="null"
                :grid="grid"
                :dictionary="dictionary"
                :charts="charts"
                :timezone="timezone"
                :title="title"
                :say="say"
                :floor="may('reports.supervisor.live')"
                @drill="drill"
                @retry="load([$event])"
            />
        </template>

        <!-- the phone's inspector and palette: full layers over the list -->
        <Teleport to="body">
            <div v-if="sheetOpen && current" class="rp-veil rb-sheet-veil">
                <div
                    ref="sheet"
                    class="rb-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-label="say('inspect.title')"
                    tabindex="-1"
                    data-testid="inspector-sheet"
                >
                    <WidgetInspector
                        :key="current.id"
                        :widget="current"
                        :widgets="widgets"
                        :offer="offer"
                        :failed="offerFailed"
                        :dictionary="dictionary"
                        :names="names"
                        :grid="grid"
                        :faults="wrong[current.id] ?? []"
                        phone
                        :say="say"
                        :pages="pageSay"
                        @spec="changeSpec(current.id, $event)"
                        @place="moveTo"
                        @step="stepTo"
                        @named="remember"
                        @remove="remove(current.id)"
                        @close="selected = null"
                        @retry="askOffer(false)"
                    />
                </div>
            </div>
            <div v-if="adding" class="rp-veil rb-sheet-veil" @click.self="adding = false">
                <div
                    ref="addBox"
                    class="rb-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-label="say('palette.add')"
                    tabindex="-1"
                >
                    <WidgetPalette
                        :types="TYPES"
                        :live="liveTypes"
                        :full="full"
                        :max="grid.widgets"
                        phone
                        :say="say"
                        @add="add"
                        @close="adding = false"
                    />
                </div>
            </div>
        </Teleport>

        <ShareDialog
            v-if="sharingOpen"
            :sharing="sharing"
            :team-ids="teamIds"
            :teams="teams ?? []"
            :widgets="saved.widgets"
            :dirty="dirty"
            :busy="shareBusy"
            :error="shareError"
            :title="title"
            :say="say"
            @share="share"
            @close="sharingOpen = false"
        />
        <TvDialog
            v-if="tvOpen && id"
            :board-id="id"
            :name="saved.name"
            :widgets="saved.widgets"
            :tv="tv"
            :version="version"
            :mine="given.mine"
            :walls="walls"
            :choices="
                tvChoices ?? { rotation: [20], refresh: [30], life: [30], pages: 12, rows: 8 }
            "
            :ask="opening"
            :charts="charts"
            :timezone="timezone"
            :title="title"
            :copy="copy"
            :say="say"
            @close="tvOpen = false"
            @walls="walls = $event"
            @applied="
                (next, now) => {
                    tv = next;
                    version = now;
                }
            "
        />
        <ListBehind
            :state="list"
            :panel="list ? (panels[list.panel] ?? null) : null"
            :page="listAsk"
            :timezone="timezone"
            :can-export="exports !== undefined && may('reports.export')"
            :say="pageSay"
            :name-of="(dimension: string) => pageSay(`filter.dim.${dimension}`)"
            @close="list = null"
            @widen="list = $event"
            @half="half"
            @export="(one) => sendOut({ kind: 'list', key: one.metric, side: one.side }, one.ask)"
        />

        <ConfirmBox
            v-if="removing"
            :title="say('ask.remove_title', { name: title(removing) })"
            :text="removeText"
            :note="say('ask.remove_note')"
            :badge="shared ? say('ask.others') : ''"
            :verb="say('ask.remove')"
            :cancel="say('ask.cancel')"
            @yes="removeNow"
            @no="removing = null"
        />
        <ConfirmBox
            v-if="dropping"
            :title="say('ask.discard_title')"
            :text="leaveText"
            :verb="say('ask.discard')"
            :cancel="say('ask.leave_stay')"
            @yes="restore"
            @no="dropping = false"
        />
        <ConfirmBox
            v-if="leaving"
            :title="say('ask.leave_title')"
            :text="leaveText"
            :verb="say('ask.leave_save')"
            :cancel="say('ask.leave_stay')"
            :busy="saving"
            @yes="saveAndLeave"
            @no="leaving = null"
        >
            <button
                type="button"
                class="rp-btn"
                data-testid="board-leave-drop"
                @click="go(leaving ?? '/reports/dashboards')"
            >
                {{ say('ask.leave_drop') }}
            </button>
        </ConfirmBox>
        <!-- stays after it is closed: the file is made while the board is used (B5-I13) -->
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
