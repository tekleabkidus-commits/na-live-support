<script setup lang="ts">
// B1-S01 — the inbox shell (S07 step 8). Doc 07 FR-01/FR-02/FR-03, AC-01.
//
// The four breakpoints, off the document's own numbers:
//   ≥1280         R1 (240|56) · R2 (300–480, persisted) · R3 flex · R4 (380|collapsed)
//   1024–1279     R4 becomes an overlay drawer
//   768–1023      R1 collapses to icons PERMANENTLY (no expand control)
//   <768          two-level navigation: List screen ↔ Thread screen;
//                 R4 = swipe-up bottom sheet (same three tabs);
//                 Views = modal sheet from the header
//
// §13 (B12-A01 AC-02): the four regions are LANDMARKS (nav/section/main/
// aside with aria-labels) and skip links jump past the rail straight into
// the list — first tab press on a cold load reveals the first one.
// Region sizes/collapse and §9 density persist per user through the prefs
// store; a Read Only viewer's writes degrade session-local, silently (the
// countersigned rider — see stores/inbox/prefs.ts).
//
// R2 and R3 render REGION CHROME with honest placeholders here: the list's
// anatomy is step 9, the thread is step 10. The shell must stand before its
// organs arrive; the placeholders are t-keys, not lorem.
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import ActionPalette, { type PaletteItem } from '../../Components/Inbox/ActionPalette.vue';
import BulkConfirmDialog from '../../Components/Inbox/BulkConfirmDialog.vue';
import BulkProgressDrawer from '../../Components/Inbox/BulkProgressDrawer.vue';
import CoachMarks from '../../Components/Inbox/CoachMarks.vue';
import CommandPalette from '../../Components/Inbox/CommandPalette.vue';
import KeptDeleteAsk from '../../Components/Inbox/KeptDeleteAsk.vue';
import ContextPanel from '../../Components/Inbox/ContextPanel.vue';
import CustomerPanel from '../../Components/Customers/CustomerPanel.vue';
import MergeDialog from '../../Components/Inbox/MergeDialog.vue';
import OperationDialog from '../../Components/Inbox/OperationDialog.vue';
import SplitUnmergeDialog from '../../Components/Inbox/SplitUnmergeDialog.vue';
import TicketPanel from '../../Components/Inbox/TicketPanel.vue';
import SavedViewEditor from '../../Components/Inbox/SavedViewEditor.vue';
import ShortcutOverlay from '../../Components/Inbox/ShortcutOverlay.vue';
import ListPane from '../../Components/Inbox/List/ListPane.vue';
import MonitorBanner, { type Supervision } from '../../Components/Inbox/MonitorBanner.vue';
import ThreadPane from '../../Components/Inbox/Thread/ThreadPane.vue';
// S09 step 12 (the countersigned Doc 07 slot-fill packet): Doc 09's two slot fills.
import CopilotTab from '../../Components/Ai/CopilotTab.vue';
import ComposerAiActions from '../../Components/Ai/ComposerAiActions.vue';
import TopBar from '../../Components/Inbox/TopBar.vue';
import type { PageLink } from '../../Components/Inbox/PageLinks.vue';
import ConnectionAlerts, {
    type ConnectionAlert,
} from '../../Components/Telegram/ConnectionAlerts.vue';
import ViewsRail from '../../Components/Inbox/ViewsRail.vue';
import { runCommand } from '../../lib/commands';
import { attachShortcuts } from '../../lib/shortcuts';
import { useLiveList } from '../../stores/inbox/liveList';
import {
    notifierEmissions,
    notify,
    type NotifierPrefs,
    type NotifyEvent,
} from '../../lib/notifier';
import { dropOthersTexts, longTextLeft } from '../../lib/leftTexts';
import {
    SEND_GIVE_UP_MINUTES,
    advanceSendClock,
    clearOfflineStore,
    flushQueue,
    initOfflineMachine,
    recoverStore,
    refreshQueueMirror,
    setAutoRetry,
    setJitterMax,
    setRetrySteps,
    setSendTimeout,
    signOutWarning,
    signalDrop,
    signalUp,
} from '../../lib/offline';
import { discardKept } from '../../lib/replyFiles';
import { keptWords, storedIds, type QueuedSend } from '../../lib/sendQueue';
import {
    anchorServerNow,
    serverClockOffsetMs,
    serverNow as serverNowMs,
} from '../../lib/serverClock';
import type { SocketAddress } from '../../lib/liveSocket';
import { useLiveInbox } from '../../lib/liveInbox';
import { leaderState, startLeaderElection } from '../../lib/tabLeader';
import { useInboxConnection } from '../../stores/inbox/connection';
import {
    LIST_WIDTH_DEFAULT,
    LIST_WIDTH_MAX,
    LIST_WIDTH_MIN,
    useInboxPrefs,
} from '../../stores/inbox/prefs';

// Loaded when they are first opened (NFR-04): most page loads never need them.
const NewTicketDialog = defineAsyncComponent(
    () => import('../../Components/Inbox/NewTicketDialog.vue'),
);
const TransferDialog = defineAsyncComponent(
    () => import('../../Components/Inbox/TransferDialog.vue'),
);

type ViewRow = { key: string; hash: string; count: number };

const props = defineProps<{
    t: {
        shell: Record<string, string>;
        topbar: Record<string, string>;
        health: Record<string, string>;
        views: Record<string, string>;
        tabs: Record<string, string>;
        density: Record<string, string>;
        list: Record<string, string>;
        row: Record<string, string>;
        bulk: Record<string, string>;
        thread: Record<string, string>;
        composer: Record<string, string>;
        notifier: Record<string, string>;
        palette: Record<string, string>;
        bell: Record<string, string>;
        status: Record<string, string>;
        views_editor: Record<string, string>;
        filter_bar: Record<string, string>;
        offline: Record<string, string>;
        shortcuts: Record<string, string>;
        coach: Record<string, string>;
        ticket_panel: Record<string, string>;
        ticket_dialogs: Record<string, string>;
        action_palette: Record<string, string>;
        mobile: Record<string, string>;
    };
    tenantName: string;
    connectionAlerts?: ConnectionAlert[];
    connectionAlertsLink?: string;
    views: ViewRow[];
    savedViews: { id: string; name: string; own: boolean; shared: boolean }[];
    prefs: Record<string, unknown>;
    mutedUntil?: string | null;
    health: { states: Record<string, string>; worst: 'healthy' | 'degraded' | 'down' | 'unknown' };
    projectorStaleSeconds: number | null;
    tenantId: string;
    buildId: string;
    can: {
        views_manage: boolean;
        views_share: boolean;
        tickets_create: boolean;
        tickets_assign: boolean;
        tickets_assign_self: boolean;
        tickets_priority_change: boolean;
        tickets_tags_manage: boolean;
        tickets_status_change: boolean;
        tickets_edit: boolean;
        tickets_follow: boolean;
        tickets_merge: boolean;
        tickets_reply: boolean;
        tickets_escalate: boolean;
        tickets_spam_mark: boolean;
        tickets_split: boolean;
        tickets_department_change: boolean;
        tickets_note: boolean;
        tickets_close: boolean;
        // S09 step 12 (countersigned packet): Doc 09 render-gates; absent props → the slot fallbacks render as before.
        ai_copilot_use?: boolean;
        ai_copilot_insert?: boolean;
    };
    tabBadges: { customer: boolean; copilot: boolean };
    tCustomers: Record<string, string>;
    tAi?: Record<string, string | Record<string, string>>;
    aiBanner?: {
        off: {
            surface: string;
            channel: string | null;
            endpoint_ref: string | null;
            flipped_at: string | null;
            flipped_by_name: string | null;
        }[];
    };
    transitions: Record<string, string[]>;
    links: PageLink[];
    queueViews: { id: string; name: string; count: number }[];
    agentStatus: { status: string; reason: string | null; set_by_name: string | null };
    awayIdleMinutes: number;
    bellUnread: number;
    initialThread: { conversation_id: string; ticket_id: string | null } | null;
    // Doc 15 FR-11: a supervisor came here to watch.
    supervision?: Supervision | null;
    // FR-04/FR-29: told by the server at run time, never built in.
    realtime: SocketAddress | null;
    syncCursor: string;
    features: { voice_recording: boolean };
    serverNow: string;
    userId: string;
    // Doc 07 SEC-03: the same for one sign-in, different after a new one.
    sessionMark?: string;
}>();

const prefsStore = useInboxPrefs();

// S09 step 12 (countersigned packet): the Copilot tab + composer AI actions —
// flat strings for the components (notice.* keys flattened), the insert hook
// that puts an artifact into the composer through ThreadPane's exposed door.
const tAiFlat = computed<Record<string, string>>(() => {
    const out: Record<string, string> = {};
    for (const [k, v] of Object.entries(props.tAi ?? {})) {
        if (typeof v === 'string') out[k] = v;
        else for (const [nk, nv] of Object.entries(v)) out[k + '.' + nk] = nv;
    }
    return out;
});
const threadPaneRef = ref<InstanceType<typeof ThreadPane> | null>(null);
/** The Copilot tab's way into the reply box — of ITS chat: an answer that comes late goes nowhere. */
function insertAiInto(conversationId: string | null) {
    return (text: string, kind: string, artifactId: string): void => {
        if (conversationId === activeThread.value) {
            threadPaneRef.value?.insertAi(text, kind, artifactId, 'reply');
        }
    };
}
const aiOff = computed(() => props.aiBanner?.off ?? []);
function aiBannerText(): string {
    const first = aiOff.value[0];
    if (!first) return '';
    let out = tAiFlat.value.banner_off ?? '';
    const vars: Record<string, string> = {
        surface: first.surface,
        scope: first.endpoint_ref ?? first.channel ?? tAiFlat.value.banner_all ?? '',
        time: (first.flipped_at ?? '').slice(0, 16),
        actor: first.flipped_by_name ?? '—',
        count: String(aiOff.value.length),
    };
    for (const [k, v] of Object.entries(vars)) out = out.replaceAll(':' + k, v);
    return out;
}
prefsStore.hydrate(
    props.prefs as Parameters<typeof prefsStore.hydrate>[0],
    props.mutedUntil ?? null,
);
const connection = useInboxConnection();
// The server's answer of this page load; from here on the live feed and the catch-ups keep it.
connection.$patch({
    views: props.views.map((view) => ({ ...view })),
    queues: props.queueViews,
    syncCursor: props.syncCursor,
    live: 'off',
});

// ── FR-29/FS-05 (step 13): the offline machine + the guarded session store ─
// FS-05's schema tripwire: a stamp mismatch or unparseable session blob on
// load means the last session's stores cannot be trusted — recover, tell the
// agent, refetch. Bump the constant on any session-store shape change.
const CLIENT_STORE_SCHEMA = '1';
const offlineAnnouncement = ref('');
const offlineAnnouncementKind = ref('');

function announceOffline(kind: string): void {
    offlineAnnouncementKind.value = kind;
    offlineAnnouncement.value = props.t.offline?.['announce_' + kind] ?? kind;
}

// ── Kept texts (owner rulings 2026-12-29): a waiting send that was refused or set
// aside keeps its text until the agent puts it back or deletes it; one that needs a
// decision points to its conversation. Nothing here ever draws a REFUSED text.
function offlineLabel(key: string, replacements: Record<string, string> = {}): string {
    let value = props.t.offline?.[key] ?? '';
    for (const [token, replacement] of Object.entries(replacements)) {
        // A function: the replacement is put in as it is (a customer's name may hold `$&`).
        value = value.replace(':' + token, () => replacement);
    }
    return value;
}
function openConversation(conversationId: string): void {
    // Only for ANOTHER conversation: the open thread is never rebuilt under the
    // agent's hands (it holds what they are typing).
    if (activeThread.value !== conversationId) openChat(conversationId);
    mobileScreen.value = 'thread';
}
/**
 * "Put the text back in the reply box": open its conversation; its reply box takes the
 * text once it is there to stay. A conversation without a reply box takes nothing —
 * the text is then shown here (connection.stranded), and stays kept.
 */
