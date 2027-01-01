<script setup lang="ts">
// FR-14/FR-15 — the thread (S07 step 10): date separators; FR-14's
// ticket-BOUNDARY markers (a conversation spans tickets); the Doc 06 FR-11
// handoff-packet card pinned at its ticket's start, collapsible (AC-08's
// card — the Doc 06 closing row); consecutive system events collapsed in
// bulk ("show N events"); FR-15 opens at FIRST UNREAD (the viewer's marker
// boundary) else bottom, with both jump affordances; reply-to jumps fetch
// the Doc 04 EC-08 anchor window when the target is outside the loaded
// page. Opening marks read through the REAL marker writer — and a Read
// Only viewer's 403 is swallowed SILENTLY into session-local read state
// (the R-26 fourth-sibling consequence, the countersign's posture).
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { customerLabel } from '../../../lib/customerLabel';
import { noBoxHere } from '../../../lib/leftTexts';
import { useInboxConnection } from '../../../stores/inbox/connection';
import ComposerPane from './ComposerPane.vue';

// S09 step 12 (countersigned packet): Doc 09's insert door, passed up to the workspace.
const composerRef = ref<InstanceType<typeof ComposerPane> | null>(null);
function insertAi(
    text: string,
    kind: string,
    artifactId: string,
    target: 'reply' | 'note' = 'reply',
): void {
    composerRef.value?.insertAi(text, kind, artifactId, target);
}
// Staff renamed the customer in the panel beside this thread (Doc 08 FR-01: that name wins).
function rename(name: string): void {
    customerName.value = name;
}
defineExpose({ insertAi, rename });
import TicketStateBanner from './TicketStateBanner.vue';
import HandoffCard from './HandoffCard.vue';
import MediaLightbox from './MediaLightbox.vue';
import MessageBubble from './MessageBubble.vue';
import FileDrop from './FileDrop.vue';
import ReviseDialog from './ReviseDialog.vue';
import RevisionHistory from './RevisionHistory.vue';
import { boxOf } from '../../../lib/replyFiles';
import type { Revision } from '../../../lib/sentMessage';

type Msg = Record<string, unknown> & { id: string; created_at: string };
type Ticket = {
    id: string;
    number: number | string;
    status: string;
    created_at: string;
    source: string;
    // Step 14 (B2-S03): the property panel renders from the same rows the
    // boundary markers use — one read, no drift.
    priority?: string;
    pending_reason?: string | null;
    assignee_id?: string | null;
    assignee_name?: string | null;
    tags?: string[];
    subject?: string | null;
    subject_source?: string | null;
    subject_was_ai?: boolean;
    reopened_count?: number;
    channel_unreachable?: boolean;
};

const props = defineProps<{
    conversationId: string;
    t: Record<string, string>;
    composerT: Record<string, string>;
    voiceFlag: boolean;
    // FR-25 (step 12): a search-hit anchor — the thread opens AT the
    // message with the row highlighted (Doc 04 EC-08's window underneath).
    initialAnchor?: string | null;
    // B1-S04 split (step 14): the panel's Split… bumps this to arm the
    // message-selection mode here (the messages live in this pane).
    splitArmTick?: number;
    // The ticket the panel shows: "Send and resolve" is about that one (ADR 0045).
    panelTicketId?: string | null;
    // tickets.reply — without it a failed reply shows no retry (the server refuses too).
    canReply?: boolean;
}>();

const emit = defineEmits<{
    // B2-S03: the workspace lifts the ticket rows to the property panel.
    (e: 'tickets', tickets: Ticket[]): void;
    // C12's affordance + D4's honest posture (step 14).
    (e: 'open-rescue'): void;
    (e: 'scope-lost'): void;
    // The selection is made here; the DIALOG lives at the workspace root.
    (e: 'split-selection', payload: { ticketId: string; messageIds: string[] }): void;
}>();

