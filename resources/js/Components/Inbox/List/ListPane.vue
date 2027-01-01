<script setup lang="ts">
// R2's contents (S07 step 9): header with the FR-12 total + FR-10 sort
// override (persisted per view via prefs.sort_overrides), the FR-11 live
// list (pointer-hold + the "list updated — resort" affordance + §13 polite
// announcements), FR-12 cursor "load more" + scroll restoration (the pane
// remembers scrollTop per view in sessionStorage and restores it on
// back-navigation), FR-13 selection with shift-range and the T-05
// "select all in view" mint, EC-02's tray, EC-09's queue-removed toast.
//
// TEST HOOK: window.__inboxList drives SCRIPTED DELTA STREAMS (AC-03's
// wording) and the EC-09 removal — the same store methods the realtime
// consumer calls; the harness scripts what Reverb will feed.
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { runCommand } from '../../../lib/commands';
import { customerLabel } from '../../../lib/customerLabel';
import { moduleOn } from '../../../lib/modules';
import { useInboxConnection } from '../../../stores/inbox/connection';
import { useInboxPrefs } from '../../../stores/inbox/prefs';
import { useLiveList, type ListRow } from '../../../stores/inbox/liveList';
import BulkBar from './BulkBar.vue';
import FilterBar from './FilterBar.vue';
import MobileActionsSheet from './MobileActionsSheet.vue';
import Row from './Row.vue';

const props = defineProps<{
    mergeAllowed?: boolean;
    // D13 (step 14): the drawn My-Open empty state names how many sit in
    // Unassigned — the rail's own count, passed through.
    unassignedCount?: number | null;
    view: string;
    mobile?: boolean;
    userId?: string;
    can?: {
        assignSelf: boolean;
        assign: boolean;
        statusChange: boolean;
        priority: boolean;
        tags?: boolean;
        close?: boolean;
    };
    t: {
        list: Record<string, string>;
        row: Record<string, string>;
        bulk: Record<string, string>;
        filter_bar: Record<string, string>;
        mobile: Record<string, string>;
    };
}>();

const emit = defineEmits<{
    (e: 'merge-selection'): void;
    (
        e: 'open-ticket',
        payload: { ticketId: string; conversationId: string; number: number | string | null },
    ): void;
    (e: 'fallback-view'): void;
    // D13: the empty queue's affordance (the workspace owns the claim).
    (e: 'claim-next'): void;
    // Unit D: the drawn bulk actions — the workspace owns params + confirm
    // + execution (C15/C16); the bar only names the verb.
    (e: 'bulk-action', kind: 'assign' | 'tag' | 'priority' | 'close'): void;
}>();

const list = useLiveList();
const prefs = useInboxPrefs();
const connection = useInboxConnection();

const loading = ref(false);
// D13 (step 14): a failed page fetch is SAID, not swallowed — and the rows
// already rendered are the cached truth ("nothing was lost").
const loadError = ref(false);
const announcement = ref('');
const lastSelectedId = ref<string | null>(null);
const scroller = ref<HTMLElement | null>(null);

function listParams(): URLSearchParams {
    // FR-06 (step 12): a 'saved:{id}' key renders the saved view through
    // the same door — the ?saved= branch ListController shipped at step 9.
    const params = props.view.startsWith('saved:')
        ? new URLSearchParams({ saved: props.view.slice(6) })
        : new URLSearchParams({ view: props.view });
    // FR-24: the bar's filters compose WITHIN the view (the server ANDs).
    if (activeFilters.value) {
        params.set('filters', JSON.stringify(activeFilters.value));
    }
    if (currentSort.value) {
        params.set('sort', currentSort.value);
    }
    return params;
}

type ListPage = { rows: ListRow[]; next_cursor: string | null; total: number };

/** T-02: deltas describe a system view in the server's own order — nothing else. */
function isPlain(): boolean {
    return !props.view.includes(':') && !currentSort.value && activeFilters.value === null;
}

// The list lives in the store: an answer for a pane that is gone must not reach it.
let closed = false;
onBeforeUnmount(() => (closed = true));

/**
 * Something changed on the server: lay its answer over the loaded rows. No spinner, no
 * scroll, no error card — a failed one leaves the list as it was, and the next one heals it.
 */