function restoreKept(send: QueuedSend): void {
    if (!connection.noBoxFor(send)) {
        connection.restoreRequest = { id: send.id, conversationId: send.conversationId };
    }
    openConversation(send.conversationId);
}
watch(
    () => connection.composerAbsent,
    (absent) => {
        if (absent !== null && connection.restoreRequest?.conversationId === absent) {
            connection.restoreRequest = null; // no box to put it into
        }
    },
);
/**
 * "Delete this text" asks first: one press deletes nothing. The question stands in
 * the notice of the text it is about, one at a time.
 */
const deleteAsk = ref<string | null>(null);
async function deleteKept(id: string): Promise<void> {
    deleteAsk.value = null;
    const send = connection.kept.find((row) => row.id === id);
    if (send) await discardKept(send);
}
/** The two translated sentences of the sign-out warning (lib/offline.ts signOutWarning). */
function signOutSentences(): { signout_warning: string; signout_warning_one: string } {
    return {
        signout_warning: props.t.offline?.signout_warning ?? '',
        signout_warning_one: props.t.offline?.signout_warning_one ?? '',
    };
}
/** Whose conversation, reply or note, and why — in words, never a machine code. */
function refusedLine(send: QueuedSend): string {
    return offlineLabel(send.mode === 'note' ? 'flush_refused_note' : 'flush_refused_reply', {
        customer: send.customer || (props.t.offline?.flush_customer ?? ''),
        why: send.said || (props.t.offline?.flush_refused_why ?? ''),
    });
}
/** The conversation whose reply box is on screen (none on the phone's list screen). */
const conversationOnScreen = computed(() =>
    isMobile.value && mobileScreen.value === 'list' ? null : activeThread.value,
);

/**
 * FS-05: reset + refetch, COMPOSER TEXT ABOVE ALL. The snapshot happens
 * before anything is cleared; the thread remount (the refetch FS-05 names)
 * would otherwise destroy the typed text — the restore hands it back.
 * Sabotage #17 disables exactly this preserve/restore pair.
 */
async function recoverSession(): Promise<void> {
    // 1. Preserve FIRST (drafts are the last thing ever dropped).
    const preserved = { ...connection.composerLiveText };
    // 2. Reset the per-session stores (scroll positions, composer modes,
    //    session-local prefs) and restamp the schema.
    for (const key of Object.keys(sessionStorage)) {
        if (key.startsWith('inbox-')) {
            sessionStorage.removeItem(key);
        }
    }
    sessionStorage.setItem('inbox-client-schema', CLIENT_STORE_SCHEMA);
    // 3. Recover the send queue (valid rows kept, garbage counted + reported).
    await recoverStore();
    // 4. Refetch the active surfaces — the thread REMOUNTS (key bump below).
    connection.preservedText = preserved;
    connection.threadRemountTick += 1;
    connection.viewRefetchTick += 1;
    connection.storeRebuilt = true;
    announceOffline('rebuilt');
}

function guardSessionStores(): void {
    let corrupt = false;
    const stamp = sessionStorage.getItem('inbox-client-schema');
    if (stamp !== null && stamp !== CLIENT_STORE_SCHEMA) {
        corrupt = true;
    }
    const sessionLocal = sessionStorage.getItem('inbox-prefs-session-local');
    if (sessionLocal !== null) {
        try {
            JSON.parse(sessionLocal);
        } catch {
            corrupt = true;
        }
    }
    if (corrupt) {
        void recoverSession();
    } else if (stamp === null) {
        sessionStorage.setItem('inbox-client-schema', CLIENT_STORE_SCHEMA);
    }
}

// ── Breakpoints (FR-02) ────────────────────────────────────────────────────
const width = ref(typeof window === 'undefined' ? 1440 : window.innerWidth);
function onResize(): void {
    width.value = window.innerWidth;
}
onMounted(() => {
    window.addEventListener('resize', onResize);
    // FR-04: the election starts with the workspace — BEFORE any sound can
    // fire (the release's ordered minimum). The scripted hook feeds the
    // SAME notify() the realtime feed will call.
    startLeaderElection();
    (window as unknown as Record<string, unknown>).__inboxNotify = {
        fire: (event: NotifyEvent) => notify(event, livePrefs()),
        fireWith: (event: NotifyEvent, prefs: NotifierPrefs) => notify(event, prefs),
        emissions: () => notifierEmissions(),
        leader: () => leaderState(),
    };

    // EC-07: the handshake anchor — every later sync re-anchors.
    anchorServerNow(props.serverNow);

    // FS-05's guard runs BEFORE anything reads the session stores in anger.
    guardSessionStores();

    // FR-29: the machine — browser events, the live feed and the test hook, all
    // through the same signal seam.
    initOfflineMachine({
        buildId: props.buildId,
        xsrf: workspaceXsrf,
        // Convergence by refetch (T-02's full-row-fetch idiom) — lib/liveInbox.ts.
        onSynced: live.onSynced,
        listen: live.listen,
        onCaughtUp: live.onCaughtUp,
        onSignedOut: () => window.location.reload(),
        announce: announceOffline,
        onFlushed: (conversationId) => {
            if (activeThread.value === conversationId) {
                connection.threadRefetchTick += 1;
            }
            connection.viewRefetchTick += 1;
        },
        userId: props.userId,
        tenantId: props.tenantId,
        sessionMark: props.sessionMark ?? '',
    });
    dropOthersTexts();

    // The scripted seam (FR-29): what the live feed's callbacks drive in
    // production, the specs drive here — SAME machine entry points.
    (window as unknown as Record<string, unknown>).__inboxOffline = {
        drop: () => signalDrop('socket-drop'),
        up: () => signalUp(),
        state: () => ({
            state: connection.state,
            queued: connection.queued.length,
            flushed: connection.flushedCount,
            failures: connection.flushFailures.map((f) => f.reason),
            lost: connection.lostFromStore,
            skew: connection.skewDetected,
            rebuilt: connection.storeRebuilt,
            clockOffsetMs: serverClockOffsetMs(),
            serverWaiting: connection.serverWaiting,
            sendRetry: connection.sendRetry,
            lockWait: connection.lockWait,
            setAside: connection.setAside.length,
            held: connection.held.length,
            refusedCount: connection.refused.length,
            owner: props.userId,
        }),
        // Forced: the wait after a temporary error is the page's own business, not a test's.
        flush: () => flushQueue({ force: true }),
        advanceSendClock: (ms: number) => advanceSendClock(ms),
        setSendTimeout: (ms: number) => setSendTimeout(ms),
        setAutoRetry: (on: boolean) => setAutoRetry(on),
        setRetrySteps: (steps: number[], steadyMs: number) => setRetrySteps(steps, steadyMs),
        signOutWarning: () => signOutWarning(props.userId, signOutSentences()),
        clearStore: () => clearOfflineStore(props.userId),
        // As the sign-out control calls them: the person is named by the caller.
        signOutWarningFor: (owner: string) => signOutWarning(owner, signOutSentences()),
        clearStoreFor: (owner: string) => clearOfflineStore(owner),
        storedIds: () => storedIds(),
        refreshMirror: () => void refreshQueueMirror(),
        setJitterMax: (ms: number) => setJitterMax(ms),
        recover: () => void recoverSession(),
    };
});

// The LIVE prefs every real emission reads: FR-27's defaults (my-open ON,
// unassigned OFF — Doc 16 owns the toggles) + the bell's quick mute.
function livePrefs(): NotifierPrefs {
    return {
        soundMyOpen: true,
        soundUnassigned: false,
        reduced: false,
        mutedUntil: prefsStore.mutedUntil,
        reducedLabel: props.t.notifier?.reduced ?? '',
    };
}

// FR-26: a bell row deep-links — in place when the conversation is known,
// through the FR-15 deep-link door otherwise.
function onBellThread(payload: { ticketId: string; conversationId: string | null }): void {
    if (payload.conversationId) {
        openChat(payload.conversationId, payload.ticketId);
        return;
    }
    window.location.assign('/inbox/t/' + payload.ticketId);
}
onBeforeUnmount(() => window.removeEventListener('resize', onResize));
// Doc 07 FR-22: a text this tab keeps for a conversation that is not open now.
function onPageLeave(event: BeforeUnloadEvent): void {
    if (longTextLeft()) event.preventDefault();
}
onMounted(() => window.addEventListener('beforeunload', onPageLeave));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onPageLeave));

const isMobile = computed(() => width.value < 768);
const railForcedIcons = computed(() => width.value >= 768 && width.value < 1024);
const contextAsDrawer = computed(() => width.value >= 1024 && width.value < 1280);

// ── Persisted layout state (FR-01/AC-01) ──────────────────────────────────
const railCollapsed = computed(
    () => railForcedIcons.value || (prefsStore.regions.rail_collapsed ?? false),
);
const contextCollapsed = computed(() => prefsStore.regions.context_collapsed ?? false);
const listWidth = computed(() =>
    Math.min(
        LIST_WIDTH_MAX,
        Math.max(LIST_WIDTH_MIN, prefsStore.regions.list_width ?? LIST_WIDTH_DEFAULT),
    ),
);

function toggleRail(): void {
    if (railForcedIcons.value) {
        return; // 768–1023: permanently icons (FR-02) — no expand control.
    }
    prefsStore.setRegions({ rail_collapsed: !(prefsStore.regions.rail_collapsed ?? false) });
}

function toggleContext(): void {
    prefsStore.setRegions({ context_collapsed: !(prefsStore.regions.context_collapsed ?? false) });
}

// §13: drag interactions have keyboard equivalents — the resize handle is a
// separator button; arrows move 16 px, bounded to FR-01's 300–480.
function resizeList(delta: number): void {
    prefsStore.setRegions({
        list_width: Math.min(LIST_WIDTH_MAX, Math.max(LIST_WIDTH_MIN, listWidth.value + delta)),
    });
}

let dragStartX = 0;
let dragStartWidth = 0;
function onDragStart(event: PointerEvent): void {
    dragStartX = event.clientX;
    dragStartWidth = listWidth.value;
    const move = (e: PointerEvent): void =>
        resizeList(dragStartWidth + (e.clientX - dragStartX) - listWidth.value);
    const up = (): void => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
}

// ── Mobile two-level navigation + sheets (FR-02 <768) ─────────────────────
const mobileScreen = ref<'list' | 'thread'>(props.initialThread ? 'thread' : 'list');
const viewsSheetOpen = ref(false);
const contextSheetOpen = ref(false);
const drawerOpen = ref(false);

// The ACTIVE view (rail clicks set it; EC-09's fallback returns to My Open).
// Doc 15 FR-10: "Open Rescue" on the live floor comes with ?view=rescue.
const activeView = ref(
    new URLSearchParams(window.location.search).get('view') === 'rescue' ? 'rescue' : 'my_open',
);

// FR-15: the open thread — deep links arrive resolved (initialThread),
// list rows open it in place. Only openChat() writes this, so the chat, the ticket it was
// opened by, the message it is anchored at and the lit row always change together.
const openedChat = ref<{
    conversationId: string;
    ticketId: string | null;
    messageId: string | null;
} | null>(
    props.initialThread
        ? {
              conversationId: props.initialThread.conversation_id,
              ticketId: props.initialThread.ticket_id ?? null,
              messageId: null,
          }
        : null,
);
// The tickets of the chat the page knew when it was opened, and since; null = none asked for yet.
let seenTicketIds: Set<string> | null = null;
const activeThread = computed(() => openedChat.value?.conversationId ?? null);
const activeAnchor = computed(() => openedChat.value?.messageId ?? null);
// Watching ends with the chat it began in.
const watching = computed(() =>
    props.supervision && activeThread.value === props.initialThread?.conversation_id
        ? props.supervision
        : null,
);