const messages = ref<Msg[]>([]);
const tickets = ref<Ticket[]>([]);
const packets = ref<{ ticket_id: string; payload: Record<string, unknown> }[]>([]);
const lastReadAt = ref<string | null>(null);
const prevCursor = ref<string | null>(null);
const channel = ref('');
const customerName = ref('');
const ticketStatus = ref('');
const conversationState = ref('active');
const windowExpiresAt = ref<string | null>(null);
const windowState = ref<'open' | 'closing' | 'expired' | 'none'>('none');
const connectionState = ref('active');
const connectionAccount = ref('');
const customerHasPhone = ref(false);
const windowGuidance = ref<string | null>(null); // Doc 05 FR-28
const smsAvailable = ref(false); // P-EXPIRED-CARD (Doc 14 §8): no gateway → phone-guidance-only
const blockedByUser = ref(false);
const lightbox = ref<Record<string, unknown> | null>(null);
const history = ref<{
    open: boolean;
    denied: boolean;
    message: Msg | null;
    revisions: { body: string | null; edited_at: string }[];
}>({
    open: false,
    denied: false,
    message: null,
    revisions: [],
});
const expandedEvents = ref<Record<string, boolean>>({});
const scroller = ref<HTMLElement | null>(null);
const connection = useInboxConnection();
// D14 (step 14): the thread's own universal states — loading, error with
// retry, and D4's scope-lost (a 404 MID-VIEW: the ticket left the viewer's
// scope; the stale panel must not sit lying interactive).
const loadState = ref<'loading' | 'ready' | 'error' | 'scope-lost'>('loading');

// B1-S04 split (step 14): selection mode — click bubbles to pick the
// messages that belong elsewhere; the strip carries the count + the verb.
const splitSelecting = ref(false);
const splitSelected = ref<Record<string, boolean>>({});
const splitCount = computed(() => Object.values(splitSelected.value).filter(Boolean).length);
watch(
    () => props.splitArmTick,
    (tick) => {
        if (typeof tick === 'number' && tick > 0) {
            splitSelecting.value = true;
            splitSelected.value = {};
        }
    },
);
function toggleSplitSelect(messageId: string): void {
    splitSelected.value = {
        ...splitSelected.value,
        [messageId]: !splitSelected.value[messageId],
    };
}
function confirmSplitSelection(): void {
    const ids = Object.entries(splitSelected.value)
        .filter(([, on]) => on)
        .map(([id]) => id);
    if (ids.length === 0) return;
    const ticketId = props.panelTicketId ?? '';
    splitSelecting.value = false;
    emit('split-selection', { ticketId, messageIds: ids });
}

// FR-29/T-07 (step 13): sync reconciliation refetches the open thread —
// convergence by refetch, one reconciliation path.
watch(
    () => connection.threadRefetchTick,
    () => void load(),
);

// T-02/T-07: something changed in this conversation — a live signal, or a catch-up. One
// request at a time; whatever happens during it is answered by one more.
let refreshing = false;
let refreshAgain = false;
watch(
    () => connection.threadLiveTick,
    async () => {
        refreshAgain = true;
        if (refreshing) return;
        refreshing = true;
        try {
            while (refreshAgain) {
                refreshAgain = false;
                await refreshQuietly();
            }
        } finally {
            refreshing = false;
        }
    },
);

/** The same messages stay under the reader's eyes; whoever is at the end stays at the end. */
async function refreshQuietly(): Promise<void> {
    const el = scroller.value;
    const atEnd = !el || el.scrollHeight - el.scrollTop - el.clientHeight < 80;
    const top = el?.getBoundingClientRect().top ?? 0;
    const held = [...(el?.querySelectorAll<HTMLElement>('[data-message]') ?? [])].find(
        (bubble) => bubble.getBoundingClientRect().bottom > top,
    );
    const heldAt = held?.getBoundingClientRect().top ?? 0;
    const newest = messages.value[messages.value.length - 1]?.id;

    await load(undefined, true, anchoredAt).catch(() => undefined);
    await nextTick();

    const now = held?.dataset.message
        ? scroller.value?.querySelector(`[data-message="${held.dataset.message}"]`)
        : null;
    if (atEnd) jumpLatest();
    else if (now && scroller.value) {
        scroller.value.scrollTop += now.getBoundingClientRect().top - heldAt;
    }
    const seen = atEnd && document.visibilityState === 'visible';
    if (seen && messages.value[messages.value.length - 1]?.id !== newest) {
        void markRead(); // it arrived in front of the reader
    }
}

// Two answers can overtake each other: an older question never replaces a newer answer.
let asked = 0;
let answered = 0;
// Doc 04 EC-08: the message a search hit or a reply jump opened the thread at.
let anchoredAt: string | null = null;