async function refreshQuietly(): Promise<void> {
    const params = listParams();
    const asked = params.toString();
    if (list.about !== asked || loadError.value) {
        await fetchPage(null);
        return;
    }
    params.set('limit', String(Math.min(100, Math.max(50, list.order.length))));
    const question = list.ask(asked);
    const response = await fetch('/inbox/list?' + params.toString(), {
        headers: { Accept: 'application/json' },
    }).catch(() => null);
    const page = response?.ok ? ((await response.json()) as ListPage) : null;
    // Another view, filter or sort meanwhile, or a newer answer: this one is about a list
    // nobody sees.
    if (closed || listParams().toString() !== asked || list.isLate(question)) return;
    if (response?.status === 404 && props.view.startsWith('queue:')) {
        list.removedViewToast = true; // EC-09
        return;
    }
    if (page === null) return;
    // The list grew meanwhile: this answer does not know the new part. Ask for all of it.
    if (question.pages !== list.pages) return refreshQuietly();
    list.reconcile(props.view, page.rows, page.total, page.next_cursor, question);
}

let latestFetch = 0;
let moreAsked: string | null = null;
async function fetchPage(cursor: string | null): Promise<void> {
    // "Load more" under a list that is not the one asked for (yet): begin that one.
    if (list.about !== listParams().toString()) cursor = null;
    if (cursor !== null && cursor === moreAsked) return; // a second click: that page is coming
    moreAsked = cursor;
    const mine = ++latestFetch;
    loading.value = true;
    const heard = connection.deltasHeard;
    const asked = listParams().toString();
    const outdated = (): boolean => closed || listParams().toString() !== asked;
    const question = list.ask(asked);
    try {
        const params = listParams();
        if (cursor) {
            params.set('cursor', cursor);
        }
        const response = await fetch('/inbox/list?' + params.toString(), {
            headers: { Accept: 'application/json' },
        });
        const body = response.ok ? ((await response.json()) as ListPage) : null;
        // Another view, filter or sort meanwhile: a later question is on its way, and this
        // answer would show the old view's tickets under the new view's name.
        if (outdated()) return;
        if (cursor === null && list.isLate(question)) return;
        if (cursor !== null && !list.continues(question, cursor)) {
            // The list began anew: its own button is there. Or only its end moved: ask from there.
            if (question.list === list.begun && list.nextCursor) await fetchPage(list.nextCursor);
            return;
        }
        if (body === null) {
            // S11 step 11a (Doc 07 EC-09 / Doc 11 EC-07): a queue view answering 404 is GONE —
            // membership ended (pull-in expiry, removal, queue deleted). The drawn toast +
            // fall-back machinery handles it; an error state would misname a legitimate vanish.
            if (response.status === 404 && props.view.startsWith('queue:')) {
                // Directly: on a FRESH click the store's viewKey is still the previous view,
                // so onViewRemoved's key guard would no-op; the vanish is real either way.
                list.removedViewToast = true;
                return;
            }
            loadError.value = true;
            return;
        }
        loadError.value = false;
        if (cursor) {
            list.appendPage(body.rows, body.next_cursor, question);
        } else {
            list.hydrate(props.view, body.rows, body.total, body.next_cursor, isPlain(), question);
            requestAnimationFrame(restoreScroll); // after the rows paint
        }
        // Something changed while this answer was on its way: it may not know it yet. (Of a
        // list longer than a hundred a refresh knows the beginning only.)
        if (heard !== connection.deltasHeard && (cursor === null || list.order.length <= 100)) {
            void refreshQuietly();
        }
    } finally {
        if (cursor !== null && moreAsked === cursor) moreAsked = null;
        if (mine === latestFetch) loading.value = false; // else a later one is still under way
    }
}

// FR-24: the in-view filter bar's state — per pane, reset on view change.
const activeFilters = ref<Record<string, unknown> | null>(null);
function onFilters(filters: Record<string, unknown> | null): void {
    activeFilters.value = filters;
    void fetchPage(null);
}

// FR-10: the override persists per view (prefs.sort_overrides — FR-08's blob).
const currentSort = ref<string>(prefs.sortOverrides[props.view] ?? '');
function setSort(sort: string): void {
    currentSort.value = sort;
    prefs.setSortOverride(props.view, sort);
    void fetchPage(null);
}