/** EVERY way to open a chat: a row, the keyboard, the bell, the search, the merged banner. */
function openChat(
    conversationId: string,
    ticketId: string | null = null,
    messageId: string | null = null,
): void {
    const here = activeThread.value === conversationId;
    openedChat.value = {
        conversationId,
        ticketId: ticketId ?? (here ? (newest(panelTickets.value)?.id ?? null) : null),
        messageId,
    };
    // On a phone the chat is not read while the list is on the screen: what it knew is old.
    if (mobileScreen.value === 'list') seenTicketIds = null;
    // A ticket the open chat does not know yet: ask for it, and show no other one meanwhile.
    if (here && ticketId !== null && !panelTickets.value.some((row) => row.id === ticketId)) {
        panelLoading.value = true;
        connection.threadRefetchTick += 1;
    }
    // US-01/D1: the keys act on the lit row. An older light would keep them on another chat.
    list.activeId = ticketId !== null && ticketId in list.rows ? ticketId : null;
    mobileScreen.value = 'thread';
}

// FR-04/FR-29/T-02 (ADR 0033): the live feed — new messages, tickets, counts and rights.
const live = useLiveInbox({
    address: props.realtime,
    tenantId: props.tenantId,
    userId: props.userId,
    xsrf: workspaceXsrf,
    conversationId: activeThread,
    openIds: () => [activeThread.value ?? '', ...panelTickets.value.map((ticket) => ticket.id)],
});

// S08 escalation #3 part 2: the LIVE badge + the panel's customer anchor.
// The initial values come from the server render (the same CustomerTabBadge
// brain); every client-side thread switch re-asks through the badge door —
// one derivation, two doors (E03: the unpermitted answer is false server-side).
const liveBadges = ref<{ customer: boolean; copilot: boolean }>({ ...props.tabBadges });
const panelCustomerId = ref<string | null>(null);
// Doc 08 FR-21/FR-12: the tab and its dot follow the open conversation. While the look-up runs, and when
// it fails, they show nobody.
const customerLookup = ref<'loading' | 'failed' | null>(null);
let customerQuestion = 0;
async function lookUpCustomer(): Promise<void> {
    const question = ++customerQuestion; // answers can overtake each other: only the last question counts
    const conversationId = activeThread.value;
    panelCustomerId.value = null;
    customerLookup.value = conversationId === null ? null : 'loading';
    if (conversationId === null) return;
    try {
        const answer = await fetch(
            `/api/staff/customers/tab-badge?conversation_id=${conversationId}`,
            { headers: { Accept: 'application/json' } },
        );
        if (!answer.ok) throw new Error(String(answer.status));
        const data = (await answer.json()) as { customer: boolean; customer_id: string | null };
        if (question !== customerQuestion) return;
        liveBadges.value = { ...liveBadges.value, customer: data.customer };
        panelCustomerId.value = data.customer_id;
        customerLookup.value = null;
    } catch {
        if (question === customerQuestion) customerLookup.value = 'failed';
    }
}
watch(activeThread, () => {
    liveBadges.value = { ...liveBadges.value, customer: false };
    void lookUpCustomer();
});
void lookUpCustomer(); // the first chat keeps the dot the server rendered for it
const customerPanelRef = ref<InstanceType<typeof CustomerPanel> | null>(null);
const customerTab = ref<'profile' | 'notes' | 'files'>('profile'); // stays chosen from customer to customer
/** Saved for this customer. By then another chat may be open: of somebody else, or of the same person. */
function customerSaved(customerId: string, change: { display_name?: string | null }): void {
    const name = change.display_name;
    if (panelCustomerId.value === customerId) {
        customerPanelRef.value?.take(change);
        if (typeof name === 'string') threadPaneRef.value?.rename(name.trim());
    }
    // A thread that was asked for before the save may still bring the old name: ask once more.
    if (typeof name === 'string') connection.threadLiveTick += 1;
}

function openThread(payload: { ticketId: string; conversationId: string }): void {
    openChat(payload.conversationId, payload.ticketId);
}

// FR-23: ⌘K / Ctrl-K opens the palette — since step 13 it rides the ONE
// FR-31 dispatcher (lib/shortcuts) with every other binding.
const paletteOpen = ref(false);

const paletteViews = computed(() =>
    props.views.map((v) => ({ key: v.key, label: props.t.views[v.key] ?? v.key })),
);
const paletteSaved = computed(() => props.savedViews.map((v) => ({ id: v.id, name: v.name })));

function onPaletteView(key: string): void {
    // A saved-view id (uuid) vs a system key — saved views render through
    // the same list door since step 12 wired 'saved:{id}'.
    activeView.value = key.includes('-') ? 'saved:' + key : key;
    paletteOpen.value = false;
}
function onPaletteThread(conversationId: string, ticketId: string): void {
    openChat(conversationId, ticketId);
    paletteOpen.value = false;
}

// FR-25: a message hit opens ANCHORED + highlighted.
function onPaletteMessage(payload: { conversationId: string; messageId: string }): void {
    openChat(payload.conversationId, null, payload.messageId);
    paletteOpen.value = false;
}

// Palette actions are REAL DOORS: resolve rides the FR-21 transition door
// on the active thread; Away rides the FR-28 status door.
async function onPaletteAction(id: string): Promise<void> {
    paletteOpen.value = false;
    const link = props.links.find((one) => 'open-' + one.key === id);
    if (link) {
        window.location.href = link.href;
        return;
    }
    if (id === 'new-ticket') {
        openNewTicket();
        return;
    }
    if (id === 'toggle-density') {
        setDensity(density.value === 'comfortable' ? 'compact' : 'comfortable');
        return;
    }
    if (id === 'set-away') {
        await fetch('/inbox/status', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': workspaceXsrf(),
            },
            body: JSON.stringify({ status: 'away', reason: 'manual' }),
        });
        return;
    }
    if (id === 'resolve-active' && activeThread.value) {
        await fetch(`/inbox/thread/${activeThread.value}/transition`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': workspaceXsrf(),
            },
            body: JSON.stringify({ to: 'resolve', ticket_id: activeTicketId.value }),
        });
    }
}

// ── FR-06: the saved-view editor (step 12) ─────────────────────────────────
const editorOpen = ref(false);
const editorTarget = ref<{
    id: string | null;
    name: string;
    filters: Record<string, unknown>;
    sort: { by?: string; dir?: string };
} | null>(null);

async function openEditor(viewId: string | null): Promise<void> {
    if (viewId === null) {
        editorTarget.value = { id: null, name: '', filters: {}, sort: {} };
        editorOpen.value = true;
        return;
    }
    // Prefill from the index door (raw definition JSON per row).
    const response = await fetch('/inbox/views', { headers: { Accept: 'application/json' } });
    if (!response.ok) return;
    const body = (await response.json()) as {
        views: { id: string; name: string; filters: string; sort: string }[];
    };
    const row = body.views.find((v) => v.id === viewId);
    if (!row) return;
    editorTarget.value = {
        id: row.id,
        name: row.name,
        filters: JSON.parse(row.filters) as Record<string, unknown>,
        sort: JSON.parse(row.sort) as { by?: string; dir?: string },
    };
    editorOpen.value = true;
}

// FR-06: shared views are read-only — duplicate mints an editable copy
// through the step-4 door, then the editor opens on it.
async function duplicateView(viewId: string): Promise<void> {
    const response = await fetch(`/inbox/views/${viewId}/duplicate`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': workspaceXsrf() },
    });
    if (!response.ok) return;
    const body = (await response.json()) as { id: string };
    router.reload({ only: ['savedViews'] });
    await openEditor(body.id);
}

function onEditorSaved(): void {
    editorOpen.value = false;
    router.reload({ only: ['savedViews'] });
    // The open list may be the edited one: ask again, or it shows the old filters under the new view.
    if (activeView.value === 'saved:' + editorTarget.value?.id) connection.viewRefetchTick += 1;
}

function workspaceXsrf(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

// FR-30: refresh is USER-initiated, never forced (the banner's own button).
function reloadPage(): void {
    window.location.reload();
}

// §9 density → the row-height variable list rows (step 9) consume.
const density = computed(() => prefsStore.density);
function setDensity(value: 'comfortable' | 'compact'): void {
    prefsStore.setDensity(value);
}

// ══ FR-31 (step 13): the keyboard map — one dispatcher over lib/shortcuts ══
const list = useLiveList();
const overlayOpen = ref(false);
const coachOpen = ref(false);

// B2-S03 (step 14): the ticket rows the open thread lifted up — the
// property panel renders the LAST row (the thread's live ticket).
type PanelTicketRow = Record<string, unknown> & {
    id: string;
    number: number | string;
    status: string;
};
const panelTickets = ref<PanelTicketRow[]>([]);
// D1: switching threads empties the panel INTO A SKELETON, never a stale
// ticket — the loading state is a shape, not a lie about the old data.
const panelLoading = ref(false);
// Each thread LIFT bumps this — the panel's timeline reloads even when the
// same ticket reopens (its own watch keys on ticket id + this tick).
const panelLoadTick = ref(0);
watch(
    () => activeThread.value,
    () => {
        panelTickets.value = [];
        seenTicketIds = null;
        panelLoading.value = activeThread.value !== null;
    },
);
const PANEL_LIVE = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];
const isLive = (row: PanelTicketRow): boolean => PANEL_LIVE.includes(row.status);
// "Newest" and "after" are DB times (C-11): the server sends the rows in the order of created_at.
const newest = (rows: PanelTicketRow[]): PanelTicketRow | null =>
    rows.filter(isLive).at(-1) ?? rows.at(-1) ?? null;
const time = (stamp: unknown): number => Date.parse(String(stamp));
// ADR 0045: the panel belongs to the ticket the chat was opened by (openedChat); without one, to the
// newest live ticket. It stays there: a ticket that is closed, by anybody, does not put another one
// under the agent's hand. Only a ticket that BEGINS after that, and after the click, takes its place.
function onThreadTickets(rows: PanelTicketRow[]): void {
    const shown = rows.find((row) => row.id === openedChat.value?.ticketId);
    const seen = seenTicketIds;
    if (shown === undefined) {
        showTicket(newest(rows)?.id ?? null);
    } else if (!isLive(shown) && seen !== null) {
        const ended = time(shown.resolved_at ?? shown.closed_at ?? shown.spam_marked_at);
        const next = rows
            .filter((row) => isLive(row) && !seen.has(row.id) && time(row.created_at) > ended)
            .at(-1);
        if (next) showTicket(next.id);
    }
    seenTicketIds = new Set(rows.map((row) => row.id));
    panelTickets.value = rows;
    panelLoading.value = false;
    panelLoadTick.value += 1;
}
/** Another ticket of the open chat. The light goes with it: the keys act on the lit row. */
function showTicket(id: string | null): void {
    const opened = openedChat.value;
    if (opened === null) return;
    if (list.activeId !== null && list.activeId === opened.ticketId) {
        list.activeId = id !== null && id in list.rows ? id : null;
    }
    opened.ticketId = id;
}
const panelTicket = computed(
    () =>
        (panelTickets.value.find((row) => row.id === openedChat.value?.ticketId) ?? null) as never,
);
const panelTicketId = computed(() => (panelTicket.value as PanelTicketRow | null)?.id ?? null);
// ⌘K names the ticket its action works on; while the thread loads, none is named.
const activeTicketMeta = computed(() => {
    const ticket = panelTicket.value as PanelTicketRow | null;
    return ticket === null ? null : { number: ticket.number };
});
// FS-01 (step 14): the staleness banner's live state — seeded by the page
// prop, refreshed by every 30 s heartbeat. The banner needs BOTH staleness
// past the threshold AND pending work (a quiet stack is not an outage).
const projectorStale = ref<{ stale: number | null; pending: boolean }>({
    stale: props.projectorStaleSeconds,
    // The prop alone cannot know about pending work — until the first
    // heartbeat answers, an aged-but-idle stack must not banner.
    pending: false,
});
// Doc 05 FR-09/SEC-04: the page's answer first, then every heartbeat's.
const liveConnectionAlerts = ref<ConnectionAlert[]>(props.connectionAlerts ?? []);
function onStaleness(payload: { stale: number | null; pending: boolean }): void {
    projectorStale.value = payload;
}
const staleBannerVisible = computed(
    () =>
        projectorStale.value.stale !== null &&
        projectorStale.value.stale > 30 &&
        projectorStale.value.pending,
);
const staleAsOf = computed(() => {
    const stale = projectorStale.value.stale ?? 0;
    const asOf = new Date(Date.now() + serverClockOffsetMs() - stale * 1000);
    return new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' }).format(asOf);
});