/** `keep`: the newest messages, unless this one is not among them — then the window around it. */
async function load(anchor?: string, quiet = false, keep: string | null = null): Promise<void> {
    const question = ++asked;
    const params = anchor ? `?anchor=${anchor}` : '';
    const response = await fetch(`/inbox/thread/${props.conversationId}${params}`, {
        headers: { Accept: 'application/json' },
    });
    if (question < answered) {
        return;
    }
    if (!response.ok) {
        if (response.status === 404) {
            // SEC-01: it is not theirs any more, so it does not stay on their screen.
            messages.value = [];
            tickets.value = [];
            packets.value = [];
            customerName.value = '';
            loadState.value = 'scope-lost';
            emit('scope-lost');
        } else if (!quiet) {
            loadState.value = 'error';
        }
        return;
    }
    const body = (await response.json()) as {
        messages: Msg[];
        tickets: Ticket[];
        handoff_packets: { ticket_id: string; payload: Record<string, unknown> }[];
        last_read_at: string | null;
        prev_cursor: string | null;
        conversation: { channel: string };
    };
    if (question < answered) {
        return;
    }
    if (keep !== null && !body.messages.some((message) => message.id === keep)) {
        return load(keep, quiet);
    }
    answered = question;
    anchoredAt = anchor ?? null;
    loadState.value = 'ready';
    messages.value = body.messages;
    tickets.value = body.tickets;
    emit('tickets', body.tickets);
    packets.value = body.handoff_packets;
    if (!quiet) {
        lastReadAt.value = body.last_read_at; // FR-15: the divider stays where this visit began
    }
    prevCursor.value = body.prev_cursor;
    channel.value = body.conversation.channel;
    const conversationMeta = body.conversation as unknown as {
        channel: string;
        customer_display_name?: string | null;
        customer_id?: string | null;
        state?: string;
        reply_window_state?: string;
        reply_window_expires_at?: string | null;
        customer_has_phone?: boolean;
        sms_available?: boolean; // P-EXPIRED-CARD (Doc 14)
        blocked_by_user?: boolean;
        connection_state?: string;
        connection_account?: string;
        window_guidance?: string | null;
    };
    customerName.value = customerLabel(
        conversationMeta.customer_display_name,
        conversationMeta.customer_id,
        props.t.customer_no_name,
    );
    conversationState.value = conversationMeta.state ?? 'active';
    windowExpiresAt.value = conversationMeta.reply_window_expires_at ?? null;
    // FR-20's real data (the advisor's step-13 order, delivered at step 12):
    // the composer's paused/blocked/expired cards resolve from the server's
    // conversationMeta — no seam props remain.
    customerHasPhone.value = conversationMeta.customer_has_phone ?? false;
    smsAvailable.value = conversationMeta.sms_available ?? false;
    blockedByUser.value = conversationMeta.blocked_by_user ?? false;
    connectionState.value = conversationMeta.connection_state ?? 'active';
    connectionAccount.value = conversationMeta.connection_account ?? '';
    windowGuidance.value = conversationMeta.window_guidance ?? null;
    const rawWindow = conversationMeta.reply_window_state ?? 'none';
    windowState.value =
        rawWindow === 'open' || rawWindow === 'closing' || rawWindow === 'expired'
            ? rawWindow
            : 'none';
    ticketStatus.value =
        tickets.value.length > 0 ? (tickets.value[tickets.value.length - 1]?.status ?? '') : '';
}