// FR-12: scroll restoration on back-navigation — position kept per view.
function rememberScroll(): void {
    if (scroller.value) {
        sessionStorage.setItem('inbox-scroll-' + props.view, String(scroller.value.scrollTop));
    }
}
function restoreScroll(): void {
    const saved = sessionStorage.getItem('inbox-scroll-' + props.view);
    if (saved && scroller.value) {
        scroller.value.scrollTop = Number(saved);
    }
}

function onToggleSelect(id: string, shiftKey: boolean): void {
    if (shiftKey && lastSelectedId.value) {
        list.rangeSelect(lastSelectedId.value, id);
    } else {
        list.toggleSelect(id);
    }
    lastSelectedId.value = id;
}

async function selectAllInView(): Promise<void> {
    // Every change of the selection makes a new array, so the same three mean: nothing changed.
    const asked = [props.view, activeFilters.value, list.selected];
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    const response = await fetch('/inbox/selections', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf?.[1] ? decodeURIComponent(xsrf[1]) : '',
        },
        body: JSON.stringify({ view_key: props.view, filters: activeFilters.value ?? {} }),
    });
    if (response.ok) {
        const body = (await response.json()) as {
            id: string;
            count: number;
            open_windows: number;
        };
        if ([props.view, activeFilters.value, list.selected].some((now, i) => now !== asked[i])) {
            return; // a late answer: the person has moved on
        }
        list.selectionToken = body; // the SERVER count is the shown truth
        list.selected = [...list.order];
    }
}

// §13: batched changes announce politely, focus is never stolen.
watch(
    () => list.pendingChanges,
    (count) => {
        if (count > 0) {
            announcement.value = (props.t.list.updated_announcement ?? '').replace(
                ':count',
                String(count),
            );
        }
    },
);

// Rail navigation: a new view refetches from the top (its own remembered
// scroll restores via sessionStorage on the next mount of that view).
watch(
    () => props.view,
    (next, previous) => {
        // Remember the OUTGOING view's position before the refetch swaps rows.
        if (scroller.value && previous) {
            sessionStorage.setItem('inbox-scroll-' + previous, String(scroller.value.scrollTop));
        }
        currentSort.value = prefs.sortOverrides[props.view] ?? '';
        activeFilters.value = null; // FR-24: filters are per-view, not sticky
        void fetchPage(null);
    },
);

// FR-29/T-07 (step 13): sync reconciliation and FS-05 recovery refetch the
// active view through the same door — the client applies server truth by
// refetch (T-02's full-row-fetch idiom), never by re-deriving projector
// semantics locally.
watch(
    () => connection.viewRefetchTick,
    () => void fetchPage(null),
);

watch(
    () => [connection.viewLiveTick, list.askAgainTick],
    () => void refreshQuietly(),
);

// EC-09: the current view vanished — toast + fall back to My Open.
watch(
    () => list.removedViewToast,
    (removed) => {
        if (removed) {
            setTimeout(() => {
                list.removedViewToast = false;
                emit('fallback-view');
            }, 2500);
        }
    },
);

onMounted(() => {
    void fetchPage(null);
    // Vue's unmount hooks do not fire on a browser unload — pagehide is the
    // moment back-navigation restoration depends on.
    window.addEventListener('pagehide', rememberScroll);
    // The scripted-stream hook (AC-03): what Reverb will feed in production,
    // the spec feeds here — SAME store entry points.
    (window as unknown as Record<string, unknown>).__inboxList = {
        applyDelta: (delta: Parameters<typeof list.applyDelta>[0]) => list.applyDelta(delta),
        applyLive: (delta: Parameters<typeof list.applyLive>[0]) => list.applyLive(delta),
        heard: () => connection.deltasHeard,
        viewRemoved: (viewKey: string) => list.onViewRemoved(viewKey),
        flush: () => list.flushResort(),
        state: () => ({
            order: [...list.order],
            affordance: list.resortAffordance,
            selected: [...list.selected],
            // step 13: the FR-31 specs assert view switches + row patches.
            viewKey: list.viewKey,
            activeId: list.activeId,
        }),
        row: (id: string) => JSON.parse(JSON.stringify(list.rows[id] ?? null)) as unknown,
    };
});
onBeforeUnmount(() => {
    rememberScroll();
    window.removeEventListener('pagehide', rememberScroll);
});