// D7: the lost race's offered next move — Unassigned, top row lit.
// B1-S04: the merge dialog over the selection.
const mergeOpen = ref(false);
// B1-S04 operation dialogs (step 14): escalate / mark-as-spam.
const operationOpen = ref(false);
const operationKind = ref<'escalate' | 'spam'>('escalate');
const operationTicketId = ref('');
function openOperation(payload: { kind: 'escalate' | 'spam'; ticketId: string }): void {
    operationKind.value = payload.kind;
    operationTicketId.value = payload.ticketId;
    operationOpen.value = true;
}
// Doc 07 FR-03 / Doc 06 FR-12: "+ New ticket" is about the chat that is open, else about one the agent finds.
const newTicketOpen = ref(false);
const newTicketFor = ref<string | null>(null);
function openNewTicket(): void {
    newTicketFor.value = conversationOnScreen.value;
    newTicketOpen.value = true;
}
function showTicketOf(conversationId: string, ticketId: string): void {
    newTicketOpen.value = false;
    openChat(conversationId, ticketId);
}
function onTicketCreated(ticketId: string, conversationId: string, message: string): void {
    // Made, but for another team or for routing to give out: this agent has nothing to open.
    if (ticketId === '') newTicketOpen.value = false;
    else showTicketOf(conversationId, ticketId);
    toast(message);
    onPanelChanged();
}
// B1-S04 transfer (Doc 06 FR-22).
const transferTicket = ref<{ id: string; number: number | string } | null>(null);
function openTransfer(): void {
    const ticket = panelTicket.value as PanelTicketRow | null;
    if (ticket !== null) transferTicket.value = { id: ticket.id, number: ticket.number };
}
function onTransferred(message: string): void {
    transferTicket.value = null;
    toast(message);
    onPanelChanged();
}
// B1-S04 split + C7 unmerge (step 14): selection arms in the thread, the
// dialog lives here; the cap card opens DIRECTLY when 3 are already live.
const splitArmTick = ref(0);
const splitUnmergeOpen = ref(false);
const splitUnmergeKind = ref<'split' | 'unmerge'>('split');
const splitMessageIds = ref<string[]>([]);
const splitTicketId = ref('');
function onOpenSplit(): void {
    const ticket = panelTicket.value as { id?: string; linked_work?: unknown[] } | null;
    splitTicketId.value = String(ticket?.id ?? '');
    if ((ticket?.linked_work?.length ?? 0) >= 3) {
        splitUnmergeKind.value = 'split';
        splitMessageIds.value = [];
        splitUnmergeOpen.value = true;
        return;
    }
    splitArmTick.value += 1;
}
function onSplitSelection(payload: { ticketId: string; messageIds: string[] }): void {
    splitTicketId.value = payload.ticketId;
    splitMessageIds.value = payload.messageIds;
    splitUnmergeKind.value = 'split';
    splitUnmergeOpen.value = true;
}
function onOpenUnmerge(): void {
    const ticket = panelTicket.value as { id?: string } | null;
    splitTicketId.value = String(ticket?.id ?? '');
    splitUnmergeKind.value = 'unmerge';
    splitUnmergeOpen.value = true;
}
const mergeIds = ref<string[]>([]);
function openMerge(): void {
    mergeIds.value = [...list.selectedInView];
    mergeOpen.value = mergeIds.value.length >= 2;
}
function onMerged(): void {
    list.clearSelection();
    onPanelChanged();
}
function onClaimNext(): void {
    activeView.value = 'unassigned';
    list.activeId = null;
    list.activateStep(1);
}
function onPanelChanged(): void {
    connection.viewRefetchTick += 1;
    connection.threadRefetchTick += 1;
}
const actionToast = ref('');

// The map's ticket actions target the ACTIVE LIST ROW when one is lit,
// else the open thread's ticket (Gmail's semantics, US-01's shift): the one the panel shows,
// and until the thread is loaded the one it was opened by.
const activeTicketId = computed(() => openedChat.value?.ticketId ?? null);
// D1 (advisor ruling 2026-08-13): a lit id whose row has LEFT the view is
// not "lit" — the store clears it on refetch/flush, and these resolvers
// fall back to the open thread rather than dereferencing a ghost. The old
// shape returned null there, and every ticket action after a keyboard
// claim (the claim-refetch drops the row) became a silent no-op — the
// defect that left all sixty shift tickets claimed-but-unresolved.
function currentTicketId(): string | null {
    if (list.activeId && list.rows[list.activeId]) {
        return list.activeId;
    }
    return activeTicketId.value;
}
function currentConversationId(): string | null {
    if (list.activeId) {
        const row = list.rows[list.activeId];
        if (row) return String(row.conversation_id);
    }
    return activeThread.value;
}
// BR-01: an action with no target anywhere (no lit row, no open thread)
// says so instead of doing nothing.
function requireTarget(id: string | null): boolean {
    if (id !== null) return true;
    toast(props.t.shortcuts.no_target ?? '');
    return false;
}

function toast(message: string): void {
    actionToast.value = message;
    setTimeout(() => {
        if (actionToast.value === message) actionToast.value = '';
    }, 4_000);
}

function composerCommand(command: string): void {
    window.dispatchEvent(new CustomEvent('inbox:composer-command', { detail: { command } }));
}

// ── The action palettes (A/P/T/S) on the step-13 doors ────────────────────
const palette = ref<{
    kind: 'assign' | 'priority' | 'tags' | 'snooze' | null;
    items: PaletteItem[];
    currentTags: string[];
}>({ kind: null, items: [], currentTags: [] });

// What the open palette works on. It is fixed when the palette opens (as the bulk one's target is):
// a row that leaves the list, or another chat, does not change it any more.
type ActionTarget = { ticketId: string | null; conversationId: string | null };
let actionTarget: ActionTarget = { ticketId: null, conversationId: null };
function targetNow(): ActionTarget {
    return { ticketId: currentTicketId(), conversationId: currentConversationId() };
}

// The list always belongs to the LATEST search, whatever order the answers arrive in: a new
// search empties it at once, and an answer to any older search (or to a palette closed since)
// is dropped. Row and bulk palettes both come through here.
let latestSearch = 0;
const paletteSearching = ref(false);
async function searchPalette(
    url: string,
    toItems: (body: unknown) => PaletteItem[],
): Promise<void> {
    const mine = ++latestSearch;
    paletteSearching.value = true;
    palette.value.items = [];
    let items: PaletteItem[] = [];
    try {
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        if (response.ok) items = toItems(await response.json());
    } finally {
        if (mine === latestSearch) {
            paletteSearching.value = false;
            palette.value.items = items;
        }
    }
}

function closeActionPalette(): void {
    latestSearch++;
    paletteSearching.value = false;
    palette.value = { kind: null, items: [], currentTags: [] };
    paletteBulk.value = false;
}

async function openAssignPalette(): Promise<void> {
    if (!props.can.tickets_assign || !requireTarget(currentTicketId())) return;
    actionTarget = targetNow();
    palette.value = { kind: 'assign', items: [], currentTags: [] };
    await searchAssignees('');
}
function searchAssignees(q: string): Promise<void> {
    return searchPalette('/inbox/assignees?q=' + encodeURIComponent(q), (body) =>
        (body as { assignees: { id: string; name: string }[] }).assignees.map((a) => ({
            id: a.id,
            label: a.name,
        })),
    );
}

function openPriorityPalette(): void {
    if (!props.can.tickets_priority_change || !requireTarget(currentTicketId())) return;
    actionTarget = targetNow();
    palette.value = {
        kind: 'priority',
        currentTags: [],
        items: (['urgent', 'high', 'normal', 'low'] as const).map((level) => ({
            id: level,
            label: props.t.action_palette['priority_' + level] ?? level,
        })),
    };
}

async function openTagPalette(): Promise<void> {
    if (!props.can.tickets_tags_manage || !requireTarget(currentTicketId())) return;
    actionTarget = targetNow();
    const id = actionTarget.ticketId;
    const row = id ? list.rows[id] : null;
    palette.value = {
        kind: 'tags',
        items: [],
        currentTags: Array.isArray(row?.tags) ? (row?.tags as string[]) : [],
    };
    await searchTags('');
}
function searchTags(q: string): Promise<void> {
    return searchPalette('/inbox/tags/suggest?q=' + encodeURIComponent(q), (body) =>
        (body as { tags: string[] }).tags
            .filter((tag) => !palette.value.currentTags.includes(tag))
            .map((tag) => ({ id: tag, label: tag })),
    );
}

function openSnoozePalette(): void {
    if (!props.can.tickets_status_change || !requireTarget(currentConversationId())) return;
    actionTarget = targetNow();
    palette.value = {
        kind: 'snooze',
        currentTags: [],
        items: [
            {
                id: 'pending_customer',
                label: props.t.action_palette.snooze_pending ?? '',
                hint: props.t.action_palette.snooze_hint ?? '',
            },
        ],
    };
}

async function onPalettePick(id: string): Promise<void> {
    const kind = palette.value.kind;
    const { ticketId, conversationId } = actionTarget;
    // Unit D: a bulk-armed palette routes its pick into the bulk flow —
    // the SAME picker component, a different door (no second implementation).
    if (paletteBulk.value && (kind === 'assign' || kind === 'priority' || kind === 'tags')) {
        closeActionPalette();
        onBulkParamPicked(kind, id);
        return;
    }
    closeActionPalette();
    if (kind === 'assign' && ticketId) {
        const result = await runCommand({
            optimistic: () => null,
            execute: () =>
                fetch(`/inbox/t/${ticketId}/assign`, {
                    method: 'POST',
                    headers: actionHeaders(),
                    body: JSON.stringify({ assignee_id: id }),
                }),
            rollback: () => undefined,
        });
        finishRowAction(result.ok, ticketId, result.code);
        return;
    }
    if (kind === 'priority' && ticketId) {
        // T-06: optimistic priority patch, rolled back visibly on refusal.
        const result = await runCommand({
            optimistic: () => {
                const row = list.rows[ticketId];
                const previous = row?.priority;
                if (row) row.priority = id;
                return previous;
            },
            execute: () =>
                fetch(`/inbox/t/${ticketId}/priority`, {
                    method: 'POST',
                    headers: actionHeaders(),
                    body: JSON.stringify({ priority: id }),
                }),
            rollback: (previous) => {
                const row = list.rows[ticketId];
                if (row) row.priority = previous;
            },
        });
        finishRowAction(result.ok, ticketId, result.code);
        return;
    }
    if (kind === 'tags' && ticketId) {
        const result = await runCommand({
            optimistic: () => null,
            execute: () =>
                fetch(`/inbox/t/${ticketId}/tags/add`, {
                    method: 'POST',
                    headers: actionHeaders(),
                    body: JSON.stringify({ tags: [id] }),
                }),
            rollback: () => undefined,
        });
        finishRowAction(result.ok, ticketId, result.code);
        return;
    }
    if (kind === 'snooze' && conversationId) {
        const result = await runCommand({
            optimistic: () => null,
            execute: () =>
                fetch(`/inbox/thread/${conversationId}/transition`, {
                    method: 'POST',
                    headers: actionHeaders(),
                    body: JSON.stringify({ to: 'pending_customer', ticket_id: ticketId }),
                }),
            rollback: () => undefined,
        });
        finishRowAction(result.ok, ticketId, result.code);
    }
}