// B2-S04 (step 14): the banners render from the LATEST ticket's state; the
// composer is REPLACED (closed/spam) or note-limited (unreachable) by it.
// The LATEST LIVE ticket governs the banner/composer; a retired linked-work
// child never outranks a live origin. Only when nothing is live does the
// latest overall govern (the C9/C10 closed-and-spam postures).
const LIVE = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];
const ticketNumbers = computed(() =>
    Object.fromEntries(tickets.value.map((ticket) => [ticket.id, Number(ticket.number)])),
);
const latestTicket = computed(() => {
    if (tickets.value.length === 0) return null;
    const live = tickets.value.filter((t) => LIVE.includes(t.status));
    const pick = live.length > 0 ? live[live.length - 1] : tickets.value[tickets.value.length - 1];
    return pick as unknown as Record<string, unknown> | null;
});
const bannerVisible = computed(() => {
    const t = latestTicket.value;
    if (!t) return false;
    const status = String(t.status ?? '');
    return (
        ['resolved', 'closed', 'spam', 'escalated'].includes(status) ||
        t.channel_unreachable === true ||
        (status === 'open' && Number(t.reopened_count ?? 0) > 0)
    );
});
const composerReplaced = computed(() =>
    ['closed', 'spam'].includes(String(latestTicket.value?.status ?? '')),
);
// This thread has NO reply box (out of scope, closed, spam): a kept text of this
// conversation cannot be put back or decided here — the workspace is told, and
// shows the text itself. Nothing kept is ever moved into a box that is not there.
const composerAbsent = computed(
    () =>
        loadState.value === 'scope-lost' || (loadState.value === 'ready' && composerReplaced.value),
);
watch(
    composerAbsent,
    (absent) => {
        if (absent) {
            connection.composerAbsent = props.conversationId;
            // A text this tab keeps for it: once the box is off the page.
            const gone = loadState.value === 'scope-lost';
            void nextTick(() => noBoxHere(props.conversationId, gone));
        } else if (connection.composerAbsent === props.conversationId) {
            connection.composerAbsent = null;
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    if (connection.composerAbsent === props.conversationId) {
        connection.composerAbsent = null;
    }
});

function bannerXsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}
// The server's own sentence when it refuses: the reload below can take the banner away with the button.
const bannerRefusal = ref('');
async function bannerPost(path: string, payload: Record<string, unknown>): Promise<void> {
    bannerRefusal.value = '';
    const response = await fetch(path, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': bannerXsrf(),
        },
        body: JSON.stringify(payload),
    }).catch(() => null);
    if (response?.status === 422) {
        const body = (await response.json().catch(() => null)) as {
            detail?: string;
            refusal_code?: string;
        } | null;
        // Only this one is a sentence in the reader's language.
        bannerRefusal.value =
            body?.refusal_code === 'open_ticket_exists' ? (body.detail ?? '') : '';
    }
    await load();
}
function onReopenNow(): void {
    // resolved→open: the matrix demands no reason on this edge.
    void bannerPost(`/inbox/thread/${props.conversationId}/transition`, {
        to: 'open',
        ticket_id: latestTicket.value?.id,
    });
}
function onReopenWithReason(reason: string): void {
    const id = String(latestTicket.value?.id ?? '');
    void bannerPost(`/inbox/t/${id}/reopen`, { reason });
}
function onFollowUp(): void {
    // C9 lapsed (ruling 2026-08-13): FR-08's new-ticket-and-link — the door
    // mints the linked ticket; load() refetches and the latest-LIVE law
    // makes the new ticket govern the thread, no navigation needed.
    const id = String(latestTicket.value?.id ?? '');
    void bannerPost(`/inbox/t/${id}/follow-up`, {});
}
function onUnspam(reason: string): void {
    const id = String(latestTicket.value?.id ?? '');
    void bannerPost(`/inbox/t/${id}/unspam`, { reason });
}

// ── The RENDER STREAM: messages interleaved with boundary markers (at each
// ticket's created_at), the handoff card at its ticket start, date
// separators, and consecutive-system-event grouping.
type StreamItem =
    | { type: 'date'; key: string; label: string }
    | { type: 'boundary'; key: string; label: string; ticketId: string }
    | { type: 'unread'; key: string }
    | { type: 'events'; key: string; items: Msg[] }
    | { type: 'message'; key: string; message: Msg };