// ══ B2-S01 (step 13): the mobile interactions ══════════════════════════════
const MOBILE_SELECTION_CAP = 25; // Doc 06 §9's phone cap, drawn as the strip

function mobileXsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}
function doorHeaders(): Record<string, string> {
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': mobileXsrf(),
    };
}

// Swipe-right claim: optimistic (T-06 command object), the drawn three
// states — committed flash on the row, then the undo strip. Undo renders
// only for holders of tickets.assign (BR-01: no affordance without the
// door); haptic at commit where the device has one.
const claimedFlashId = ref<string | null>(null);
const undoStrip = ref<{ ticketId: string; number: string } | null>(null);
const mobileToast = ref('');
function toastMobile(message: string): void {
    mobileToast.value = message;
    setTimeout(() => {
        if (mobileToast.value === message) mobileToast.value = '';
    }, 3_500);
}

async function onSwipeClaim(ticketId: string): Promise<void> {
    if (!props.can?.assignSelf) return;
    if (typeof navigator !== 'undefined' && 'vibrate' in navigator) {
        navigator.vibrate?.(10); // commit, not reveal (the drawn note)
    }
    const result = await runCommand({
        optimistic: () => {
            const row = list.rows[ticketId];
            const previous = row?.assignee_id;
            if (row && props.userId) row.assignee_id = props.userId;
            return previous;
        },
        execute: () =>
            fetch(`/inbox/t/${ticketId}/claim`, { method: 'POST', headers: doorHeaders() }),
        rollback: (previous) => {
            const row = list.rows[ticketId];
            if (row) row.assignee_id = previous;
        },
    });
    if (!result.ok) {
        toastMobile(
            result.code === 'already_claimed'
                ? (props.t.mobile.already_claimed ?? '')
                : (props.t.mobile.action_refused ?? ''),
        );
        connection.viewRefetchTick += 1;
        return;
    }
    const number = String(list.rows[ticketId]?.number ?? '');
    claimedFlashId.value = ticketId;
    setTimeout(() => {
        if (claimedFlashId.value === ticketId) claimedFlashId.value = null;
    }, 1_500);
    undoStrip.value = { ticketId, number };
    connection.viewRefetchTick += 1;
}

async function onUndoClaim(): Promise<void> {
    const strip = undoStrip.value;
    if (!strip) return;
    undoStrip.value = null;
    await fetch(`/inbox/t/${strip.ticketId}/unassign`, { method: 'POST', headers: doorHeaders() });
    connection.viewRefetchTick += 1;
}

// Swipe-left actions sheet — every row a real door.
const sheetFor = ref<ListRow | null>(null);
function onSwipeActions(ticketId: string): void {
    sheetFor.value = list.rows[ticketId] ?? null;
}
async function onSheetPick(action: 'resolve' | 'pending' | 'priority_urgent'): Promise<void> {
    const row = sheetFor.value;
    sheetFor.value = null;
    if (!row) return;
    const response =
        action === 'priority_urgent'
            ? await fetch(`/inbox/t/${row.ticket_id}/priority`, {
                  method: 'POST',
                  headers: doorHeaders(),
                  body: JSON.stringify({ priority: 'urgent' }),
              })
            : await fetch(`/inbox/thread/${String(row.conversation_id)}/transition`, {
                  method: 'POST',
                  headers: doorHeaders(),
                  body: JSON.stringify({
                      to: action === 'resolve' ? 'resolve' : 'pending_customer',
                      ticket_id: row.ticket_id,
                  }),
              });
    if (!response.ok) {
        toastMobile(props.t.mobile.action_refused ?? '');
    }
    connection.viewRefetchTick += 1;
}