async function onPaletteRemoveTag(tag: string): Promise<void> {
    const { ticketId } = actionTarget;
    if (!ticketId) return;
    palette.value.currentTags = palette.value.currentTags.filter((current) => current !== tag);
    const result = await runCommand({
        optimistic: () => null,
        execute: () =>
            fetch(`/inbox/t/${ticketId}/tags/remove`, {
                method: 'POST',
                headers: actionHeaders(),
                body: JSON.stringify({ tags: [tag] }),
            }),
        rollback: () => undefined,
    });
    finishRowAction(result.ok, ticketId, result.code);
}

function onPaletteSearch(q: string): void {
    if (palette.value.kind === 'assign') void searchAssignees(q);
    if (palette.value.kind === 'tags') void searchTags(q);
}

function actionHeaders(): Record<string, string> {
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': workspaceXsrf(),
    };
}

// ── Unit D (C15/C16): bulk execution over the step-7 machinery ────────────
// The bar names the verb; params come through the SAME A/P/T palette in a
// bulk-armed mode; close (and anything over the drawn 50 line) confirms via
// C16; execution rides the token door when "select all in view" minted one,
// else the id-based /inbox/bulk door; C15's drawer watches the job ids.
const paletteBulk = ref(false);
const bulkPending = ref<{ action: string; params: Record<string, unknown> } | null>(null);
const bulkConfirm = ref<{ action: string; count: number; openWindows: number | null } | null>(null);
const bulkDrawer = ref<{ jobIds: string[]; skipped: number; action: string } | null>(null);

// What a group action works on. It is fixed when the action begins: the palette, the confirm
// box and the run use only this, whatever is marked or answered after that moment.
type BulkTarget = {
    tokenId: string | null;
    ticketIds: string[];
    count: number;
    openWindows: number | null;
};
let bulkTarget: BulkTarget | null = null;

function markedNow(): BulkTarget | null {
    // Token selections carry the mint's SERVER count; id selections count
    // the server-sent window stamps on the rows the user selected (every
    // selected row was rendered, so its stamp is cached), compared against
    // the EC-07 server-now anchor — never the raw client clock.
    const token = list.selectionToken;
    if (token) {
        return {
            tokenId: token.id,
            ticketIds: [],
            count: token.count,
            openWindows: token.open_windows ?? null,
        };
    }
    const ticketIds = [...list.selected];
    if (ticketIds.length === 0) return null;
    let open = 0;
    for (const id of ticketIds) {
        const stamp = list.rows[id]?.window_expires_at;
        if (typeof stamp === 'string' && new Date(stamp).getTime() > serverNowMs()) {
            open += 1;
        }
    }
    return { tokenId: null, ticketIds, count: ticketIds.length, openWindows: open };
}

function onBulkAction(kind: 'assign' | 'tag' | 'priority' | 'close'): void {
    bulkTarget = markedNow();
    if (!bulkTarget) return;
    if (kind === 'close') {
        // Close always confirms (B5's weight for a wide status mutation);
        // the typed phrase arms itself above the 50 line inside the dialog.
        bulkPending.value = { action: 'close', params: {} };
        bulkConfirm.value = {
            action: 'close',
            count: bulkTarget.count,
            openWindows: bulkTarget.openWindows,
        };
        return;
    }
    // assign / tag / priority: pick the param through the house palette.
    paletteBulk.value = true;
    if (kind === 'assign') {
        palette.value = { kind: 'assign', items: [], currentTags: [] };
        void searchAssignees('');
    } else if (kind === 'priority') {
        palette.value = {
            kind: 'priority',
            currentTags: [],
            items: (['urgent', 'high', 'normal', 'low'] as const).map((level) => ({
                id: level,
                label: props.t.action_palette['priority_' + level] ?? level,
            })),
        };
    } else {
        palette.value = { kind: 'tags', items: [], currentTags: [] };
        void searchTags('');
    }
}

function onBulkParamPicked(kind: 'assign' | 'priority' | 'tags', id: string): void {
    if (!bulkTarget) return;
    const action = kind === 'assign' ? 'assign' : kind === 'priority' ? 'priority' : 'tag';
    const params =
        kind === 'assign'
            ? { assignee_id: id }
            : kind === 'priority'
              ? { priority: id }
              : { tags: [id] };
    bulkPending.value = { action, params };
    if (bulkTarget.count > 50) {
        // C16: above the drawn line the operation is typed, not clicked.
        bulkConfirm.value = {
            action,
            count: bulkTarget.count,
            openWindows: bulkTarget.openWindows,
        };
    } else {
        void executeBulk();
    }
}

async function executeBulk(): Promise<void> {
    const pending = bulkPending.value;
    const target = bulkTarget;
    if (!pending || !target) return;
    bulkPending.value = null;
    bulkConfirm.value = null;
    const response = target.tokenId
        ? await fetch(`/inbox/selections/${target.tokenId}/execute`, {
              method: 'POST',
              headers: actionHeaders(),
              body: JSON.stringify({ action: pending.action, params: pending.params }),
          })
        : await fetch('/inbox/bulk', {
              method: 'POST',
              headers: actionHeaders(),
              body: JSON.stringify({
                  action: pending.action,
                  ticket_ids: target.ticketIds,
                  params: pending.params,
              }),
          });
    if (response.ok) {
        const body = (await response.json()) as { skipped: number; bulk_job_ids: string[] };
        bulkDrawer.value = {
            jobIds: body.bulk_job_ids,
            skipped: body.skipped,
            action: pending.action,
        };
        list.clearSelection();
        connection.viewRefetchTick += 1;
    } else {
        const problem = (await response.json().catch(() => null)) as { code?: string } | null;
        toast(
            (props.t.shortcuts.action_refused ?? '').replace(':reason', problem?.code ?? 'error'),
        );
    }
}

function onBulkRetried(newJobIds: string[], skipped: number): void {
    const action = bulkDrawer.value?.action ?? 'close';
    bulkDrawer.value = { jobIds: newJobIds, skipped, action };
}

// After any row action: refetch the view (the row may move or leave) and
// surface refusals (BR-01 — visible, never silent).
function finishRowAction(ok: boolean, ticketId: string | null, code: string | null): void {
    void ticketId;
    connection.viewRefetchTick += 1;
    connection.threadRefetchTick += 1;
    if (!ok) {
        toast((props.t.shortcuts.action_refused ?? '').replace(':reason', code ?? 'error'));
    }
}

// I — claim, the T-06 showcase: the row optimistically becomes mine and the
// loser's rollback names the winner (FR-16's race message).
async function claimActive(): Promise<void> {
    if (!props.can.tickets_assign_self) return;
    const ticketId = currentTicketId();
    if (!requireTarget(ticketId)) return;
    if (!ticketId) return; // narrowing for the closures below
    const result = await runCommand({
        optimistic: () => {
            const row = list.rows[ticketId];
            const previous = row?.assignee_id;
            if (row) row.assignee_id = props.userId;
            return previous;
        },
        execute: () =>
            fetch(`/inbox/t/${ticketId}/claim`, { method: 'POST', headers: actionHeaders() }),
        rollback: (previous) => {
            const row = list.rows[ticketId];
            if (row) row.assignee_id = previous;
        },
    });
    if (!result.ok && result.code === 'already_claimed') {
        toast(props.t.shortcuts.already_claimed ?? '');
        connection.viewRefetchTick += 1;
        return;
    }
    finishRowAction(result.ok, ticketId, result.code);
}

async function resolveActive(): Promise<void> {
    if (!props.can.tickets_status_change) return;
    const { ticketId, conversationId } = targetNow();
    if (!requireTarget(conversationId)) return;
    if (!conversationId) return; // narrowing for the closure below
    const result = await runCommand({
        optimistic: () => null,
        execute: () =>
            fetch(`/inbox/thread/${conversationId}/transition`, {
                method: 'POST',
                headers: actionHeaders(),
                body: JSON.stringify({ to: 'resolve', ticket_id: ticketId }),
            }),
        rollback: () => undefined,
    });
    finishRowAction(result.ok, ticketId, result.code);
}

function shortcutEscape(): void {
    if (overlayOpen.value) {
        overlayOpen.value = false;
        return;
    }
    if (bulkConfirm.value) {
        bulkConfirm.value = bulkPending.value = null;
        return;
    }
    if (palette.value.kind !== null) {
        closeActionPalette();
        return;
    }
    if (paletteOpen.value) {
        paletteOpen.value = false;
        return;
    }
    if (drawerOpen.value) {
        drawerOpen.value = false;
        return;
    }
    if (list.selected.length > 0) {
        list.clearSelection();
        return;
    }
    list.activeId = null;
}

let detachShortcuts: (() => void) | null = null;
onMounted(() => {
    detachShortcuts = attachShortcuts({
        listNext: () => list.activateStep(1),
        listPrev: () => list.activateStep(-1),
        openActive: () => {
            const id = list.activeId;
            const row = id ? list.rows[id] : null;
            if (id && row) {
                openChat(String(row.conversation_id), id);
            }
        },
        selectActive: () => {
            if (list.activeId) list.toggleSelect(list.activeId);
        },
        rangeSelectActive: () => {
            if (!list.activeId) return;
            const anchor = list.selected[list.selected.length - 1];
            if (anchor) {
                list.rangeSelect(anchor, list.activeId);
            } else {
                list.toggleSelect(list.activeId);
            }
        },
        escape: shortcutEscape,
        goUnassigned: () => (activeView.value = 'unassigned'),
        goMyOpen: () => (activeView.value = 'my_open'),
        goSlaAtRisk: () => (activeView.value = 'sla_at_risk'),
        goMentions: () => (activeView.value = 'mentions'),
        openPalette: () => {
            // One window at a time: the search never opens behind another one.
            overlayOpen.value = false;
            if (palette.value.kind !== null) closeActionPalette();
            paletteOpen.value = true;
        },
        assignToMe: () => void claimActive(),
        assignPalette: () => void openAssignPalette(),
        resolve: () => void resolveActive(),
        priorityPalette: openPriorityPalette,
        tagPalette: () => void openTagPalette(),
        snoozePalette: openSnoozePalette,
        focusReply: () => composerCommand('focus-reply'),
        noteMode: () => composerCommand('note-mode'),
        send: () => composerCommand('send'),
        sendAndResolve: () => composerCommand('send-resolve'),
        openOverlay: () => (overlayOpen.value = true),
    });

    // §8 first-run: the coach marks show until dismissed forever.
    if (!prefsStore.coachDismissed) {
        coachOpen.value = true;
    }
});
onBeforeUnmount(() => detachShortcuts?.());

function dismissCoach(): void {
    coachOpen.value = false;
    prefsStore.setCoachDismissed(true);
}
</script>