const stream = computed((): StreamItem[] => {
    const out: StreamItem[] = [];
    let lastDay = '';
    let unreadShown = false;
    let boundaryIndex = 0;
    const boundaries = tickets.value.map((ticket, index) => ({ ticket, index })).slice();

    const pushBoundaries = (uptoStamp: string | null): void => {
        while (
            boundaryIndex < boundaries.length &&
            (uptoStamp === null || boundaries[boundaryIndex]!.ticket.created_at <= uptoStamp)
        ) {
            const { ticket, index } = boundaries[boundaryIndex]!;
            const previous = index > 0 ? tickets.value[index - 1] : undefined;
            out.push({
                type: 'boundary',
                key: 'b-' + ticket.id,
                ticketId: ticket.id,
                label: previous
                    ? (props.t.boundary ?? '')
                          .replace(':closed', String(previous.number))
                          .replace(':opened', String(ticket.number))
                    : (props.t.ticket_opened ?? '').replace(':number', String(ticket.number)),
            });
            boundaryIndex += 1;
        }
    };

    let eventBuffer: Msg[] = [];
    const flushEvents = (): void => {
        if (eventBuffer.length === 0) {
            return;
        }
        out.push({ type: 'events', key: 'e-' + eventBuffer[0]!.id, items: eventBuffer });
        eventBuffer = [];
    };

    for (const message of messages.value) {
        pushBoundaries(message.created_at);

        const day = message.created_at.slice(0, 10);
        if (day !== lastDay) {
            flushEvents();
            out.push({ type: 'date', key: 'd-' + day, label: new Date(day).toLocaleDateString() });
            lastDay = day;
        }

        // FR-15: the first-unread divider at the marker boundary.
        if (!unreadShown && lastReadAt.value !== null && message.created_at > lastReadAt.value) {
            flushEvents();
            out.push({ type: 'unread', key: 'unread' });
            unreadShown = true;
        }

        if (message.kind === 'system') {
            eventBuffer.push(message);
            continue;
        }
        flushEvents();
        out.push({ type: 'message', key: message.id, message });
    }
    flushEvents();
    pushBoundaries(null);

    return out;
});

const packetFor = (ticketId: string) =>
    packets.value.find((packet) => packet.ticket_id === ticketId);

// Prettier's HTML parser reads a generic cast's `<` as a tag — keep casts
// out of interpolations.
const openMedia = (media: Record<string, unknown>): void => {
    lightbox.value = media;
};

// The row carries a code only (N-03); its words have the code as their key.
const systemText = (event: Msg): string => {
    const meta = (event.channel_meta ?? {}) as Record<string, unknown>;
    return typeof meta.system_code === 'string' ? (props.t[meta.system_code] ?? '') : '';
};

// FR-15: open at first unread, else bottom.
async function positionOnOpen(): Promise<void> {
    await nextTick();
    const el = scroller.value;
    if (!el) {
        return;
    }
    const divider = el.querySelector('[data-role="first-unread"]');
    if (divider) {
        divider.scrollIntoView({ block: 'center' });
    } else {
        el.scrollTop = el.scrollHeight;
    }
}

function jumpLatest(): void {
    if (scroller.value) {
        scroller.value.scrollTop = scroller.value.scrollHeight;
    }
}

/** From a search hit the newest messages may not be loaded at all. */
async function goToLatest(): Promise<void> {
    if (anchoredAt !== null) {
        await load();
        await nextTick();
    }
    jumpLatest();
}

function jumpFirstUnread(): void {
    scroller.value
        ?.querySelector('[data-role="first-unread"]')
        ?.scrollIntoView({ block: 'center' });
}

// Doc 04 EC-08: a reply-ref target outside the loaded page fetches the
// anchor WINDOW, then scrolls.
async function jumpTo(messageId: string): Promise<void> {
    if (!messages.value.some((message) => message.id === messageId)) {
        await load(messageId);
        await nextTick();
    }
    scroller.value
        ?.querySelector(`[data-message="${messageId}"]`)
        ?.scrollIntoView({ block: 'center' });
}

// Doc 04 FR-13: put a failed reply back into the queue, then show its real state.
const retryFailed = ref(false);
async function retryMessage(messageId: string): Promise<void> {
    const response = await fetch(
        `/inbox/thread/${props.conversationId}/messages/${messageId}/retry`,
        {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': bannerXsrf() },
        },
    ).catch(() => null);
    retryFailed.value = response === null || !response.ok;
    await load();
}

// Doc 04 FR-22: change or take back a reply that was sent. The list then shows what the server has.
const revising = ref<{ message: Msg; kind: 'edit' | 'delete' } | null>(null);
function openRevise(messageId: string, kind: 'edit' | 'delete'): void {
    const message = messages.value.find((one) => one.id === messageId);
    if (message) revising.value = { message, kind };
}
async function revised(done: boolean): Promise<void> {
    const gone = revising.value?.kind === 'delete' && done;
    revising.value = null;
    await refreshQuietly();
    if (gone) scroller.value?.focus(); // its button is gone with the message
}
const takesFiles = computed(
    () =>
        loadState.value === 'ready' &&
        props.canReply === true &&
        !composerReplaced.value &&
        boxOf(props.conversationId).maxBytes !== 0,
);