// Long-press selection mode: the drawn top bar (✕ / N selected / Select
// all) + the amber cap strip at 25. Execution rides the SAME bulk machinery
// as desktop (the BulkBar below the list is the real door — the drawn
// bottom-bar actions map onto it).
const selectionMode = ref(false);
const capStrip = ref(false);
function onLongPress(ticketId: string): void {
    if (!props.mobile) return;
    selectionMode.value = true;
    mobileToggleSelect(ticketId);
}
function mobileToggleSelect(ticketId: string): void {
    if (!list.selected.includes(ticketId) && list.selected.length >= MOBILE_SELECTION_CAP) {
        capStrip.value = true; // "25 is the limit on a phone…"
        return;
    }
    list.toggleSelect(ticketId);
    if (list.selected.length < MOBILE_SELECTION_CAP) {
        capStrip.value = false;
    }
}
function mobileSelectAll(): void {
    // "Select all" honors the phone cap: the first 25 visible rows.
    for (const id of list.order) {
        if (list.selected.length >= MOBILE_SELECTION_CAP) {
            capStrip.value = true;
            break;
        }
        if (!list.selected.includes(id)) {
            list.selected = [...list.selected, id];
        }
    }
}
function exitSelectionMode(): void {
    selectionMode.value = false;
    capStrip.value = false;
    list.clearSelection();
}

// Pull-to-refresh: pull past 60 px at the top → release refetches. The
// refetch happens after RELEASE — nothing ever re-sorts under the thumb
// (the drawn note; FR-11's law extends to the pull).
const pullState = ref<'idle' | 'pulling' | 'refreshing'>('idle');
const PULL_PX = 60;
// `ours`: whose movement a finger's is, said by its first step (null: not said yet).
let pull: { x: number; y: number; ours: boolean | null } | null = null;

/** On a phone the list grows and the part around it scrolls: at the top, nothing is scrolled. */
function atTop(): boolean {
    for (let at: Element | null = scroller.value; at !== null; at = at.parentElement) {
        if (at.scrollTop > 0) return false;
    }
    return true;
}
function endPull(): void {
    pull = null;
    if (pullState.value === 'pulling') pullState.value = 'idle';
}
function onListPointerDown(event: PointerEvent): void {
    if (!props.mobile || !event.isPrimary) return;
    pull = atTop() ? { x: event.clientX, y: event.clientY, ours: null } : null;
}
/**
 * The browser takes a finger that goes up or down for scrolling, and then tells the page nothing
 * more about it. A pull is kept from it — only that: one finger, the list at its top, the first
 * step down. Scrolling, swiping and two fingers stay the browser's and the row's.
 */
function onListTouchMove(event: TouchEvent): void {
    const [finger, second] = Array.from(event.touches);
    if (second !== undefined) endPull();
    if (pull === null || finger === undefined) return;
    const [dx, dy] = [finger.clientX - pull.x, finger.clientY - pull.y];
    // A finger that only trembles says nothing yet: its tap must stay a tap.
    if (pull.ours === null && Math.max(Math.abs(dx), Math.abs(dy)) > 4)
        pull.ours = dy > Math.abs(dx);
    if (pull.ours && event.cancelable) event.preventDefault();
}
function onListPointerMove(event: PointerEvent): void {
    if (pull === null || pull.ours === false || pullState.value === 'refreshing') return;
    const [dx, dy] = [event.clientX - pull.x, event.clientY - pull.y];
    pullState.value = dy > PULL_PX && dy > Math.abs(dx) ? 'pulling' : 'idle';
}
async function onListPointerUp(): Promise<void> {
    pull = null;
    if (pullState.value !== 'pulling') return;
    pullState.value = 'refreshing';
    try {
        await fetchPage(null);
    } finally {
        pullState.value = 'idle'; // also when the line is gone: the next pull asks again
    }
}

// ── FR-31/§13 (step 13): the roving-tabindex listbox ───────────────────────
// J/K arrive globally (the shortcut map moves list.activeId — highlight and
// scroll follow). Live updates and shortcuts never steal the focus from
// somewhere else (§13's focus policy); focus that is IN the list goes with the
// light, or the next key would act on the row that is not lit any more.
// The ARROWS arrive from a focused option — there the roving pattern moves
// focus WITH the active row.
function moveActive(delta: 1 | -1, moveFocus: boolean): void {
    list.activateStep(delta);
    requestAnimationFrame(() => {
        const el = list.activeId ? document.getElementById('inbox-row-' + list.activeId) : null;
        el?.scrollIntoView({ block: 'nearest' });
        if (moveFocus) {
            el?.focus();
        }
    });
}
// Before the next key: whatever moved the light, focus inside the list goes with it.
watch(
    () => list.activeId,
    (id) => {
        const lit = id === null ? null : document.getElementById('inbox-row-' + id);
        const at = document.activeElement;
        if (lit && at && scroller.value?.contains(at) && !lit.contains(at)) {
            lit.focus({ preventScroll: true });
        }
    },
    { flush: 'sync' },
);
// The global J/K path — scroll keeps the active row seen.
watch(
    () => list.activeId,
    (id) => {
        if (id) {
            requestAnimationFrame(() =>
                document.getElementById('inbox-row-' + id)?.scrollIntoView({ block: 'nearest' }),
            );
        }
    },
);
</script>