<template>
    <div
        class="flex h-[calc(100vh-var(--standing-h,0px))] flex-col"
        data-testid="inbox-workspace"
        :data-density="density"
        :data-build-id="buildId"
        :style="{
            background: 'var(--ds-page-bg)',
            '--inbox-row-height': density === 'compact' ? '52px' : '64px',
        }"
    >
        <!-- §13 / B12-A01 AC-02: skip links — first tab on a cold load
             reveals the first, and it jumps PAST the rail into the list. -->
        <div class="skip-links">
            <a href="#inbox-list" class="skip-link" data-testid="skip-to-list">{{
                t.shell.skip_to_list
            }}</a>
            <a href="#inbox-thread" class="skip-link">{{ t.shell.skip_to_thread }}</a>
            <a href="#inbox-context" class="skip-link">{{ t.shell.skip_to_context }}</a>
        </div>

        <SavedViewEditor
            :open="editorOpen"
            :t="t.views_editor"
            :can-share="can.views_share"
            :editing="editorTarget"
            @close="editorOpen = false"
            @saved="onEditorSaved"
        />

        <CommandPalette
            :open="paletteOpen"
            :views="paletteViews"
            :saved-views="paletteSaved"
            :recent-searches="prefsStore.recentSearches"
            :active-ticket="activeTicketMeta"
            :can-create-ticket="can.tickets_create"
            :links="links"
            :t="t.palette"
            @close="paletteOpen = false"
            @select-view="onPaletteView"
            @open-thread="onPaletteThread"
            @open-message="onPaletteMessage"
            @action="onPaletteAction"
            @remember-search="(q: string) => prefsStore.rememberSearch(q)"
        />

        <!-- FR-31 (step 13): the ? overlay, the A/P/T/S palettes, first-run. -->
        <ShortcutOverlay
            :open="overlayOpen"
            :t="t.shortcuts"
            @close="overlayOpen = false"
            @open-coach="
                () => {
                    overlayOpen = false;
                    coachOpen = true;
                }
            "
        />
        <ActionPalette
            :open="palette.kind !== null"
            :kind="palette.kind"
            :title="palette.kind ? (t.action_palette['title_' + palette.kind] ?? '') : ''"
            :searchable="palette.kind === 'assign' || palette.kind === 'tags'"
            :items="palette.items"
            :searching="paletteSearching"
            :current-tags="palette.currentTags"
            :t="t.action_palette"
            @close="closeActionPalette"
            @pick="onPalettePick"
            @search="onPaletteSearch"
            @remove-tag="onPaletteRemoveTag"
        />
        <CoachMarks :open="coachOpen" :t="t.coach" @dismiss="dismissCoach" />
        <MergeDialog
            :open="mergeOpen"
            :ticket-ids="mergeIds"
            :t="t.ticket_panel"
            :xsrf="workspaceXsrf"
            @close="mergeOpen = false"
            @merged="onMerged"
        />
        <!-- Unit D: C16's confirm (typed above the 50 line) + C15's drawer. -->
        <BulkConfirmDialog
            :open="bulkConfirm !== null"
            :action="bulkConfirm?.action ?? 'close'"
            :count="bulkConfirm?.count ?? 0"
            :open-windows="bulkConfirm?.openWindows ?? null"
            :t="t.bulk"
            @close="((bulkConfirm = null), (bulkPending = null))"
            @confirm="void executeBulk()"
        />
        <BulkProgressDrawer
            :open="bulkDrawer !== null"
            :job-ids="bulkDrawer?.jobIds ?? []"
            :skipped="bulkDrawer?.skipped ?? 0"
            :action="bulkDrawer?.action ?? 'close'"
            :mobile="isMobile"
            :t="t.bulk"
            :xsrf="workspaceXsrf"
            @close="((bulkDrawer = null), (connection.viewRefetchTick += 1))"
            @retried="onBulkRetried"
        />
        <OperationDialog
            :open="operationOpen"
            :kind="operationKind"
            :ticket-id="operationTicketId"
            :t="t.ticket_panel"
            :xsrf="workspaceXsrf"
            @close="operationOpen = false"
            @done="onPanelChanged"
        />
        <NewTicketDialog
            v-if="newTicketOpen"
            :conversation-id="newTicketFor"
            :can="can"
            :t="t.ticket_dialogs"
            :priorities="t.ticket_panel"
            :xsrf="workspaceXsrf"
            @close="newTicketOpen = false"
            @open-ticket="(id, conversationId) => showTicketOf(conversationId, id)"
            @created="onTicketCreated"
        />
        <TransferDialog
            v-if="transferTicket !== null"
            :ticket-id="transferTicket.id"
            :ticket-number="transferTicket.number"
            :can-note="can.tickets_note"
            :t="t.ticket_dialogs"
            :xsrf="workspaceXsrf"
            @close="transferTicket = null"
            @done="onTransferred"
        />
        <SplitUnmergeDialog
            :open="splitUnmergeOpen"
            :kind="splitUnmergeKind"
            :ticket-id="splitTicketId"
            :ticket-number="(panelTicket as { number?: number | string } | null)?.number ?? null"
            :message-ids="splitMessageIds"
            :linked-work="(panelTicket as { linked_work?: never[] } | null)?.linked_work ?? []"
            :unmerge-until="
                (panelTicket as { unmerge_until?: string | null } | null)?.unmerge_until ?? null
            "
            :merged-message-count="
                (panelTicket as { merged_message_count?: number | null } | null)
                    ?.merged_message_count ?? null
            "
            :merged-into-number="
                (panelTicket as { merged_into_number?: number | string | null } | null)
                    ?.merged_into_number ?? null
            "
            :t="t.ticket_panel"
            :xsrf="workspaceXsrf"
            @close="splitUnmergeOpen = false"
            @done="onPanelChanged"
            @split-instead="
                () => {
                    splitUnmergeOpen = false;
                    splitArmTick += 1;
                }
            "
        />
        <p
            v-if="actionToast"
            data-testid="action-toast"
            role="status"
            class="fixed bottom-4 start-1/2 z-50 -translate-x-1/2 rounded-md px-3 py-2 text-xs shadow-lg"
            :style="{ background: 'var(--ds-text-ink)', color: 'var(--ds-page-bg)' }"
        >
            {{ actionToast }}
        </p>

        <TopBar
            :tenant-name="tenantName"
            :health="health"
            :can-create-ticket="can.tickets_create"
            :density="density"
            :bell-unread="bellUnread"
            :muted-until="prefsStore.mutedUntil"
            :agent-status="agentStatus"
            :away-idle-minutes="awayIdleMinutes"
            :links="links"
            :t="{
                topbar: t.topbar,
                health: t.health,
                density: t.density,
                bell: t.bell,
                status: t.status,
            }"
            @staleness="onStaleness"
            @connection-alerts="(alerts) => (liveConnectionAlerts = alerts)"
            @set-density="setDensity"
            @open-thread="onBellThread"
            @mute="(during) => void prefsStore.mute(during)"
            @open-palette="paletteOpen = true"
            @new-ticket="openNewTicket"
        />
        <!-- Doc 05 FR-09/SEC-04: support accounts that do not work. -->
        <ConnectionAlerts :alerts="liveConnectionAlerts" :link-text="connectionAlertsLink ?? ''" />
        <!-- S09 step 12 (countersigned packet) / AC-08 "bannered": renders ONLY when a kill switch is actually OFF. -->
        <p
            v-if="aiOff.length > 0"
            data-testid="ai-killswitch-banner"
            role="status"
            class="border-b px-3 py-1 text-xs"
            :style="{
                background: 'var(--ds-status-danger-bg)',
                color: 'var(--ds-status-danger-fg)',
                borderColor: 'var(--ds-status-danger-fg)',
            }"
        >
            ✦ {{ aiBannerText() }}
            <!-- P-F1-BANNER (countersigned): the link to the grid — no logic change. -->
            <a
                href="/admin/ai/kill-switches"
                class="underline underline-offset-2"
                data-role="ai-banner-details"
                >{{ tAiFlat.banner_details ?? '' }}</a
            >
        </p>

        <!-- ═══ FR-29/FR-30/FS-05 (step 13): the whole-workspace banner stack
             (B1-S02's drawn strips). Live region: state flips are announced. -->
        <p
            class="sr-only"
            role="status"
            aria-live="polite"
            data-testid="offline-announcement"
            :data-kind="offlineAnnouncementKind"
        >
            {{ offlineAnnouncement }}
        </p>
        <p
            v-if="connection.reconnecting"
            data-testid="reconnecting-pill"
            role="status"
            class="px-3 py-2 text-xs font-semibold"
            :style="{ background: 'var(--ds-window-soon-bg)', color: 'var(--ds-window-soon-fg)' }"
        >
            ◌ {{ t.offline.reconnecting }}
        </p>
        <p
            v-else-if="connection.state === 'offline'"
            data-testid="offline-banner"
            role="status"
            class="px-3 py-2 text-xs font-semibold"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            {{ t.offline.offline_banner }}
        </p>
        <!-- FS-01 (step 14): the drawn "Live updates delayed" banner — the
             projector's freeze made visible, with the correct-as-of time. -->
        <p
            v-if="staleBannerVisible"
            data-testid="projector-stale-banner"
            role="status"
            class="px-3 py-2 text-xs font-semibold"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            {{ (t.offline.stale_banner ?? '').replace(':time', staleAsOf) }}
        </p>
        <p
            v-if="connection.skewDetected"
            data-testid="skew-banner"
            class="flex items-center gap-2 px-3 py-2 text-xs"
            :style="{
                background: 'var(--ds-panel-bg)',
                color: 'var(--ds-text-primary)',
                borderBottom: '1px solid var(--ds-border)',
            }"
        >
            {{ t.offline.new_version }}
            <button
                type="button"
                data-testid="skew-refresh"
                class="ms-auto rounded border px-2 py-0.5 text-[11px] font-semibold"
                :style="{ borderColor: 'var(--ds-border-strong)' }"
                @click="reloadPage"
            >
                {{ t.offline.refresh }}
            </button>
        </p>
        <p
            v-if="connection.storeRebuilt"
            data-testid="store-rebuilt-banner"
            role="status"
            class="px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            {{ t.offline.session_rebuilt }}
            <template v-if="connection.lostFromStore > 0">
                {{
                    (t.offline.sends_lost ?? '').replace(':count', String(connection.lostFromStore))
                }}
            </template>
        </p>
        <!-- Rows from before a waiting send had an owner, or unreadable ones: counted,
             deleted, and said — outside a store rebuild too. -->
        <p
            v-if="connection.lostFromStore > 0 && !connection.storeRebuilt"
            data-testid="sends-lost-notice"
            role="status"
            class="px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            {{ offlineLabel('sends_lost', { count: String(connection.lostFromStore) }) }}
        </p>
        <!-- The server is reachable but does not take the oldest waiting send. The inbox
             stays usable; the sends go out by themselves. -->
        <p
            v-if="connection.state === 'online' && connection.serverWaiting"
            data-testid="server-waiting-line"
            role="status"
            class="px-3 py-2 text-xs font-semibold"
            :style="{ background: 'var(--ds-window-soon-bg)', color: 'var(--ds-window-soon-fg)' }"
        >
            {{
                connection.queued.length === 1
                    ? offlineLabel('server_waiting_one')
                    : offlineLabel('server_waiting', { count: String(connection.queued.length) })
            }}
        </p>
        <!-- BR-01: a refused waiting send is rolled back in the open. Its text is kept on
             the device but never drawn here; the agent puts it back or deletes it. -->
        <div
            v-for="failure in connection.refused"
            :key="failure.id"
            data-testid="flush-failure-banner"
            :data-mode="failure.mode"
            role="status"
            class="flex flex-wrap items-center gap-2 px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            <span data-testid="flush-failure-line">{{ refusedLine(failure) }}</span>
            <!-- The stable code stays visible as a reference (C-04) — after the words,
                 never in their place. -->
            <span
                v-if="failure.reason && failure.reason !== 'send_failed'"
                data-testid="flush-failure-code"
                class="opacity-70"
                >{{ offlineLabel('flush_refused_code', { code: failure.reason }) }}</span
            >
            <KeptDeleteAsk
                v-if="deleteAsk === failure.id"
                class="ms-auto"
                :t="t.offline"
                @yes="deleteKept(failure.id)"
                @no="deleteAsk = null"
            />
            <template v-else>
                <button
                    v-if="!connection.noBoxFor(failure)"
                    type="button"
                    data-testid="flush-failure-restore"
                    class="ms-auto underline"
                    @click="restoreKept(failure)"
                >
                    {{ t.offline.flush_restore }}
                </button>
                <button
                    type="button"
                    data-testid="flush-failure-close"
                    class="underline"
                    @click="deleteAsk = failure.id"
                >
                    {{ t.offline.kept_delete }}
                </button>
            </template>
        </div>
        <!-- The server did not take this send for ten minutes: set aside WITH its text,
             so the sends behind it could go on. -->
        <div
            v-for="aside in connection.setAside"
            :key="aside.id"
            data-testid="set-aside-banner"
            role="status"
            class="px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            <p>
                {{
                    offlineLabel(aside.mode === 'note' ? 'set_aside_note' : 'set_aside', {
                        minutes: String(SEND_GIVE_UP_MINUTES),
                    })
                }}
            </p>
            <p
                data-testid="set-aside-text"
                class="mt-1 max-h-24 overflow-auto whitespace-pre-wrap rounded border p-2"
                :style="{ borderColor: 'var(--ds-border)' }"
            >
                {{ keptWords(aside) }}
            </p>
            <KeptDeleteAsk
                v-if="deleteAsk === aside.id"
                class="mt-1"
                :t="t.offline"
                @yes="deleteKept(aside.id)"
                @no="deleteAsk = null"
            />
            <p v-else class="mt-1 flex flex-wrap gap-3">
                <button
                    v-if="!connection.noBoxFor(aside)"
                    type="button"
                    data-testid="set-aside-restore"
                    class="underline"
                    @click="restoreKept(aside)"
                >
                    {{ t.offline.flush_restore }}
                </button>
                <button
                    type="button"
                    data-testid="set-aside-delete"
                    class="underline"
                    @click="deleteAsk = aside.id"
                >
                    {{ t.offline.kept_delete }}
                </button>
            </p>
        </div>
        <!-- A kept text of the open conversation, which has no reply box (out of scope,
             closed, spam) or whose reply box takes no customer reply now (reply window
             closed, connection paused, blocked): shown HERE, so it can be read, copied,
             or deleted. -->
        <div
            v-for="lone in connection.stranded"
            :key="lone.id"
            data-testid="stranded-text-banner"
            role="status"
            class="px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            <p>{{ offlineLabel(lone.mode === 'note' ? 'stranded_note' : 'stranded') }}</p>
            <p
                data-testid="stranded-text"
                class="mt-1 max-h-24 overflow-auto whitespace-pre-wrap rounded border p-2"
                :style="{ borderColor: 'var(--ds-border)' }"
            >
                {{ keptWords(lone) }}
            </p>
            <KeptDeleteAsk
                v-if="deleteAsk === 'stranded:' + lone.id"
                class="mt-1"
                :t="t.offline"
                @yes="deleteKept(lone.id)"
                @no="deleteAsk = null"
            />
            <p v-else class="mt-1">
                <button
                    type="button"
                    data-testid="stranded-delete"
                    class="underline"
                    @click="deleteAsk = 'stranded:' + lone.id"
                >
                    {{ t.offline.kept_delete }}
                </button>
            </p>
        </div>
        <!-- A kept reply in ANOTHER conversation waits for the agent's decision. -->
        <p
            v-for="conversationId in connection.heldElsewhere(conversationOnScreen)"
            :key="conversationId"
            data-testid="held-send-notice"
            role="status"
            class="flex flex-wrap items-center gap-2 px-3 py-2 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{ t.offline.held_elsewhere }}
            <button
                type="button"
                data-testid="held-send-open"
                class="ms-auto underline"
                @click="openConversation(conversationId)"
            >
                {{ t.offline.held_open }}
            </button>
        </p>

        <!-- ═══ Desktop / tablet (≥768): the region row ═══ -->
        <div v-if="!isMobile" class="flex min-h-0 flex-1">
            <ViewsRail
                :views="connection.views"
                :saved-views="savedViews"
                :queues="connection.queues"
                :view-order="prefsStore.viewOrder"
                :can-manage="can.views_manage"
                :can-share="can.views_share"
                :collapsed="railCollapsed"
                :t="{ views: t.views, shell: t.shell }"
                @toggle-collapse="toggleRail"
                @select="(v: string) => (activeView = v)"
                @select-saved="(id: string) => (activeView = 'saved:' + id)"
                @reorder="(order: string[]) => prefsStore.setViewOrder(order)"
                @new-view="openEditor(null)"
                @edit-view="openEditor"
                @duplicate-view="duplicateView"
            />

            <!-- R2: the list region (chrome + step-9 slot). -->
            <section
                id="inbox-list"
                data-testid="list-region"
                :aria-label="t.shell.region_list"
                class="flex min-h-0 shrink-0 flex-col border-e"
                :style="{
                    width: listWidth + 'px',
                    background: 'var(--ds-panel-bg)',
                    borderColor: 'var(--ds-border)',
                }"
                tabindex="-1"
            >
                <ListPane
                    :merge-allowed="can.tickets_merge"
                    :view="activeView"
                    :unassigned-count="
                        connection.views.find((v) => v.key === 'unassigned')?.count ?? null
                    "
                    :mobile="false"
                    :user-id="userId"
                    :can="{
                        assignSelf: can.tickets_assign_self,
                        assign: can.tickets_assign,
                        statusChange: can.tickets_status_change,
                        priority: can.tickets_priority_change,
                        tags: can.tickets_tags_manage,
                        close: can.tickets_close,
                    }"
                    :t="{
                        list: t.list,
                        row: t.row,
                        bulk: t.bulk,
                        filter_bar: t.filter_bar,
                        mobile: t.mobile,
                    }"
                    @claim-next="onClaimNext"
                    @bulk-action="onBulkAction"
                    @merge-selection="openMerge"
                    @open-ticket="openThread"
                    @fallback-view="activeView = 'my_open'"
                />
            </section>

            <!-- §13: the resize handle IS keyboard-operable. -->
            <div
                role="separator"
                tabindex="0"
                aria-orientation="vertical"
                :aria-label="t.shell.resize_list"
                :aria-valuenow="listWidth"
                :aria-valuemin="LIST_WIDTH_MIN"
                :aria-valuemax="LIST_WIDTH_MAX"
                data-testid="list-resize-handle"
                class="w-1 shrink-0 cursor-col-resize focus-visible:outline"
                :style="{ background: 'var(--ds-border-soft)' }"
                @pointerdown.prevent="onDragStart"
                @keydown.left.prevent="resizeList(-16)"
                @keydown.right.prevent="resizeList(16)"
            ></div>

            <!-- R3: the thread region (chrome + step-10 slot). -->
            <main
                id="inbox-thread"
                data-testid="thread-region"
                :aria-label="t.shell.region_thread"
                class="flex min-h-0 min-w-0 flex-1 flex-col"
                :style="{ background: 'var(--ds-canvas-bg)' }"
                tabindex="-1"
            >
                <div class="flex items-center justify-end p-2">
                    <button
                        v-if="contextAsDrawer"
                        type="button"
                        data-testid="context-drawer-toggle"
                        class="rounded-md border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        :aria-expanded="drawerOpen"
                        @click="drawerOpen = !drawerOpen"
                    >
                        {{ t.shell.open_context }}
                    </button>
                    <button
                        v-else
                        type="button"
                        data-testid="context-collapse"
                        class="rounded-md border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        :aria-label="
                            contextCollapsed ? t.shell.expand_context : t.shell.collapse_context
                        "
                        :aria-expanded="!contextCollapsed"
                        @click="toggleContext"
                    >
                        <span aria-hidden="true">{{ contextCollapsed ? '◧' : '▐' }}</span>
                    </button>
                </div>
                <MonitorBanner
                    v-if="watching"
                    :supervision="watching"
                    @whisper="composerCommand('note-mode')"
                />
                <ThreadPane
                    v-if="activeThread"
                    ref="threadPaneRef"
                    :key="activeThread + (activeAnchor ?? '') + '-' + connection.threadRemountTick"
                    :conversation-id="activeThread"
                    :initial-anchor="activeAnchor"
                    :split-arm-tick="splitArmTick"
                    :panel-ticket-id="activeTicketId"
                    :can-reply="can.tickets_reply"
                    :t="t.thread"
                    :composer-t="t.composer"
                    :voice-flag="features.voice_recording"
                    @tickets="onThreadTickets"
                    @open-rescue="activeView = 'rescue'"
                    @split-selection="onSplitSelection"
                    @scope-lost="
                        () => {
                            connection.lostConversation = activeThread;
                            panelTickets = [];
                            panelLoading = false;
                        }
                    "
                >
                    <!-- S09 step 12 (countersigned packet): the composer AI actions — only with the Doc 09 props; the placeholder otherwise. -->
                    <template v-if="tAi && can.ai_copilot_use" #ai-actions="slotProps">
                        <ComposerAiActions
                            :conversation-id="activeThread"
                            :body="slotProps.body"
                            :mode="slotProps.mode"
                            :can-insert="can.ai_copilot_insert === true"
                            :customer-language="null"
                            :t="tAiFlat"
                            :insert="
                                (text, kind, id, mode) => slotProps.insert(text, kind, id, mode)
                            "
                        />
                    </template>
                </ThreadPane>
                <p v-else class="px-4 text-sm" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ t.shell.thread_placeholder }}
                </p>
            </main>

            <!-- R4: fixed panel ≥1280; overlay drawer 1024–1279 (FR-02). -->
            <div
                v-if="!contextAsDrawer && !contextCollapsed"
                id="inbox-context"
                data-testid="context-region"
                class="h-full w-[380px] shrink-0 border-s"
                :style="{ borderColor: 'var(--ds-border)' }"
                tabindex="-1"
            >
                <ContextPanel :badges="liveBadges" :t="{ tabs: t.tabs, shell: t.shell }">
                    <template #ticket>
                        <TicketPanel
                            :key="panelTicketId ?? ''"
                            :ticket="panelTicket"
                            :conversation-id="activeThread"
                            :can="can"
                            :t="t.ticket_panel"
                            :xsrf="workspaceXsrf"
                            :loading="panelLoading"
                            :load-tick="panelLoadTick"
                            :transitions="transitions"
                            @changed="onPanelChanged"
                            @claim-next="onClaimNext"
                            @open-operation="openOperation"
                            @open-transfer="openTransfer"
                            @open-split="onOpenSplit"
                            @open-unmerge="onOpenUnmerge"
                            @open-survivor="openChat"
                        />
                    </template>
                    <template #customer>
                        <CustomerPanel
                            ref="customerPanelRef"
                            :key="panelCustomerId ?? ''"
                            v-model:tab="customerTab"
                            :customer-id="panelCustomerId"
                            :lookup="customerLookup"
                            :t="tCustomers"
                            :saved="customerSaved"
                            @look-up-again="lookUpCustomer"
                        />
                    </template>
                    <!-- S09 step 12 (countersigned packet): the Copilot slot — only with the Doc 09 props; the slot's own text otherwise. -->
                    <template v-if="tAi && can.ai_copilot_use" #copilot>
                        <CopilotTab
                            :key="activeThread ?? ''"
                            :conversation-id="activeThread"
                            :can-insert="can.ai_copilot_insert === true"
                            :t="tAiFlat"
                            :insert="insertAiInto(activeThread)"
                        />
                    </template>
                </ContextPanel>
            </div>
            <div
                v-else-if="contextAsDrawer && drawerOpen"
                id="inbox-context"
                data-testid="context-drawer"
                class="fixed inset-y-0 end-0 z-30 w-[380px] border-s shadow-2xl"
                :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
                tabindex="-1"
            >
                <ContextPanel :badges="liveBadges" :t="{ tabs: t.tabs, shell: t.shell }">
                    <template #ticket>
                        <TicketPanel
                            :key="panelTicketId ?? ''"
                            :ticket="panelTicket"
                            :conversation-id="activeThread"
                            :can="can"
                            :t="t.ticket_panel"
                            :xsrf="workspaceXsrf"
                            :loading="panelLoading"
                            :load-tick="panelLoadTick"
                            :transitions="transitions"
                            @changed="onPanelChanged"
                            @claim-next="onClaimNext"
                            @open-operation="openOperation"
                            @open-transfer="openTransfer"
                            @open-split="onOpenSplit"
                            @open-unmerge="onOpenUnmerge"
                            @open-survivor="openChat"
                        />
                    </template>
                    <template #customer>
                        <CustomerPanel
                            ref="customerPanelRef"
                            :key="panelCustomerId ?? ''"
                            v-model:tab="customerTab"
                            :customer-id="panelCustomerId"
                            :lookup="customerLookup"
                            :t="tCustomers"
                            :saved="customerSaved"
                            @look-up-again="lookUpCustomer"
                        />
                    </template>
                    <!-- S09 step 12 (countersigned packet): the Copilot slot — only with the Doc 09 props; the slot's own text otherwise. -->
                    <template v-if="tAi && can.ai_copilot_use" #copilot>
                        <CopilotTab
                            :key="activeThread ?? ''"
                            :conversation-id="activeThread"
                            :can-insert="can.ai_copilot_insert === true"
                            :t="tAiFlat"
                            :insert="insertAiInto(activeThread)"
                        />
                    </template>
                </ContextPanel>
            </div>
        </div>

        <!-- ═══ Mobile <768: two-level navigation (FR-02) ═══ -->
        <div v-else class="flex min-h-0 flex-1 flex-col">
            <template v-if="mobileScreen === 'list'">
                <div
                    class="flex shrink-0 items-center gap-2 border-b px-3 py-2"
                    :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
                >
                    <!-- Views = modal sheet from the header (FR-02). -->
                    <button
                        type="button"
                        data-testid="mobile-views-trigger"
                        class="rounded-md px-2 py-1"
                        :style="{ color: 'var(--ds-text-primary)' }"
                        :aria-label="t.shell.open_views"
                        :aria-expanded="viewsSheetOpen"
                        @click="viewsSheetOpen = true"
                    >
                        <span aria-hidden="true">☰</span>
                    </button>
                    <span
                        class="text-sm font-semibold"
                        :style="{ color: 'var(--ds-text-primary)' }"
                    >
                        {{ t.views.my_open }}
                    </span>
                </div>

                <section
                    id="inbox-list"
                    data-testid="list-region"
                    :aria-label="t.shell.region_list"
                    class="min-h-0 flex-1 overflow-y-auto"
                    tabindex="-1"
                >
                    <ListPane
                        :merge-allowed="can.tickets_merge"
                        :view="activeView"
                        :unassigned-count="
                            connection.views.find((v) => v.key === 'unassigned')?.count ?? null
                        "
                        :mobile="true"
                        :user-id="userId"
                        :can="{
                            assignSelf: can.tickets_assign_self,
                            assign: can.tickets_assign,
                            statusChange: can.tickets_status_change,
                            priority: can.tickets_priority_change,
                            tags: can.tickets_tags_manage,
                            close: can.tickets_close,
                        }"
                        :t="{
                            list: t.list,
                            row: t.row,
                            bulk: t.bulk,
                            filter_bar: t.filter_bar,
                            mobile: t.mobile,
                        }"
                        @claim-next="onClaimNext"
                        @bulk-action="onBulkAction"
                        @merge-selection="openMerge"
                        @open-ticket="openThread"
                        @fallback-view="activeView = 'my_open'"
                    />
                    <!-- Row-tap opens the thread (above); this affordance stays
                         for empty fixtures until step 10 renders the thread. -->
                    <button
                        type="button"
                        data-testid="mobile-open-thread"
                        class="mx-4 rounded-md border px-3 py-1.5 text-sm"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="mobileScreen = 'thread'"
                    >
                        {{ t.shell.region_thread }}
                    </button>
                </section>

                <div
                    v-if="viewsSheetOpen"
                    data-testid="mobile-views-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-label="t.shell.region_views"
                    class="fixed inset-0 z-40 flex flex-col justify-end"
                >
                    <div
                        class="absolute inset-0 bg-black/40"
                        data-testid="views-sheet-backdrop"
                        @click="viewsSheetOpen = false"
                    ></div>
                    <div
                        class="relative max-h-[80vh] overflow-y-auto rounded-t-2xl p-2"
                        :style="{ background: 'var(--ds-panel-bg)' }"
                    >
                        <ViewsRail
                            :views="connection.views"
                            :saved-views="savedViews"
                            :queues="connection.queues"
                            :view-order="prefsStore.viewOrder"
                            :can-manage="can.views_manage"
                            :can-share="can.views_share"
                            :collapsed="false"
                            :t="{ views: t.views, shell: t.shell }"
                            @select="
                                (v: string) => {
                                    activeView = v;
                                    viewsSheetOpen = false;
                                }
                            "
                            @select-saved="
                                (id: string) => {
                                    activeView = 'saved:' + id;
                                    viewsSheetOpen = false;
                                }
                            "
                            @reorder="(order: string[]) => prefsStore.setViewOrder(order)"
                            @new-view="openEditor(null)"
                            @edit-view="openEditor"
                            @duplicate-view="duplicateView"
                        />
                    </div>
                </div>
            </template>

            <template v-else>
                <div
                    class="flex shrink-0 items-center gap-2 border-b px-3 py-2"
                    :style="{ background: 'var(--ds-panel-bg)', borderColor: 'var(--ds-border)' }"
                >
                    <button
                        type="button"
                        data-testid="mobile-back"
                        class="rounded-md px-2 py-1"
                        :style="{ color: 'var(--ds-text-primary)' }"
                        :aria-label="t.shell.back_to_list"
                        @click="mobileScreen = 'list'"
                    >
                        <span aria-hidden="true">‹</span>
                    </button>
                    <span
                        class="min-w-0 flex-1 truncate text-sm font-semibold"
                        :style="{ color: 'var(--ds-text-primary)' }"
                    >
                        {{ t.shell.region_thread }}
                    </span>
                    <!-- R4 = swipe-up bottom sheet, same three tabs (FR-02). -->
                    <button
                        type="button"
                        data-testid="mobile-context-trigger"
                        class="rounded-md px-2 py-1"
                        :style="{ color: 'var(--ds-text-primary)' }"
                        :aria-label="t.shell.open_context"
                        :aria-expanded="contextSheetOpen"
                        @click="contextSheetOpen = true"
                    >
                        <span aria-hidden="true">▤</span>
                    </button>
                </div>

                <main
                    id="inbox-thread"
                    data-testid="thread-region"
                    :aria-label="t.shell.region_thread"
                    class="flex min-h-0 flex-1 flex-col overflow-y-auto"
                    :style="{ background: 'var(--ds-canvas-bg)' }"
                    tabindex="-1"
                >
                    <MonitorBanner
                        v-if="watching"
                        :supervision="watching"
                        @whisper="composerCommand('note-mode')"
                    />
                    <ThreadPane
                        v-if="activeThread"
                        ref="threadPaneRef"
                        :key="
                            activeThread + (activeAnchor ?? '') + '-' + connection.threadRemountTick
                        "
                        :conversation-id="activeThread"
                        :initial-anchor="activeAnchor"
                        :split-arm-tick="splitArmTick"
                        :panel-ticket-id="activeTicketId"
                        :can-reply="can.tickets_reply"
                        :t="t.thread"
                        :composer-t="t.composer"
                        :voice-flag="features.voice_recording"
                        @tickets="onThreadTickets"
                        @open-rescue="activeView = 'rescue'"
                        @split-selection="onSplitSelection"
                        @scope-lost="
                            () => {
                                connection.lostConversation = activeThread;
                                panelTickets = [];
                                panelLoading = false;
                            }
                        "
                    >
                        <!-- S09 step 12 (countersigned packet): the composer AI actions — only with the Doc 09 props; the placeholder otherwise. -->
                        <template v-if="tAi && can.ai_copilot_use" #ai-actions="slotProps">
                            <ComposerAiActions
                                :conversation-id="activeThread"
                                :body="slotProps.body"
                                :mode="slotProps.mode"
                                :can-insert="can.ai_copilot_insert === true"
                                :customer-language="null"
                                :t="tAiFlat"
                                :insert="
                                    (text, kind, id, mode) => slotProps.insert(text, kind, id, mode)
                                "
                            />
                        </template>
                    </ThreadPane>
                    <p v-else class="p-4 text-sm" :style="{ color: 'var(--ds-text-muted)' }">
                        {{ t.shell.thread_placeholder }}
                    </p>
                </main>

                <div
                    v-if="contextSheetOpen"
                    id="inbox-context"
                    data-testid="mobile-context-sheet"
                    role="dialog"
                    aria-modal="true"
                    :aria-label="t.shell.region_context"
                    class="fixed inset-0 z-40 flex flex-col justify-end"
                >
                    <div
                        class="absolute inset-0 bg-black/40"
                        data-testid="context-sheet-backdrop"
                        @click="contextSheetOpen = false"
                    ></div>
                    <div
                        class="relative h-[70vh] rounded-t-2xl"
                        :style="{ background: 'var(--ds-panel-bg)' }"
                    >
                        <div class="flex justify-center py-1.5" aria-hidden="true">
                            <span
                                class="h-1 w-9 rounded-full"
                                :style="{ background: 'var(--ds-border-strong)' }"
                            ></span>
                        </div>
                        <ContextPanel :badges="liveBadges" :t="{ tabs: t.tabs, shell: t.shell }">
                            <template #ticket>
                                <TicketPanel
                                    :key="panelTicketId ?? ''"
                                    :ticket="panelTicket"
                                    :conversation-id="activeThread"
                                    :can="can"
                                    :t="t.ticket_panel"
                                    :xsrf="workspaceXsrf"
                                    :loading="panelLoading"
                                    :load-tick="panelLoadTick"
                                    :transitions="transitions"
                                    @changed="onPanelChanged"
                                    @claim-next="onClaimNext"
                                    @open-operation="openOperation"
                                    @open-transfer="openTransfer"
                                    @open-split="onOpenSplit"
                                    @open-unmerge="onOpenUnmerge"
                                    @open-survivor="openChat"
                                />
                            </template>
                            <template #customer>
                                <CustomerPanel
                                    ref="customerPanelRef"
                                    :key="panelCustomerId ?? ''"
                                    v-model:tab="customerTab"
                                    :customer-id="panelCustomerId"
                                    :lookup="customerLookup"
                                    :t="tCustomers"
                                    :saved="customerSaved"
                                    @look-up-again="lookUpCustomer"
                                />
                            </template>
                            <template v-if="tAi && can.ai_copilot_use" #copilot>
                                <CopilotTab
                                    :key="activeThread ?? ''"
                                    :conversation-id="activeThread"
                                    :can-insert="can.ai_copilot_insert === true"
                                    :t="tAiFlat"
                                    :insert="insertAiInto(activeThread)"
                                />
                            </template>
                        </ContextPanel>
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>

<style scoped>
/* Skip links: visually hidden until focused (B12-A01 AC-02 — "first tab
   press on a cold load reveals the skip link"). */
.skip-link {
    position: absolute;
    inset-inline-start: -9999px;
    z-index: 50;
    padding: 0.5rem 0.75rem;
    border-radius: 0.375rem;
    background: var(--ds-accent);
    color: var(--ds-accent-contrast);
    font-size: 0.875rem;
    font-weight: 600;
}
.skip-link:focus {
    inset-inline-start: 0.75rem;
    inset-block-start: 0.75rem;
}
</style>