async function openHistory(messageId: string): Promise<void> {
    const response = await fetch(`/inbox/messages/${messageId}/history`, {
        headers: { Accept: 'application/json' },
    });
    history.value = {
        open: true,
        denied: response.status === 403,
        message: messages.value.find((message) => message.id === messageId) ?? null,
        revisions:
            response.status === 403
                ? []
                : (
                      (await response.json()) as {
                          revisions: { body: string | null; edited_at: string }[];
                      }
                  ).revisions,
    };
}

// Opening MARKS READ at the newest message — silently for Read Only (the
// fourth-sibling consequence: 403 → session-local, zero toasts).
async function markRead(): Promise<void> {
    const newest = messages.value[messages.value.length - 1];
    if (!newest) {
        return;
    }
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    try {
        await fetch('/inbox/read', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf?.[1] ? decodeURIComponent(xsrf[1]) : '',
            },
            body: JSON.stringify({ conversation_id: props.conversationId, message_id: newest.id }),
        });
        // 403 (Read Only) and any failure land here SILENTLY — the divider
        // this session showed stays session-local, exactly the countersigned
        // degrade posture. No toast, ever.
    } catch {
        /* offline: same silence */
    }
}

// FR-25 (step 12): a search hit opens ANCHORED with the row highlighted.
const highlightedMessage = ref<string | null>(null);

onMounted(async () => {
    if (props.initialAnchor) {
        await load(props.initialAnchor);
        highlightedMessage.value = props.initialAnchor;
        await nextTick();
        scroller.value
            ?.querySelector(`[data-message="${props.initialAnchor}"]`)
            ?.scrollIntoView({ block: 'center' });
    } else {
        await load();
        await positionOnOpen();
    }
    void markRead();
});
</script>