<template>
    <div class="flex min-h-0 flex-1 flex-col">
        <div
            class="flex items-center gap-2 border-b px-3 py-2"
            :style="{ borderColor: 'var(--ds-border)' }"
        >
            <span
                class="text-sm font-semibold"
                :style="{ color: 'var(--ds-text-primary)' }"
                data-testid="list-total"
            >
                {{ (t.list.total ?? '').replace(':total', String(list.total)) }}
            </span>
            <label
                class="ms-auto flex items-center gap-1 text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                {{ t.list.sort_label }}
                <select
                    data-testid="sort-select"
                    class="rounded border px-1 py-0.5 text-xs"
                    :style="{
                        borderColor: 'var(--ds-border-soft)',
                        background: 'var(--ds-panel-bg)',
                        color: 'var(--ds-text-primary)',
                    }"
                    :value="currentSort"
                    @change="setSort(($event.target as HTMLSelectElement).value)"
                >
                    <option value="">{{ t.list.sort_default }}</option>
                    <option value="last_activity">{{ t.list.sort_last_activity }}</option>
                    <option value="created">{{ t.list.sort_created }}</option>
                    <option v-if="moduleOn('sla')" value="sla_due">
                        {{ t.list.sort_sla_due }}
                    </option>
                    <option value="priority">{{ t.list.sort_priority }}</option>
                </select>
            </label>
        </div>

        <!-- FR-24: the in-view filter bar (composes WITHIN the view). -->
        <FilterBar :t="t.filter_bar" :filters="activeFilters" @change="onFilters" />

        <!-- §13 polite live region — announcements, never focus theft. -->
        <p class="sr-only" role="status" aria-live="polite" data-testid="list-announcement">
            {{ announcement }}
        </p>

        <!-- FR-11's affordance: the batch held because the pointer is inside. -->
        <button
            v-if="list.resortAffordance"
            type="button"
            data-testid="resort-affordance"
            class="mx-3 mt-2 rounded-md border px-2 py-1 text-xs font-semibold"
            :style="{
                background: 'var(--ds-inset-bg)',
                borderColor: 'var(--ds-border)',
                color: 'var(--ds-text-ink)',
            }"
            @click="list.flushResort()"
        >
            {{ t.list.resort }}
        </button>

        <!-- EC-09's toast (role=status: informational, not an error). -->
        <p
            v-if="list.removedViewToast"
            data-testid="queue-removed-toast"
            role="status"
            class="mx-3 mt-2 rounded-md border px-2 py-1 text-xs"
            :style="{
                background: 'var(--ds-inset-bg)',
                borderColor: 'var(--ds-border)',
                color: 'var(--ds-text-ink)',
            }"
        >
            {{ t.list.queue_removed }}
        </p>

        <!-- B2-S01: mobile SELECTION MODE top bar (✕ / N selected / Select all)
             + the amber 25-cap strip. Execution rides the BulkBar's doors. -->
        <div
            v-if="mobile && selectionMode"
            data-testid="mobile-selection-bar"
            class="flex items-center gap-2.5 px-3.5 py-1"
            :style="{ background: 'var(--ds-text-ink)', color: 'var(--ds-page-bg)' }"
        >
            <button
                type="button"
                data-testid="mobile-selection-exit"
                class="min-h-[44px] min-w-[44px] text-start text-[15px]"
                :aria-label="t.mobile.exit_selection"
                @click="exitSelectionMode"
            >
                ✕
            </button>
            <span class="flex-1 text-[13.5px] font-semibold">
                {{
                    (t.mobile.selected_count ?? '').replace(':count', String(list.selected.length))
                }}
            </span>
            <button
                type="button"
                data-testid="mobile-select-all"
                class="min-h-[44px] text-[12.5px]"
                @click="mobileSelectAll"
            >
                {{ t.mobile.select_all }}
            </button>
        </div>
        <p
            v-if="mobile && capStrip"
            data-testid="mobile-cap-strip"
            role="status"
            class="px-3.5 py-2.5 text-[11.5px]"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{ t.mobile.cap_strip }}
        </p>

        <!-- B2-S01: pull-to-refresh strips — release triggers, never a
             re-sort under the thumb. -->
        <p
            v-if="mobile && pullState === 'pulling'"
            data-testid="pull-release-strip"
            class="px-3 py-3 text-center text-xs"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-secondary)' }"
        >
            ↓ {{ t.mobile.release_refresh }}
        </p>
        <p
            v-if="mobile && pullState === 'refreshing'"
            data-testid="pull-refreshing-strip"
            role="status"
            class="px-3 py-3 text-center text-xs"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-secondary)' }"
        >
            ◌ {{ t.mobile.refreshing }}
        </p>

        <!-- §13's roving tabindex — the step-9 deferral landed with FR-31
             (step 13) as a listbox, converted to a GRID at step-13 completion
             (A-36, class-1 technical necessity): rows carry interactive
             children, which role="option" cannot lawfully hold (WCAG 4.1.2)
             and a grid row's cells can. The interaction contract is
             unchanged: the active row holds tabindex 0, arrows mirror J/K,
             and focus is never stolen by live updates or shortcuts. -->
        <ul
            ref="scroller"
            role="grid"
            :aria-label="t.list.listbox_label"
            data-testid="ticket-list"
            class="min-h-0 flex-1 overflow-y-auto"
            @pointerenter="list.setPointerInside(true)"
            @pointerleave="list.setPointerInside(false)"
            @pointerdown="onListPointerDown"
            @pointermove="onListPointerMove"
            @pointerup="onListPointerUp"
            @pointercancel="endPull"
            @touchmove="onListTouchMove"
        >
            <Row
                v-for="row in list.orderedRows"
                :key="row.ticket_id"
                :row="row"
                :selected="list.selected.includes(row.ticket_id)"
                :active="list.activeId === row.ticket_id"
                :entering="list.entering[row.ticket_id] === true"
                :leaving="list.leaving[row.ticket_id] === true"
                :mobile="mobile"
                :claimed-flash="claimedFlashId === row.ticket_id"
                :t="t.row"
                @activate="(id: string) => (list.activeId = id)"
                @move="(delta: 1 | -1) => moveActive(delta, true)"
                @toggle-select="onToggleSelect"
                @swipe-claim="onSwipeClaim"
                @swipe-actions="onSwipeActions"
                @long-press="onLongPress"
                @open="
                    (id) =>
                        mobile && selectionMode
                            ? mobileToggleSelect(id)
                            : emit('open-ticket', {
                                  ticketId: id,
                                  conversationId: String(list.rows[id]?.conversation_id ?? ''),
                                  number: (list.rows[id]?.number ?? null) as number | string | null,
                              })
                "
            />
            <li
                v-if="list.orderedRows.length === 0 && !loading && !loadError"
                role="row"
                class="p-4 text-sm"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                <!-- D13 (step 14): the drawn empty shapes — My Open points at
                     the waiting queue with the claim affordance; every other
                     view keeps the plain truth. -->
                <div v-if="view === 'my_open'" role="gridcell" data-testid="list-empty-my-open">
                    <p aria-hidden="true" class="text-center text-lg">◇</p>
                    <p class="text-center font-medium" :style="{ color: 'var(--ds-text-primary)' }">
                        {{ t.list.empty_my_open }}
                    </p>
                    <p
                        v-if="typeof unassignedCount === 'number' && unassignedCount > 0"
                        class="mt-0.5 text-center text-xs"
                    >
                        {{
                            (t.list.empty_unassigned_waiting ?? '').replace(
                                ':count',
                                String(unassignedCount),
                            )
                        }}
                    </p>
                    <p class="mt-2 text-center">
                        <button
                            type="button"
                            data-testid="empty-claim-next"
                            class="min-h-[36px] rounded-md border px-3 text-xs font-medium"
                            :style="{ borderColor: 'var(--ds-border-strong)' }"
                            @click="emit('claim-next')"
                        >
                            {{ t.list.claim_next }}
                        </button>
                    </p>
                </div>
                <div v-else role="gridcell">{{ t.list.empty }}</div>
            </li>
            <li v-if="loadError" role="row" class="p-4 text-sm">
                <!-- D13: list error — the rendered rows below/above ARE the
                     cached version, so the drawn "show the cached list"
                     collapses to the honest note that it never left. -->
                <div role="gridcell" data-testid="list-error" class="text-center">
                    <p :style="{ color: 'var(--ds-text-muted)' }">
                        <span aria-hidden="true">⚠</span> {{ t.list.load_failed }}
                    </p>
                    <p
                        v-if="list.orderedRows.length > 0"
                        class="mt-0.5 text-xs"
                        :style="{ color: 'var(--ds-text-faint)' }"
                    >
                        {{ t.list.cached_kept }}
                    </p>
                    <button
                        type="button"
                        data-testid="list-retry"
                        class="mt-1.5 min-h-[32px] rounded-md border px-3 text-xs"
                        :style="{ borderColor: 'var(--ds-border-strong)' }"
                        @click="fetchPage(null)"
                    >
                        {{ t.list.try_again }}
                    </button>
                </div>
            </li>
            <li v-if="list.nextCursor" role="row" class="p-3">
                <div role="gridcell">
                    <button
                        type="button"
                        data-testid="load-more"
                        class="w-full rounded-md border px-2 py-1.5 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="fetchPage(list.nextCursor)"
                    >
                        {{ t.list.load_more }}
                    </button>
                </div>
            </li>
        </ul>

        <p
            class="border-t px-3 py-1 text-[10px]"
            :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-faint)' }"
        >
            {{
                (t.list.loaded ?? '')
                    .replace(':shown', String(list.orderedRows.length))
                    .replace(':total', String(list.total))
            }}
            · {{ t.list.keyboard_hint }}
        </p>

        <BulkBar
            :merge-allowed="mergeAllowed"
            :selected-count="list.selected.length"
            :tray-ids="list.trayIds"
            :total="list.total"
            :token-count="list.selectionToken?.count ?? null"
            :can-assign="can?.assign"
            :can-tag="can?.tags"
            :can-priority="can?.priority"
            :can-close="can?.close"
            :t="t.bulk"
            @select-all="selectAllInView"
            @merge="emit('merge-selection')"
            @clear="list.clearSelection()"
            @deselect="(id) => list.deselect(id)"
            @action="(kind) => emit('bulk-action', kind)"
        />

        <!-- B2-S01: the claim UNDO strip (dark bar, ≥44 px button). Undo is
             capability-gated — an agent who cannot unassign sees the fact,
             not a lying affordance (BR-01). -->
        <div
            v-if="mobile && undoStrip"
            data-testid="claim-undo-strip"
            class="flex items-center gap-2.5 px-3.5 py-2"
            :style="{ background: 'var(--ds-text-ink)', color: 'var(--ds-page-bg)' }"
        >
            <span class="min-w-0 flex-1 text-[12.5px]">
                {{ (t.mobile.claimed ?? '').replace(':number', undoStrip.number) }}
            </span>
            <button
                v-if="can?.assign"
                type="button"
                data-testid="claim-undo"
                class="rounded-md border px-4 text-[12.5px] font-semibold"
                :style="{ borderColor: 'var(--ds-border-strong)', minHeight: '44px' }"
                @click="onUndoClaim"
            >
                {{ t.mobile.undo }}
            </button>
        </div>

        <p
            v-if="mobileToast"
            data-testid="mobile-toast"
            role="status"
            class="px-3.5 py-2 text-[11.5px]"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{ mobileToast }}
        </p>

        <MobileActionsSheet
            :open="sheetFor !== null"
            :title="
                customerLabel(
                    sheetFor?.customer_display_name as string | null,
                    sheetFor?.customer_id as string | null,
                    t.row?.customer_no_name,
                ) +
                ' · #' +
                String(sheetFor?.number ?? '')
            "
            :subtitle="String(sheetFor?.snippet ?? sheetFor?.subject ?? '')"
            :can="{
                resolve: can?.statusChange ?? false,
                priority: can?.priority ?? false,
            }"
            :t="t.mobile"
            @close="sheetFor = null"
            @pick="onSheetPick"
        />
    </div>
</template>