<template>
    <FileDrop
        data-testid="thread-pane"
        :takes="takesFiles"
        :words="composerT.files_drop ?? ''"
        @files="(files) => composerRef?.addFiles(files)"
    >
        <h2
            v-if="customerName"
            data-testid="thread-customer-name"
            class="truncate px-3 pt-2 text-sm font-semibold"
            :style="{ color: 'var(--ds-text-primary)', unicodeBidi: 'isolate' }"
            :title="customerName"
        >
            {{ customerName }}
        </h2>
        <div
            class="flex items-center gap-2 border-b px-3 py-1.5"
            :style="{ borderColor: 'var(--ds-border)' }"
        >
            <button
                type="button"
                data-testid="jump-first-unread"
                class="rounded border px-2 py-0.5 text-xs"
                :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-secondary)' }"
                @click="jumpFirstUnread"
            >
                {{ t.jump_first_unread }}
            </button>
            <button
                type="button"
                data-testid="jump-latest"
                class="rounded border px-2 py-0.5 text-xs"
                :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-secondary)' }"
                @click="() => void goToLatest()"
            >
                {{ t.jump_latest }}
            </button>
            <a
                data-testid="print-thread"
                :href="`/inbox/thread/${conversationId}/print`"
                target="_blank"
                class="ms-auto rounded border px-2 py-0.5 text-xs"
                :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-secondary)' }"
            >
                {{ t.print }}
            </a>
        </div>

        <div
            ref="scroller"
            data-testid="thread-scroll"
            tabindex="-1"
            class="min-h-0 flex-1 space-y-2 overflow-y-auto p-3"
        >
            <!-- D14 (step 14): the thread's own universal states. -->
            <p
                v-if="loadState === 'loading' && messages.length === 0"
                data-testid="thread-loading"
                class="text-center text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                {{ t.loading_messages }}
            </p>
            <div
                v-else-if="loadState === 'error'"
                data-testid="thread-error"
                class="text-center text-xs"
            >
                <p :style="{ color: 'var(--ds-text-muted)' }">
                    <span aria-hidden="true">⚠</span> {{ t.messages_failed }}
                </p>
                <button
                    type="button"
                    data-testid="thread-retry"
                    class="mt-1 rounded border px-2 py-0.5"
                    :style="{ borderColor: 'var(--ds-border-strong)' }"
                    @click="() => void load()"
                >
                    {{ t.try_again }}
                </button>
            </div>
            <div
                v-else-if="loadState === 'scope-lost'"
                data-testid="thread-scope-lost"
                class="text-center text-xs"
            >
                <p :style="{ color: 'var(--ds-text-muted)' }">{{ t.scope_lost }}</p>
            </div>
            <p
                v-else-if="loadState === 'ready' && messages.length === 0"
                data-testid="thread-empty"
                class="text-center text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                {{ t.no_messages_yet }}
            </p>
            <template v-for="item in stream" :key="item.key">
                <p
                    v-if="item.type === 'date'"
                    class="text-center text-[10px] font-semibold uppercase"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                >
                    {{ item.label }}
                </p>

                <div v-else-if="item.type === 'boundary'">
                    <p
                        data-role="ticket-boundary"
                        class="my-2 border-t border-dashed pt-1 text-center text-[10px]"
                        :style="{
                            borderColor: 'var(--ds-border-strong)',
                            color: 'var(--ds-text-muted)',
                        }"
                    >
                        {{ item.label }}
                    </p>
                    <!-- The AC-08 card, pinned at its ticket's start. -->
                    <HandoffCard
                        v-if="packetFor(item.ticketId)"
                        :packet="packetFor(item.ticketId)!.payload"
                        :t="t"
                    />
                </div>

                <p
                    v-else-if="item.type === 'unread'"
                    data-role="first-unread"
                    class="my-2 border-t pt-1 text-center text-[10px] font-bold uppercase"
                    :style="{ borderColor: 'var(--ds-accent)', color: 'var(--ds-accent)' }"
                >
                    {{ t.first_unread }}
                </p>

                <!-- Consecutive system events, collapsed in bulk. -->
                <div
                    v-else-if="item.type === 'events'"
                    data-role="system-events"
                    class="text-center"
                >
                    <button
                        v-if="!expandedEvents[item.key] && item.items.length > 1"
                        type="button"
                        data-role="show-events"
                        class="text-[11px] underline"
                        :style="{ color: 'var(--ds-text-secondary)' }"
                        @click="expandedEvents[item.key] = true"
                    >
                        {{ (t.show_events ?? '').replace(':count', String(item.items.length)) }}
                    </button>
                    <template v-else>
                        <p
                            v-for="event in item.items"
                            :key="event.id"
                            data-role="system-event"
                            class="text-[11px] italic"
                            :style="{ color: 'var(--ds-text-secondary)' }"
                        >
                            {{ systemText(event) }}
                        </p>
                    </template>
                </div>

                <div
                    v-else-if="item.type === 'message'"
                    :data-search-highlight="
                        highlightedMessage === item.message.id ? '1' : undefined
                    "
                    :data-split-selected="splitSelected[item.message.id] ? '1' : undefined"
                    :style="
                        highlightedMessage === item.message.id
                            ? { outline: '2px solid var(--ds-accent)', borderRadius: '8px' }
                            : splitSelected[item.message.id]
                              ? { outline: '2px dashed var(--ds-accent)', borderRadius: '8px' }
                              : undefined
                    "
                    @click="splitSelecting ? toggleSplitSelect(item.message.id) : undefined"
                >
                    <MessageBubble
                        :message="item.message"
                        :channel="channel"
                        :t="t"
                        :can-reply="canReply"
                        @open-media="openMedia"
                        @open-history="openHistory"
                        @jump-to="jumpTo"
                        @retry="retryMessage"
                        @revise="openRevise"
                    />
                </div>
            </template>
        </div>

        <p
            v-if="retryFailed"
            role="alert"
            data-role="retry-failed"
            class="border-t px-4 py-2 text-xs"
            :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-primary)' }"
        >
            {{ t.retry_failed }}
        </p>

        <p
            v-if="bannerRefusal"
            role="alert"
            data-testid="banner-refusal"
            class="border-t px-4 py-2 text-xs"
            :style="{ borderColor: 'var(--ds-border-soft)', color: 'var(--ds-text-primary)' }"
        >
            {{ bannerRefusal }}
        </p>

        <!-- B1-S04: the split-selection strip (count + verb + cancel). -->
        <div
            v-if="splitSelecting"
            data-testid="split-strip"
            class="flex items-center gap-2 border-t px-4 py-2 text-xs"
            :style="{ borderColor: 'var(--ds-border)', background: 'var(--ds-inset-bg)' }"
        >
            <span>{{ (t.split_selected ?? '').replace(':count', String(splitCount)) }}</span>
            <button
                type="button"
                data-testid="split-continue"
                class="min-h-[32px] rounded-md border px-2.5 font-medium"
                :style="{ borderColor: 'var(--ds-border-strong)' }"
                :disabled="splitCount === 0"
                @click="confirmSplitSelection"
            >
                {{ t.split_continue }}
            </button>
            <button
                type="button"
                data-testid="split-cancel-mode"
                class="min-h-[32px] px-2"
                :style="{ color: 'var(--ds-text-muted)' }"
                @click="splitSelecting = false"
            >
                {{ t.cancel }}
            </button>
        </div>

        <TicketStateBanner
            v-if="bannerVisible && latestTicket"
            :ticket="latestTicket as never"
            :t="t"
            @reopen-now="onReopenNow"
            @reopen-with-reason="onReopenWithReason"
            @follow-up="onFollowUp"
            @unspam="onUnspam"
            @open-rescue="emit('open-rescue')"
        />
        <ComposerPane
            v-if="!composerReplaced && loadState !== 'scope-lost'"
            ref="composerRef"
            :conversation-id="conversationId"
            :panel-ticket-id="panelTicketId ?? null"
            :ticket-numbers="ticketNumbers"
            :channel="channel"
            :customer-name="customerName"
            :ticket-status="ticketStatus"
            :conversation-state="conversationState"
            :window-state="windowState"
            :window-expires-at="windowExpiresAt"
            :connection-state="connectionState"
            :connection-account="connectionAccount"
            :customer-has-phone="customerHasPhone"
            :sms-available="smsAvailable"
            :window-guidance="windowGuidance"
            :blocked-by-user="blockedByUser"
            :channel-unreachable="latestTicket?.channel_unreachable === true"
            :thread-ready="loadState === 'ready'"
            :t="composerT"
            :voice-flag="voiceFlag"
            @sent="() => load()"
        >
            <!-- S09 step 12 (countersigned packet): the AI-actions slot passes through to the workspace. -->
            <template #ai-actions="slotProps">
                <slot name="ai-actions" v-bind="slotProps" />
            </template>
        </ComposerPane>

        <MediaLightbox v-if="lightbox" :media="lightbox" :t="t" @close="lightbox = null" />

        <ReviseDialog
            v-if="revising"
            :conversation-id="conversationId"
            :message-id="revising.message.id"
            :kind="revising.kind"
            :text="String(revising.message.body ?? '')"
            :seconds-left="(revising.message.revision as Revision | null)?.seconds_left ?? null"
            :has-file="Array.isArray(revising.message.media) && revising.message.media.length > 0"
            :t="t"
            @close="revised"
        />

        <!-- B12-S02: history modal — content by capability, refusal plain. -->
        <div
            v-if="history.open"
            data-testid="history-modal"
            role="dialog"
            aria-modal="true"
            :aria-label="t.history_title"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
            @click.self="history.open = false"
        >
            <div
                class="max-h-[70vh] w-96 overflow-y-auto rounded-lg p-4"
                :style="{ background: 'var(--ds-panel-bg)' }"
            >
                <div class="mb-2 flex items-center justify-between">
                    <h2 class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                        {{ t.history_title }}
                    </h2>
                    <button
                        type="button"
                        data-testid="history-close"
                        class="text-xs"
                        :style="{ color: 'var(--ds-text-muted)' }"
                        :aria-label="t.history_close"
                        @click="history.open = false"
                    >
                        ✕
                    </button>
                </div>
                <p
                    v-if="history.denied"
                    data-testid="history-denied"
                    class="text-xs"
                    :style="{ color: 'var(--ds-text-muted)' }"
                >
                    {{ t.history_denied }}
                </p>
                <RevisionHistory
                    v-else
                    :current="String(history.message?.body ?? '')"
                    :sent-at="history.message?.created_at ?? ''"
                    :revisions="history.revisions"
                    :t="t"
                />
            </div>
        </div>
    </FileDrop>
</template>
