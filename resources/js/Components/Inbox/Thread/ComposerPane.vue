<script setup lang="ts">
// The composer (S07 step 11) — one component, every state (FR-20: "the
// composer is the single renderer for all of these").
//
// FR-17 mode safety: Reply/Note is a HARD visual flip — note-yellow
// background + dashed border + the banner label + a DIFFERENT send label
// ("Send reply" vs "Add note"). The differentiation is NOT themeable below
// a contrast floor (BR-02): the note surface uses the fixed --ds-note-*
// tokens, and AC-05's heuristic spec asserts the computed contrast delta.
// Mode is sticky per ticket per user (sessionStorage). THE SEND PATHS ARE
// SEPARATE ROUTES — a note can never reach the reply door from here, and
// the server refuses it structurally anyway (sabotage #14's proof).
//
// FR-20 states (Doc 05 §8, the FR-23/AC-04/US-02 closing rows): normal /
// closing countdown strip / expired options card (SMS pre-filtered by
// phone presence) / connection_paused (red card naming the account +
// health link) / blocked_by_user guidance / conversation-blocked.
//
// FR-21: the split button (Send / Send & Resolve / Send & Pending) — the
// reply STAYS SENT on a refused transition; the rollback strip renders the
// refusal with B12-A01 AC-05's ONE-TAP RETRY.
//
// FR-18: live caps per channel capability + the rich-lite downgrade hint.
// FR-19: "/" opens the ready answers (MacroPalette.vue, frame B12-S03; the box's
// side of them is useMacros.ts) + the AI-ACTIONS SLOT (Doc 09's; violet accent law).
// FR-22: draft autosave (LWW), draft chip, >20-char discard/keep guard.
// FR-16: the collision strip ("X is replying…") and the send-race
// confirm — driven by the same entry points the realtime feed will call
// (window.__inboxComposer, the scripted-stream discipline); sabotage #8
// suppresses the strip and the dual-surface proof goes red.
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import {
    currentUserId,
    flushQueue,
    queueSend,
    releaseHeld,
    removeKept,
    sendTimeout,
    sessionLost,
} from '../../../lib/offline';
import {
    forgetNote,
    forgetReply,
    keptIsOut,
    leaveNote,
    leaveReply,
    leftNote,
    leftReply,
} from '../../../lib/leftTexts';
import {
    onDraftNews,
    isNewest,
    keptWithout,
    replyIsOut,
    saveNumber,
    tellOtherTabs,
    noNote,
    noteIsOut,
    noteWords,
    without,
    type DraftNews,
} from '../../../lib/draftNews';
import { useMacros } from '../../../lib/useMacros';
import { useReplyKeyboard } from '../../../lib/replyKeyboard';
import type { InsertedMacro, MacroOutcome } from '../../../lib/macros';
import MacroStrip from './MacroStrip.vue';
import {
    keptWords,
    mintIdempotencyKey,
    supersedesField,
    type QueuedSend,
} from '../../../lib/sendQueue';
import {
    addFiles as addToBox,
    boxOf,
    connectionIsBack,
    discardKept,
    filesAreOut,
    filesComeBack,
    holdsReply,
    onlyHere,
    readyFiles,
    refresh as refreshFiles,
    type SentFile,
} from '../../../lib/replyFiles';
import {
    adoptSeries,
    dropSeriesOf,
    endSeries,
    markAttempted,
    markUnanswered,
    replyKeyEnded,
    reviveSeries,
    seriesFor,
    serverForm,
    settleEnded,
    textMark,
    unansweredReplyKey,
} from '../../../lib/sendSeries';
import {
    useInboxConnection,
    withRefusal,
    type RefusedTransition,
} from '../../../stores/inbox/connection';

import AttachMenu from './AttachMenu.vue';
import ReplyFileList from './ReplyFileList.vue';

// Loaded with the first "/": the reply box does not carry it.
const MacroPalette = defineAsyncComponent(() => import('./MacroPalette.vue'));

const props = defineProps<{
    conversationId: string;
    panelTicketId: string | null; // what "Send and resolve" / "and pending" is about (ADR 0045)
    ticketNumbers: Record<string, number>; // of the tickets of this chat, by id
    channel: string;
    customerName: string;
    ticketStatus: string;
    conversationState: string; // active | blocked | …
    windowState: 'open' | 'closing' | 'expired' | 'none';
    windowExpiresAt: string | null;
    connectionState: string; // active | paused | revoked (Doc 05 seam)
    connectionAccount: string;
    customerHasPhone: boolean;
    smsAvailable?: boolean; // P-EXPIRED-CARD (Doc 14 §8)
    windowGuidance?: string | null; // Doc 05 FR-28: the operator's words for the closed composer
    blockedByUser: boolean;
    channelUnreachable?: boolean;
    voiceFlag: boolean;
    // The thread has loaded and this reply box stays (false while it loads: the box may
    // still be taken away — closed, spam, out of scope).
    threadReady?: boolean;
    t: Record<string, string>;
}>();

const emit = defineEmits<{ (e: 'sent', messageId: string): void }>();

// ── FR-17: sticky mode per ticket per user ─────────────────────────────────
const modeKey = 'composer-mode-' + props.conversationId;
// A note the agent left half-written here comes back as a note, whatever else was kept (N-04).
const mode = ref<'reply' | 'note'>(
    leftNote(props.conversationId) !== null
        ? 'note'
        : ((sessionStorage.getItem(modeKey) as 'reply' | 'note') ?? 'reply'),
);
// The mode the box shows is the one it opens with next time, also when a kept note chose it.
watch(mode, (value) => sessionStorage.setItem(modeKey, value), { immediate: true });
const body = ref('');

const sending = ref(false);
const connection = useInboxConnection();
const splitOpen = ref(false);
const reopenPrompt = ref(false);
// The reply the reopen question is about: "send" sends THIS text, whatever the box holds.
const reopenText = ref<string | null>(null);
let reopenFiles: SentFile[] = []; // … and its files
const pendingThen = ref<string | null>(null);
let pendingAbout: string | null = null; // the ticket `pendingThen` is about (ADR 0045)
const transitionFailures = ref<RefusedTransition[]>([]);
// BR-01: a direct send that was not answered "sent" says so. 'temporary' = no clear answer
// (server error, too many requests, no connection); 'refused' = the server said no, and why.
// `unanswered` = nobody knows: the server may have it. Then the page does not say "not sent".
type SendFailure = {
    kind: 'temporary' | 'refused';
    reason: string;
    unanswered?: 'reply' | 'note';
};
const sendFailure = ref<SendFailure | null>(null);
const typingBy = ref<string | null>(null); // FR-16 collision strip
// P-EXPIRED-CARD (Doc 14 FR-02 / US-02 / EC-10, countersigned): the drawn
// "Send SMS re-engagement" button fires Doc 14's door — an EVENT + ids, never
// text — and renders the server's answer INSIDE the card: queued (the chip),
// duplicate ("already sent N min ago"), skipped{reason}, or the §8 degrade.
type SmsCardState =
    | { kind: 'queued' }
    | { kind: 'duplicate'; minutes: number }
    | { kind: 'skipped'; reason: string }
    | { kind: 'error' };
const smsState = ref<SmsCardState | null>(null);
const smsSending = ref(false);
async function sendReengagementSms(): Promise<void> {
    if (smsSending.value) return;
    smsSending.value = true;
    try {
        const response = await fetch(`/inbox/thread/${props.conversationId}/sms/reengage`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({ event: 'window_reengagement' }),
        });
        const body = (await response.json()) as {
            outcome?: string;
            reason?: string;
            minutes_ago?: number;
        };
        if (response.ok && body.outcome === 'queued') smsState.value = { kind: 'queued' };
        else if (body.reason === 'duplicate')
            smsState.value = { kind: 'duplicate', minutes: body.minutes_ago ?? 0 };
        else if (body.outcome === 'skipped')
            smsState.value = { kind: 'skipped', reason: body.reason ?? '' };
        else smsState.value = { kind: 'error' };
    } catch {
        smsState.value = { kind: 'error' };
    } finally {
        smsSending.value = false;
    }
}
const raceBy = ref<string | null>(null); // FR-16 send race
const raceConfirmOpen = ref(false);

// ── FR-20: the state resolver — one computed, every Doc 05 §8 state ───────
function stateFor(kind: 'reply' | 'note'): string {
    if (props.conversationState === 'blocked') return 'conversation_blocked';
    if (props.blockedByUser) return 'blocked_by_user';
    // C12 (step 14): the channel is unreachable at the TICKET level — the
    // reply path is off; notes to colleagues still work (the banner above
    // the composer says so; BR-07 pauses timers server-side).
    if (props.channelUnreachable && kind !== 'note') return 'unreachable';
    if (props.connectionState === 'paused' || props.connectionState === 'revoked')
        return 'connection_paused';
    if (kind === 'note') return 'normal'; // notes never touch the channel
    if (props.windowState === 'expired') return 'expired';
    if (props.windowState === 'closing') return 'closing';
    return 'normal';
}
const composerState = computed((): string => stateFor(mode.value));
const NO_INPUT = [
    'expired',
    'connection_paused',
    'blocked_by_user',
    'conversation_blocked',
    'unreachable',
];
/** Can a text of this kind be typed here now? A note always can. */
const canTypeIn = (kind: 'reply' | 'note'): boolean =>
    kind === 'note' || !NO_INPUT.includes(stateFor(kind));
const canType = computed(() => canTypeIn(mode.value));
// This box takes no customer reply now: a kept reply cannot be put back here — the
// workspace is told, and shows the text itself (connection.stranded).
const replyClosed = computed(() => props.threadReady !== false && !canTypeIn('reply'));
watch(
    replyClosed,
    (closed) => {
        if (closed) {
            connection.composerClosed = props.conversationId;
        } else if (connection.composerClosed === props.conversationId) {
            connection.composerClosed = null;
        }
    },
    { immediate: true },
);
onBeforeUnmount(() => {
    if (connection.composerClosed === props.conversationId) connection.composerClosed = null;
});

// ── FR-18: live caps + downgrade hint ──────────────────────────────────────
const MAX_TEXT: Record<string, number> = { telegram: 4096, fakechan: 4096 };
const remaining = computed(() => (MAX_TEXT[props.channel] ?? 4096) - body.value.length);

// ── FR-22: draft autosave (debounced LWW through the server door) ─────────
let draftTimer: ReturnType<typeof setTimeout> | null = null;
function xsrf(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}
let applyingSync = false;
// This box is on the page. A box the agent has left writes no draft any more: the
// conversation may have a new box by then, and its text is the one that counts.
let alive = true;
// The reply text that is on its way to the server right now, if any.
let flying: string | null = null;
// … and the key it goes out under.
let flyingKey: string | null = null;
// The send that is on its way, and whether its text is still the beginning of what the agent
// has there: a text that was emptied and begun anew is a NEW one. `intact` is about the box,
// `reply` about the agent's reply, which may be behind a note in the meantime.
type Flight = {
    text: string;
    kind: 'reply' | 'note';
    key?: string;
    intact: boolean;
    reply: boolean;
    files?: SentFile[];
    below?: string; // left behind without it when the chat was left
    away?: boolean; // a note that left the box when Reply was pressed: nothing of it is in there
    macros?: InsertedMacro[]; // whose extra steps go with it (Doc 12 FR-14)
    draft?: boolean; // a note whose words were saved as a reply draft before
    late?: boolean; // a save was without its answer when it went out: it may arrive after this
};
let inFlight: Flight | null = null;
// The replies this box has tried to send, as the server stores them.
const tried: string[] = [];
// It is sent, and a letter is being composed: its text leaves the box a moment later.
let leaving: Flight | null = null;
const beginsWith = (value: string, text: string): boolean =>
    value.startsWith(text) || value.startsWith(serverForm(text));
function stillThere(sent: Flight | null, value: string, before: string): void {
    if (sent === null || beginsWith(value, sent.text)) return;
    sent.intact = false;
    if (mode.value === 'reply' && beginsWith(before, sent.text)) sent.reply = false;
}
// N-04: a draft is a customer-reply text. The text to save is BOUND when the timer
// starts, in reply mode — what the box holds later (the agent may have switched to a
// note) is never read by the timer.
let pendingDraft: string | null = null;
// … and whether that text was typed after the reply key was ended (lib/sendSeries.ts).
let pendingNewer = false;
// The reply draft the server holds for this conversation, as far as this box knows: the
// last text it was ASKED to save …
let draftOnServer: string | null = null;
// … and the last one it ANSWERED for. A save that fails falls back to this one.
let draftStored: string | null = null;
// The reply drafts the text of this box has grown out of: shown in it, or saved from it. The box's
// text takes the place of those. Any other one is a reply that this box has not shown: nothing is
// saved over it, it comes into the box above what was typed.
const mine = new Set<string>();
const own = (draft: string | null): boolean => draft === null || mine.has(serverForm(draft));
/** The server may hold, or does hold, a reply the agent has not seen in this box. */
const unseen = (): boolean => !draftRead || !own(draftOnServer);
// The last draft this box itself has shown or saved: when the server has another one now and
// the box still has this text, another tab has gone on with it.
let lastOwn: string | null = null;
function seen(draft: string | null): void {
    if (draft !== null) mine.add(serverForm(draft));
    lastOwn = draft;
}
/** In Note: the same text, changed here and there - or another one, typed or pasted over it? */
function continues(before: string, value: string): boolean {
    const most = Math.min(before.length, value.length);
    let start = 0;
    while (start < most && before[start] === value[start]) start += 1;
    let end = 0;
    while (end < most - start && before.at(-1 - end) === value.at(-1 - end)) end += 1;
    return start + end >= before.length / 2;
}
// Doc 06 EC-08's question is about ONE reply: the earlier draft that reply's own first
// attempt named. A newer text written under the question is not that reply's draft.
let reopenStale: string | null = null;
let reopenMacros: InsertedMacro[] = []; // … and what its macros do beside their words
// The box is being filled by the page itself (the saved draft, a kept text, the other tab):
// that text comes BACK and keeps its key. Everything else that fills an empty box is the
// agent beginning a text — typing, a paste, a macro, a Copilot insert.
let comingBack = false;
let cameBack: string | null = null; // what the page put there last: not typed in this box
function putBack(text: string): void {
    comingBack = true;
    cameBack = text;
    try {
        body.value = text;
    } finally {
        comingBack = false;
    }
}
// Doc 04 T-03: a text that BEGINS in an empty box is a new text — also when it has the
// words of an earlier one. Its send is never answered with that earlier message. Empty as
// the server sees a text: a blank or a line break that stayed behind is no text.
// The reply that had gone out already when this text began, and that the box was still to let
// go of (sentAway below): the text is not that reply, also when it says the same.
let begunAfter: (typeof connection.sentAway)[string] | null = null;
watch(
    body,
    (value, before) => {
        if (comingBack || serverForm(value) === '') begunAfter = null;
        else if (serverForm(before) === '') {
            begunAfter = connection.sentAway[props.conversationId] ?? null;
        }
        // Not under Doc 06 EC-08's open question: its reply is still to be answered, and
        // what is typed behind the question does not take that reply's key away.
        if (
            serverForm(before) === '' &&
            serverForm(value) !== '' &&
            !comingBack &&
            !reopenPrompt.value &&
            // (Files stood in it: the words go with them, and a try without words is named.)
            readyFiles(props.conversationId).length === 0
        ) {
            endSeries(currentUserId(), props.conversationId);
        }
    },
    { flush: 'sync' },
);
function saveSoon(text: string): void {
    if (draftTimer) clearTimeout(draftTimer);
    pendingDraft = text;
    pendingNewer = replyKeyEnded(props.conversationId);
    draftTimer = setTimeout(() => {
        draftTimer = null;
        void saveDue();
    }, 800);
}
/**
 * Over a saved reply that this box has not shown nothing is saved. First that reply comes into
 * the box, above what was typed meanwhile, then both are saved. Without an answer the text stays
 * "not saved": the next letter, or the connection, asks again. In Note it waits as well: its
 * words are in the box, and what becomes of them is not known yet.
 */
async function saveDue(): Promise<void> {
    if (unseen()) {
        if (mode.value === 'note' || turned !== null) {
            if (!draftRead) await askForDraft();
        } else {
            await showReply();
            await nextTick(); // the box has changed: its own save is on its way
        }
        if (!alive || draftTimer !== null) return;
        if (pendingDraft === '') pendingDraft = null; // no deletion of a reply never seen
        if (unseen()) return;
    }
    const due = pendingDraft;
    pendingDraft = null;
    if (due !== null) void saveDraft(due, pendingNewer);
}
/** A reply that could not be saved yet leaves the box: this tab keeps it, as in a left chat. */
function keepEarly(text: string, newer: boolean): void {
    if (serverForm(text) === '') return;
    // The same words typed anew are a new reply, also when they come back into the box.
    if (newer) settleEnded(currentUserId(), props.conversationId);
    const left = leftReply(props.conversationId);
    const both = joined(left?.text ?? null, text);
    leaveReply(props.conversationId, {
        text: both,
        known: [...(left?.known ?? []), ...mine],
        early: true,
        // (Asked now: a note that begins in the empty box ends the reply's key.)
        maySent: maySent(both) || (left?.maySent === true && left.text === both),
    });
}
/** The note box holds another text now: the reply that was in it before is behind the note. */
function noteGoesOn(before: string, value: string): void {
    if (pendingDraft !== null && !value.startsWith(pendingDraft)) {
        const waiting = pendingDraft;
        const newer = pendingNewer;
        const early = unseen();
        dropPendingSave();
        // (A kept reply that is not in the box yet is not written over either.)
        if (early || leftReply(props.conversationId) !== null) keepEarly(waiting, newer);
        else saveBehind(waiting, newer);
    }
    if (value === '' || !continues(before, value)) mine.clear();
}
/** A reply that is not in the box any more is saved: until the server has it, this tab does. */
function saveBehind(text: string, newer: boolean): void {
    leaveReply(props.conversationId, {
        text,
        known: [...mine, text === '' ? null : text, draftStored, draftOnServer],
        maySent: maySent(text),
    });
    void saveDraft(text, newer);
}
/** It is only looked at in Note, and not saved: a note that is typed over it, or the next chat, saves it. */
function stillToSave(text: string): void {
    if (pendingDraft !== null || text === '') return;
    // It is saved, and no save of other words is on its way.
    if (draftOnServer === draftStored && serverForm(text) === serverForm(draftStored ?? '')) return;
    pendingDraft = text;
    pendingNewer = replyKeyEnded(props.conversationId);
}
function dropPendingSave(): void {
    if (draftTimer) clearTimeout(draftTimer);
    draftTimer = null;
    pendingDraft = null;
}
// A text begun as a note that is in the reply box by the switch alone: nothing typed since. It is
// still the note it was (N-04): no reply draft of it goes to the server, also not when the agent
// leaves the chat like this. A reply it becomes when the agent types on, or presses Send with it
// (`sent`).
// `before`: the reply draft the server held at the switch.
let turned: { text: string; before?: string | null; sent?: boolean } | null = null;
// The kind the text in the box was written as. (A reply that is only looked at in the note
// box is a reply all the time, also when its save has not succeeded yet.)
let writtenAs: 'reply' | 'note' = mode.value;
// The reply box was emptied by the agent (or by its send), not only found empty.
let emptied = false;
// The page took a sent text out of the box: what is left is of the kind it was.
let cut = false;
watch(body, (value, before) => {
    stillThere(inFlight, value, before);
    stillThere(leaving, value, before);
    if (mode.value === 'note' && !(cut && writtenAs === 'reply')) noteGoesOn(before, value);
    if (mode.value !== 'reply' || applyingSync) return;
    if (cut && writtenAs === 'note') {
        if (turned !== null) turned.text = value;
        return;
    }
    if (value === '' && turned !== null) {
        // The note is gone from the reply box: it shows the reply that was waiting behind it.
        turned = null;
        mine.clear();
        void showReply();
        return;
    }
    emptied = value === '';
    saveSoon(value);
});
// The agent switches between Reply and Note, and the box keeps its text: from now on it is
// a text of the other kind.
watch([mode, body], ([now, text], [was, before]) => {
    const bySend = cut;
    cut = false;
    if (text !== before && !bySend) writtenAs = now;
    if (now === was) {
        if (!bySend) turned = null; // typed on: an ordinary text of this kind
        return;
    }
    turned = null;
    emptied = false;
    if (now === 'note') {
        // A reply that was deleted is deleted now: what comes into the box next is a note's.
        if (pendingDraft === '' && !unseen()) {
            dropPendingSave();
            if (leftReply(props.conversationId) === null) saveBehind('', pendingNewer);
        }
        // A reply whose save has failed is only in the box: it stays to be saved.
        if (bySend || text === flying) return;
        // (While it is still being saved, the answer decides: putOnServer. And the server may
        // have the reply above it already: then only what stands below that is the draft.)
        const below = inFlight?.kind === 'reply' ? without(text, inFlight.text) : null;
        const saved = serverForm(draftOnServer ?? '');
        const isSaved = serverForm(text) === saved || (below ? serverForm(below) === saved : false);
        if (writtenAs === 'reply' && !isSaved) {
            stillToSave(text);
        }
        if (text === '') void bringNoteBack();
        return;
    }
    if (inFlight?.kind === 'note' && writtenAs === 'note' && text !== '') {
        void becomeReply(noteStaysBehind(inFlight, text));
        return;
    }
    // Other text than before (a kept reply, an insert): that change is saved as usual.
    if (text === before || bySend) void becomeReply(text);
});
/**
 * Reply is pressed while a note is on its way: the note does not go along into the reply box
 * (N-04), whatever stands behind it. What the agent wrote after it does. A note that fails is
 * there again when Note is pressed.
 */
function noteStaysBehind(note: Flight, text: string): string {
    if (!note.intact && !continues(note.text, text)) return text; // another text, begun after it
    const words = text.startsWith(note.text) ? note.text : serverForm(note.text);
    let rest = without(text, note.text) ?? text.slice(words.length);
    if (!text.startsWith(words)) {
        // The same note, corrected: it waits in the note box.
        rest = '';
        leaveNote(props.conversationId, joined(leftNote(props.conversationId), text));
    }
    note.away = true;
    note.intact = false;
    cut = true;
    applyingSync = true;
    putBack(rest);
    void nextTick(() => (applyingSync = false));
    return rest;
}
/**
 * "Add note" is pressed with a text that was saved as a reply draft. From now on it is a note
 * (N-04), whenever the answer comes, or none: it leaves the draft on the server, a save of it that
 * is still on its way, and the reply box of the other tab. If the note fails, it is in the note box.
 */
async function noReplyDraftAnyMore(text: string): Promise<void> {
    noteIsOut(props.conversationId, text);
    const saved = [draftStored, draftOnServer].some((one) => one !== null && own(one));
    if (!own(draftOnServer) || (!saved && openSaves === 0)) return; // the server has nothing of it
    serverLetGo(text, null, false);
    noteWords(props.conversationId, text);
    if (await store('', false)) {
        noteWords(props.conversationId, null);
        noteIsOut(props.conversationId, text); // (a tab that was opened in between)
    } else if (alive && pendingDraft === null) {
        pendingDraft = ''; // asked again with the next chance
    }
}
/** The box is a reply box now. An empty one shows the saved reply. */
async function becomeReply(text: string): Promise<void> {
    // Kept to be saved while it was looked at in Note: it is this box's own again.
    if (draftTimer === null && pendingDraft !== null && pendingDraft === text) dropPendingSave();
    if (text === '') {
        // (A box that was emptied by hand a moment ago has no saved reply to show.)
        if (pendingDraft !== null) return;
        mine.clear(); // what the server holds is not in the box
        if (unseen() || leftReply(props.conversationId) !== null) await showReply();
        return;
    }
    // It was a reply before it was in the note box: nothing changes.
    if (writtenAs === 'reply' || draftOnServer === text) {
        writtenAs = 'reply'; // a letter typed in Note and taken back changes nothing
        if (text === flying) return; // the send's own business
        if (text === lastOwn && draftOnServer !== text && pendingDraft === null) {
            // Another tab has gone on with it, or sent it, while this box was a note's: it is not
            // this box's text any more, and cannot be sent from here again. What that tab has
            // left there now, the server says: its last step may not have been told here.
            draftRead = false;
            seen(null);
            mine.clear();
            applyingSync = true;
            putBack('');
            setTimeout(() => (applyingSync = false), 0);
            await showReply();
            if (alive && body.value !== text) draftSynced();
            return;
        }
        // Its save was held back, or a kept reply still waits to come above it.
        if (unseen() || draftOnServer !== text) saveSoon(text);
        if (leftReply(props.conversationId) !== null) await showReply();
        return;
    }
    // What was typed as a reply before is the beginning of this text now.
    if (pendingDraft && text.startsWith(pendingDraft)) dropPendingSave();
    const switched: NonNullable<typeof turned> = {
        text,
        before: draftRead ? draftOnServer : undefined,
    };
    turned = switched;
    // The agent has pressed "Add note" with it, and it has not ended as saved: it is a note.
    if (inFlight?.text === text || sendFailure.value !== null) return;
    if (!draftRead) await askForDraft();
    if (!alive || turned !== switched || !draftRead) return;
    if (switched.before === undefined) switched.before = draftOnServer;
    if (draftOnServer === null) return;
    // The saved reply is the beginning of this text: typed on, the text takes its place.
    if (serverForm(text).startsWith(serverForm(draftOnServer))) seen(draftOnServer);
}
onBeforeUnmount(() => {
    // What was typed in the last moment is saved now, not lost — unless it is the text
    // that is being sent: the server clears the draft when that reply is created, and a
    // late save would bring the sent text back into the box.
    settleSent();
    // The end of a send that is on its way is the send's business: what stays here is the rest.
    const sent = inFlight?.away === true ? null : inFlight;
    // A reply that is only looked at in Note is a reply.
    const looked = mode.value === 'note' && writtenAs === 'reply';
    const asReply = mode.value === 'reply' || looked;
    const itsText = sent === null || (turned !== null && sent.kind === 'note') ? null : sent.text;
    const here = sent?.kind === 'reply' && asReply ? sent.reply : sent?.intact;
    const below = itsText !== null && here === true ? without(body.value, itsText) || null : null;
    const due =
        itsText !== null && sent?.kind === 'reply' && sent.reply && pendingDraft !== null
            ? without(pendingDraft, itsText) || null
            : null;
    // The same words again, or their beginning: alone the server would take them for the sent ones.
    // They are saved below the reply, and the server cuts that one out when it lands.
    const again =
        below !== null &&
        sent?.kind === 'reply' &&
        asReply &&
        turned === null &&
        !unseen() &&
        serverForm(sent.text).startsWith(serverForm(below));
    const pending = again ? null : (due ?? pendingDraft);
    const newer = pendingNewer;
    dropPendingSave();
    if (again) void saveDraft(body.value, newer);
    // (Another tab has gone on with it, or sent it, while this box was in Note: becomeReply.)
    const goneOn =
        looked && pending === null && body.value === lastOwn && draftOnServer !== body.value;
    const text = goneOn ? '' : (below ?? body.value);
    const onItsWay = below === null ? flying : null;
    if (sent !== null && sent.kind === 'reply' && sent.reply) {
        keptWithout(props.conversationId, sent.text);
    }
    if (sent !== null && (below !== null || due !== null)) {
        sent.below = below ?? undefined;
        sent.intact = false; // its words are out: what begins like it now is the next text
        sent.reply = false;
    }
    const waiting = leftReply(props.conversationId);
    const note = !asReply || (turned !== null && turned.sent !== true);
    // Over a saved reply that was not shown nothing is saved: the two are joined below.
    const early = unseen();
    if (!early && pending !== null && (due !== null || pending !== flying))
        void saveDraft(pending, newer);
    if (note) {
        // The documents know no draft of a note, and the server gets none (N-04): this tab
        // keeps it. A note that is on its way is the send's own business.
        if (
            serverForm(text) !== '' &&
            text !== onItsWay &&
            (below !== null || sent?.text !== text)
        ) {
            // (The box may not have got the kept note yet: then both stay.)
            leaveNote(props.conversationId, joined(leftNote(props.conversationId), text));
        }
    } else if (waiting !== null) {
        // The box did not get the kept reply yet (the conversation was still loading): it
        // stays, with what was typed meanwhile.
        const both = text === onItsWay ? waiting.text : joined(waiting.text, text);
        leaveReply(props.conversationId, {
            text: both,
            known: [...waiting.known, ...mine],
            maySent: waiting.maySent === true && both === waiting.text,
            early: waiting.early === true || (early && text !== ''),
        });
    } else if (early) {
        if (text !== onItsWay) keepEarly(text, newer);
    } else if (
        text !== onItsWay &&
        serverForm(text) !== serverForm(draftStored ?? '') &&
        (text !== '' || emptied)
    ) {
        // The box shows something else than the server has confirmed. Also when the save has
        // failed before, or is still without its answer: this tab keeps the text until then.
        leaveReply(props.conversationId, { text, known: [...mine, draftStored, draftOnServer] });
        if (!again && pending === null && draftOnServer !== (text || null)) void saveDraft(text);
    }
    if (leftReply(props.conversationId)?.early === true) void saveEarly();
    // When the next box gets back this text alone, it does not let go of it for the reply sent before.
    const gone = connection.sentAway[props.conversationId];
    if (gone !== undefined && gone === begunAfter && gone.mode === mode.value) gone.next = text;
    // FS-05's snapshot is about the box on the page; what is left behind is kept above, with
    // its kind.
    delete connection.composerLiveText[props.conversationId];
    alive = false;
});
/**
 * Saves a customer-reply draft. Every caller hands over a text that was in the box IN
 * REPLY MODE; the box itself is not read here (N-04: a note is never a reply draft, on
 * the server or in another tab).
 */
// Whose text it is: the server refuses when the cookie is another person's now (SEC-03).
const sender = (): { queued_by?: string } =>
    currentUserId() !== '' ? { queued_by: currentUserId() } : {};
async function saveDraft(
    text: string,
    // The text was typed after the reply key was ended: with this save on its way, what
    // comes back from the server is the new text.
    newer = replyKeyEnded(props.conversationId),
): Promise<void> {
    if (!alive) return;
    if (unseen()) {
        pendingDraft = text;
        pendingNewer = newer;
        return saveDue();
    }
    await store(text, newer);
}
/** The saves of this box that have no answer yet, and how many. */
let saving: Promise<unknown> = Promise.resolve();
let openSaves = 0;
// News of the other tab came while a save of this one was on its way: the saved draft that save set
// out to replace. (undefined: no such news.)
let knownBefore: string | null | undefined;
function store(text: string, newer: boolean): Promise<boolean> {
    openSaves += 1;
    const save = putOnServer(text, newer).finally(() => {
        openSaves -= 1;
        if (openSaves === 0) knownBefore = undefined;
    });
    saving = Promise.all([saving, save]);
    return save;
}
/**
 * A text is sent, and a save of it was still on its way: it may arrive after the reply (or the
 * note), and would bring the sent text back. The server is told which one it was: it drops the
 * draft of it, and leaves any other text alone (another tab may have written one).
 */
async function dropSentDraft(
    text: string,
    key: string,
    stale: string | null,
    note: boolean,
): Promise<void> {
    await saving;
    const response = await fetch(`/inbox/thread/${props.conversationId}/draft`, {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: JSON.stringify({
            body: text,
            ...sender(),
            unless_sent: key,
            stale_draft: stale,
            only_clear: true,
        }),
    }).catch(() => null);
    if (response?.ok !== true) return;
    if (draftStored !== null && text.startsWith(draftStored)) draftStored = null;
    if (draftOnServer !== null && text.startsWith(draftOnServer)) draftOnServer = null;
    if (note) noteIsOut(props.conversationId, text);
    else tellOtherTabs(props.conversationId, { body: '', sent: text });
}
/** True: the server has it. */
async function putOnServer(text: string, newer: boolean): Promise<boolean> {
    if (newer) settleEnded(currentUserId(), props.conversationId);
    if (text !== '') noteWords(props.conversationId, null);
    // Known from the moment the save STARTS: a send that follows before the answer names
    // this state too. (A save that never arrives only makes the later clear find nothing.)
    const asked = text === '' ? null : text;
    mine.add(serverForm(text));
    // Whichever moment saves it (after the failure, after a reconnect, a letter typed and
    // taken back): the text of a reply without a clear answer names that reply.
    const replyKey = unansweredReplyKey(props.conversationId, text);
    const earlier = draftOnServer !== asked ? draftOnServer : draftStored;
    draftOnServer = asked;
    // The save did not happen: what the server holds is what it last answered for.
    const notStored = (): void => {
        if (draftOnServer === asked) draftOnServer = draftStored;
        const looked = alive && mode.value === 'note' && writtenAs === 'reply';
        if (looked && body.value === text && text !== flying) stillToSave(text);
    };
    let over: string | null = null; // the saved draft that this save replaced
    const number = saveNumber();
    // Typed on below a reply that is on its way: the save says which one, and when that reply
    // lands the server takes its words out of the draft.
    const above =
        inFlight?.kind === 'reply' &&
        inFlight.reply &&
        without(text, inFlight.text) &&
        /^\s*\n/.test(serverForm(text).slice(serverForm(inFlight.text).length)) // (the server's rule)
            ? inFlight
            : null;
    try {
        const response = await fetch(`/inbox/thread/${props.conversationId}/draft`, {
            method: 'PATCH',
            // On a reload the browser ends the send first, and only then the page: the save
            // that follows the ended send must outlive the page, or the text is lost.
            signal: AbortSignal.timeout(sendTimeout()),
            // (A browser takes 64 KB of such requests in all; a letter has three bytes at most.)
            keepalive: text === '' || (replyKey !== null && text.length <= 10_000),
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            body: JSON.stringify({
                body: text || null,
                ...sender(),
                ...number,
                ...(replyKey !== null ? { unless_sent: replyKey, stale_draft: earlier } : {}),
                ...(above !== null ? { unless_sent: above.key, sent_text: above.text } : {}),
            }),
        });
        const saved = (await response.json().catch(() => null)) as {
            sent?: boolean;
            late?: boolean;
            draft?: { body?: string | null } | null;
        } | null;
        if (saved?.sent === true) keptIsOut(props.conversationId, text);
        if (response.ok) forgetReply(props.conversationId, text); // this one or a later one is saved
        // A later save of this page has its answer already, or was there first: that one counts.
        if (saved?.late === true) return true;
        if (response.ok && !isNewest(props.conversationId, number.writer_seq)) return true;
        // It has become a note since this save began: no tab is told of a reply draft.
        if (response.ok && text !== '' && noNote(props.conversationId, text) === null) return true;
        if (saved?.sent === true) {
            // That reply has arrived, only its answer is missing: there is no draft of it, and
            // the other tab lets go of the text too.
            if (draftOnServer === asked) {
                draftOnServer = null;
                draftStored = null;
                lastOwn = null;
            }
            tellOtherTabs(props.conversationId, { body: '', sent: text });
            return true;
        }
        if (response.ok) {
            // (That reply has landed meanwhile, and its words have left the draft.)
            const gone = above !== null && out.includes(above);
            const now = saved?.draft?.body;
            const landed = above !== null && typeof now === 'string' && now !== serverForm(text);
            const rest = gone || landed ? without(text, above.text) || asked : asked;
            if (draftOnServer === asked) draftOnServer = rest;
            // (Only when this box still shows it: a note may stand there by now.)
            if (rest !== null && own(asked)) mine.add(serverForm(rest));
            over = knownBefore === undefined ? draftStored : knownBefore;
            if (knownBefore !== undefined) knownBefore = rest; // (what the next open save replaces)
            draftStored = rest;
            lastOwn = rest;
            forgetReply(props.conversationId, rest ?? '');
        } else {
            notStored();
        }
        // Another person is signed in on this browser now: this text is not theirs. It stays in
        // the box of who wrote it, and no other tab hears of it (SEC-03).
        if (response.status === 409) return true;
        // EC-03: the OTHER TAB hears about the write (last-writer wins —
        // this write IS the latest by construction).
        // (After the chat was left the other tab may have newer words: it is told what this
        // save replaced, and takes it only in place of that. Words of a reply that was tried are
        // the send's or the waiting list's: shown there, they would be sent a second time.)
        const words = serverForm(draftStored ?? '');
        const sentWords = tried.some((one) => one.startsWith(words) || words.startsWith(one));
        if (response.ok && (alive || !sentWords)) {
            tellOtherTabs(props.conversationId, {
                body: draftStored ?? '',
                // (An emptied box too: the next reply may have been begun over there by now.)
                ...(alive && draftStored !== null ? {} : { over: over ?? '' }),
            });
        }
        return response.ok;
    } catch {
        /* offline: FR-29's machinery owns queued mutations (step 13) */
        notStored();
        return false;
    }
}

// ── EC-03 (step 13): dual-tab drafts sync LAST-WRITER with the Doc 04
// EC-06 toast ("Draft updated on another device"). STRUCTURAL guarantee
// alongside: this sync NEVER touches typingBy — a user's own other tab can
// not trigger the collision strip (typing indicators never self-trigger).
const draftSyncedToast = ref(false);
function draftSynced(): void {
    draftSyncedToast.value = true;
    setTimeout(() => (draftSyncedToast.value = false), 3_000);
}
/** The other tab is the LATER writer: it wins (LWW), and its text comes into the reply box. */
function otherTabWrote(draft: string | null): void {
    seen(draft);
    applyingSync = true; // the guard stops the apply from re-broadcasting (no ping-pong)
    // The earlier text itself, back from its draft: the same send as before.
    reviveSeries(currentUserId(), props.conversationId, draft ?? '');
    putBack(draft ?? '');
    setTimeout(() => (applyingSync = false), 0);
    draftSynced();
}
function heard(data: DraftNews): void {
    if (data.sent !== undefined) {
        // The box shows just what was saved of it before the whole was typed there.
        // (Words that merely begin like the reply are the next one when they were typed here.)
        const half =
            data.stale === body.value ||
            (cameBack === body.value &&
                draftStored === body.value &&
                data.sent.startsWith(body.value));
        const due = pendingDraft === null ? null : without(pendingDraft, data.sent);
        if (due === '') dropPendingSave();
        else if (due !== null) pendingDraft = due;
        // "This reply is out": only its own words leave, not a newer text.
        const shown = lastOwn; // what this box has shown stays known (becomeReply asks it)
        serverLetGo(data.sent, data.stale ?? null);
        lastOwn = shown;
        // (A note, also one that is in the reply box by the switch alone, is left alone.)
        if (mode.value !== 'reply' || turned !== null || sending.value) return;
        const rest = half ? '' : without(body.value, data.sent);
        if (rest === '') otherTabWrote(null);
        else if (rest !== null) {
            // The server cuts the saved draft itself: nothing of it is saved from here, or an
            // older state would go out while the agent types on in the other tab.
            applyingSync = true;
            putBack(rest);
            setTimeout(() => (applyingSync = false), 0);
            // (Not below a note: the server cuts no draft for it, and its words are not to stay there.)
            if (data.note === true) saveSoon(rest);
        }
        return;
    }
    if (data.over !== undefined) {
        // From a box that has gone, or was emptied: not when this one has saved, or heard, another text since.
        const over = serverForm(data.over);
        if (serverForm(draftStored ?? '') !== over || serverForm(draftOnServer ?? '') !== over) {
            // That save may have arrived last. The server is asked what it holds: words that this box
            // has not shown come above these, and these are saved again.
            if (mode.value === 'reply' && turned === null && !sending.value && body.value !== '') {
                draftRead = false;
                saveSoon(body.value);
            }
            return;
        }
        if (serverForm(body.value) !== over && serverForm(body.value) !== serverForm(data.body)) {
            // Something is begun here: the save that follows shows that text above it first.
            if (openSaves > 0 && knownBefore === undefined) knownBefore = draftStored;
            draftOnServer = data.body === '' ? null : data.body;
            draftStored = draftOnServer;
            return;
        }
    }
    if (openSaves > 0 && knownBefore === undefined) knownBefore = draftStored;
    draftOnServer = data.body === '' ? null : data.body;
    draftStored = draftOnServer;
    if (data.body === body.value) {
        if (mode.value === 'reply' && turned === null) seen(draftOnServer);
        return;
    }
    // A reply draft goes into a reply box only: a note that is being written here
    // is not overwritten by it, nor is a text that was a note until the switch.
    if (mode.value !== 'reply' || turned !== null) {
        return;
    }
    otherTabWrote(draftOnServer);
}
let stopHearing = (): void => undefined;
onMounted(() => (stopHearing = onDraftNews(props.conversationId, heard)));
onBeforeUnmount(() => stopHearing());

// FR-22: the unsent-draft guard — only past 20 chars.
function onPageHide(event: BeforeUnloadEvent): void {
    // Also for a note: nobody but this page has it.
    const away = inFlight?.away === true ? inFlight.text.length : 0;
    if (Math.max(body.value.length, away) > 20 || onlyHere(props.conversationId)) {
        event.preventDefault();
    }
}
onMounted(() => window.addEventListener('beforeunload', onPageHide));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onPageHide));
// The page goes (reload, close) while a reply is still on its way: its text is saved as
// the draft now — the send's start held the usual save back — so it is in the box when
// the agent comes back. `keepalive`: the request outlives the page. Sent again from this
// tab it is the same send (lib/sendSeries.ts), and the server then clears this draft.
// The save names the reply's key: when that reply has arrived, the server stores no draft
// of it (the answer alone was late — the text must not come back as if it were unsent).
function onPageGone(): void {
    if (!alive || flying === null || mode.value !== 'reply' || body.value !== flying) return;
    void fetch(`/inbox/thread/${props.conversationId}/draft`, {
        method: 'PATCH',
        keepalive: true,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: JSON.stringify({
            body: flying,
            ...sender(),
            ...saveNumber(),
            ...(flyingKey !== null ? { unless_sent: flyingKey } : {}),
        }),
    }).catch(() => undefined);
}
onMounted(() => window.addEventListener('pagehide', onPageGone));
onBeforeUnmount(() => window.removeEventListener('pagehide', onPageGone));

// ── FR-29 (step 13): the offline mirror + queue path ───────────────────────
// The live-text mirror is FS-05's preserve half: recovery snapshots it BEFORE
// the store reset and hands it back through preservedText after the remount
// (the guard sabotage #17 disables). Composer text above all.
watch(body, (value) => {
    connection.composerLiveText[props.conversationId] = value;
});
let restored: string | null = null;
watch(
    () => connection.preservedText[props.conversationId],
    (preserved) => {
        if (typeof preserved === 'string' && preserved !== '' && body.value === '') {
            putBack(preserved);
            restored = preserved;
            delete connection.preservedText[props.conversationId];
        }
    },
    { immediate: true },
);
// FR-22's restore half: hydrate the persisted draft on thread open — the
// DraftStore contract ("the row simply persists") only SHOWS if someone
// reads it back. Live text always outranks the stored row: FS-05's
// preservedText and anything already typed win (body must still be empty
// when the fetch lands). applyingSync keeps the watcher from re-saving
// what the server just handed us.
// The saved draft has been asked for (or there is none to ask for): only then may a
// kept text be put back — below the draft, never in its place.
const draftChecked = ref(false);
// The server has said which reply draft it holds.
let draftRead = false;
// A note the agent had left half-written is in the box again: it says "Draft" until it is
// added or the box is emptied.
const noteBack = ref(false);
function when(so: () => boolean): Promise<void> {
    return new Promise((resolve) => {
        watch(
            so,
            (now) => {
                if (now) resolve();
            },
            { immediate: true },
        );
    });
}
/** The thread was answered: this person may see the conversation (now, not only before). */
const threadSeen = (): Promise<void> => when(() => props.threadReady !== false);
/** The kept text — above what the agent has typed while the conversation was loading. */
function joined(kept: string | null, typed: string): string {
    if (kept === null || typed.startsWith(kept)) return typed;
    return typed === '' ? kept : `${kept}\n\n${typed}`;
}
// Text came above what the agent is typing: for a moment Send sends nothing, or it would send
// words the agent has not seen yet.
let landedAt = -Infinity;
const justLanded = (): boolean => performance.now() - landedAt < 1_000;
function putAbove(kept: string): void {
    const both = joined(kept, body.value);
    if (body.value !== '' && both !== body.value) landedAt = performance.now();
    putBack(both);
}
// While a letter is being composed (a phone, an input method for Amharic) the box takes no
// text from the page, and its own text replaces what the page has set.
const composing = ref(false);
function composed(): void {
    setTimeout(() => (composing.value = false), 0); // the box hands over its text first
}
/** The box can take a text now. */
function boxFree(): Promise<void> {
    return when(() => !composing.value);
}
// Doc 07 FR-19 / Doc 12 FR-14..FR-16: the ready answers, as far as this box is concerned.
const macros = useMacros({
    conversationId: props.conversationId,
    t: () => props.t,
    box: () => inputEl.value,
    body,
    mode,
    ready: draftChecked,
    free: boxFree,
});
/** The note that was not saved while the box was in Reply: added once more, it is the same note. */
let failedNote: { text: string; series: ReturnType<typeof seriesFor> } | null = null;
/** Into a note box only (N-04). */
async function bringNoteBack(): Promise<void> {
    if (leftNote(props.conversationId) === null) return;
    await threadSeen();
    await boxFree();
    const note = leftNote(props.conversationId);
    if (note === null || !alive || mode.value !== 'note') return;
    forgetNote(props.conversationId); // the box has it now
    // The page was rebuilt, and the note above this one was on its way: that is the send's business.
    if (restored !== null && body.value === restored && restored.endsWith(`\n${note}`))
        putBack(note);
    else putAbove(note);
    if (failedNote !== null && body.value === failedNote.text) {
        const series = { ...failedNote.series, ended: false };
        adoptSeries(currentUserId(), props.conversationId, series);
    }
    failedNote = null;
    noteBack.value = true;
}
/** Which reply draft the server holds. False: no answer. One question at a time. */
let asking: Promise<boolean> | null = null;
function askForDraft(): Promise<boolean> {
    asking ??= readDraft().finally(() => (asking = null));
    return asking;
}
async function readDraft(): Promise<boolean> {
    await saving; // the answer is to be about them too
    const askedBefore = draftOnServer;
    const outBefore = out.length;
    try {
        const response = await fetch(`/inbox/thread/${props.conversationId}/draft`, {
            headers: { Accept: 'application/json' },
            signal: AbortSignal.timeout(sendTimeout()), // then the next letter asks again
        });
        if (!response.ok) return false;
        const draft = (await response.json()) as {
            body: string | null;
            reply_key?: string | null;
            user_id?: string;
        };
        // Another person is signed in on this browser now: their reply is not for this page.
        if (draft.user_id !== undefined && draft.user_id !== currentUserId()) return false;
        // A save that has begun since then knows better.
        if (draftOnServer === askedBefore) {
            draftOnServer = noNote(props.conversationId, draft.body);
            // It begins with a reply that is out of the box: that was sent while this answer was
            // on its way, or waits on the list. The server cuts it when it lands.
            const above = [
                ...out.slice(outBefore),
                ...[...connection.queued, ...connection.kept].map((row) => ({
                    key: row.id,
                    text: row.body,
                })),
            ].find((one) => one.key === draft.reply_key);
            if (above !== undefined && draftOnServer !== null) {
                draftOnServer = without(draftOnServer, above.text) || draftOnServer;
            }
            draftStored = draftOnServer;
            const inBox = mode.value === 'reply' && turned === null ? serverForm(body.value) : '';
            if (draftStored !== null && inBox.startsWith(serverForm(draftStored))) {
                seen(draftStored);
            }
        }
        draftRead = true;
        return true;
    } catch {
        return false; // offline: nothing to restore from the server
    }
}
/** This reply was sent without a clear answer: only the same words go out under the same key. */
const maySent = (text: string): boolean =>
    unansweredReplyKey(props.conversationId, text) !== null &&
    connection.sendSeries[`${props.conversationId}|reply`]?.unanswered === true;
/** The agent has left before the saved reply was shown: what they typed is saved below it. */
async function saveEarly(): Promise<void> {
    const left = leftReply(props.conversationId);
    if (left === null || (!draftRead && !(await askForDraft()))) return;
    if (leftReply(props.conversationId) !== left) return; // back in a box, or the sign-in is over
    const saved = serverForm(draftStored ?? '');
    const known = left.known.some((one) => serverForm(one ?? '') === saved);
    // It may have arrived: joined to another text it would be a new reply. It waits in this tab.
    if (!known && saved !== '' && (left.maySent === true || maySent(left.text))) return;
    const both = known ? left.text : joined(draftStored, left.text);
    left.known.push(draftStored, both);
    left.text = both;
    left.early = false;
    if (both !== draftStored) await store(both, false);
}
/** (A note that has left the box is not in the way.) */
const sendsBox = (): boolean => sending.value && inFlight?.away !== true;
/** A send, or a question about one, holds the text of the box: it is not changed under it. */
const boxAtRest = (): Promise<void> =>
    when(() => body.value === '' || !(sendsBox() || reopenPrompt.value || raceConfirmOpen.value));
/** The saved reply comes into the reply box — or the newer one that only this tab has. */
let shows = 0;
async function showReply(): Promise<void> {
    // Looked at first: its save may be on its way, and the answer below be older than it.
    const before = leftReply(props.conversationId);
    const turn = shows;
    const answered = await askForDraft();
    if (before !== null || leftReply(props.conversationId) !== null) await threadSeen();
    await boxFree();
    await boxAtRest();
    // (A text that was a note until the switch is not joined to a reply by the page.)
    if (!alive || mode.value !== 'reply' || turned !== null) return;
    // (Two of these may have waited for one answer: what the first has put back is in the box.)
    // (Not a kept one that was sent since: the server has said so to the box before this one.)
    const looked = shows === turn && before?.out !== true ? before : null;
    const left = leftReply(props.conversationId) ?? looked;
    if (left !== null) {
        forgetReply(props.conversationId); // the box has it now, or a later text has won
        for (const one of left.known) mine.add(serverForm(one ?? ''));
        // The text this tab could not get saved is the newest — unless another device or tab
        // has written since: then that later text stays (Doc 04 EC-06), and the agent is told.
        const saved = answered ? draftOnServer : null;
        const newest = own(saved) || serverForm(left.text).startsWith(serverForm(saved ?? ''));
        if (newest || left.early === true) {
            if (newest) seen(saved);
            // Typed without having seen the saved reply: no text wins over the other.
            const alone = newest || left.maySent === true || maySent(left.text);
            if (!alone) seen(saved);
            putReply(alone ? left.text : joined(saved, left.text));
            if (serverForm(body.value) !== serverForm(saved ?? '')) void saveDraft(body.value);
            return;
        }
        draftSynced();
    }
    if (!answered || own(draftOnServer)) return;
    // It may have arrived, and sent again it is the same reply: nothing is joined to it.
    if (body.value !== '' && maySent(body.value)) return;
    // What was typed before it came stays, below it.
    const draft = draftOnServer ?? '';
    seen(draft);
    putReply(draft);
}
function putReply(text: string): void {
    shows += 1;
    // The same text already waits to be sent (or waits for the agent's decision):
    // it is not put into the box a second time, and its old draft is cleared.
    const waitsAlready =
        text !== '' &&
        [...connection.queued, ...connection.kept].some(
            (row) =>
                row.conversationId === props.conversationId &&
                row.mode === 'reply' &&
                // …or its half-written state, saved before the text was finished.
                // Compared as the server stores a text: the draft comes back without the
                // blanks at its ends, the waiting text has them still.
                (serverForm(row.body) === serverForm(text) ||
                    (typeof row.staleDraft === 'string' &&
                        serverForm(row.staleDraft) === serverForm(text))),
        );
    if (waitsAlready) {
        void saveDraft('');
        return;
    }
    if (text === '') return;
    // The page was rebuilt with the text the box had: that text is in this one already.
    const rebuilt =
        restored !== null &&
        body.value === restored &&
        (serverForm(text).startsWith(serverForm(restored)) ||
            text.endsWith(`\n\n${restored}`) ||
            // (the reply above it was on its way: that one is the send's business)
            serverForm(restored).endsWith(`\n${serverForm(text)}`));
    if (rebuilt) {
        dropPendingSave(); // of the text it had
        applyingSync = true;
        putBack(text);
        setTimeout(() => (applyingSync = false), 0);
        return;
    }
    const typed = body.value !== '';
    if (!typed && pendingDraft === '') dropPendingSave(); // the box is not empty any more
    applyingSync = !typed;
    // The earlier text itself, back from its draft: the same send as before.
    if (!typed) reviveSeries(currentUserId(), props.conversationId, text);
    putAbove(text);
    setTimeout(() => (applyingSync = false), 0);
}
onMounted(async () => {
    try {
        await (mode.value === 'note' ? bringNoteBack() : showReply());
    } finally {
        draftChecked.value = true;
    }
});

// Reconnect: the draft the server missed while offline is re-persisted — only what it has
// not confirmed, or a later text from another device would be written over (EC-06). A reply
// without a clear answer is not confirmed: this save asks the server what became of it. The
// queued chips for this conversation come from the store mirror.
watch(
    () => connection.state,
    (state, previous) => {
        if (state !== 'online' || previous === 'online') return;
        if (mode.value !== 'reply' && pendingDraft === null) return;
        if (unseen()) {
            void saveDue();
        } else if (
            mode.value === 'reply' &&
            body.value !== '' &&
            turned === null &&
            (serverForm(body.value) !== serverForm(draftStored ?? '') ||
                unansweredReplyKey(props.conversationId, body.value) !== null)
        ) {
            void saveDraft(body.value);
        }
    },
);
const queuedHere = computed(() => connection.queuedFor(props.conversationId));

/** The replies of this box that are out of it. */
const out: { key?: string; text: string }[] = [];
/**
 * The server's own rule: the draft goes when it is this text, the beginning of it, or — for a
 * reply — the earlier state this box named (DraftStore::clearSent). What was typed on below the
 * reply stays without it (DraftStore::cutSent).
 */
function serverLetGo(text: string, stale: string | null, below = true): void {
    const after = (draft: string | null): string | null => {
        if (draft === null || text.startsWith(draft) || draft === stale) return null;
        const rest = below ? without(draft, text) : null;
        if (rest === null) return draft;
        if (own(draft)) mine.add(serverForm(rest));
        return rest || null;
    };
    draftOnServer = after(draftOnServer);
    draftStored = after(draftStored);
    lastOwn = after(lastOwn);
}
/** A text is sent, or waits on the list: it leaves the box, and what is kept for the box. */
function letGo(sent: Flight): void {
    if (!alive || sent.away === true) return;
    const isReply = sent.kind === 'reply';
    const rest = without(body.value, sent.text);
    const held = isReply && mode.value === 'reply' ? sent.reply : sent.intact;
    if (rest !== null && (rest === '' || held)) {
        cut = rest !== '';
        body.value = rest;
    }
}
/** Not in the middle of a composed word: the box would put its own text back (Amharic keyboards). */
function sentIsOut(sent: Flight): void {
    if (alive && sent.kind === 'reply' && sent.reply && pendingDraft !== null) {
        const due = without(pendingDraft, sent.text);
        if (due === '') dropPendingSave();
        else if (due !== null) pendingDraft = due;
    }
    if (!alive || !composing.value) return letGo(sent);
    leaving = sent;
    void boxFree().then(settleSent);
}
function settleSent(): void {
    const sent = leaving;
    leaving = null;
    if (sent !== null) letGo(sent);
}
function afterSend(
    sent: Flight,
    series: { key: string; previousKeys: string[] },
    artifact: string | null = null,
    stale: string | null = null,
): void {
    const { kind: sendMode, text } = sent;
    if (sendMode === 'reply') filesAreOut(props.conversationId, sent.files ?? []);
    if (serverForm(text) === '') {
        // Files without a text: nothing leaves the box, and no draft is theirs.
    } else if (sendMode === 'reply') {
        out.push(sent);
        serverLetGo(text, stale, sent.reply);
        replyIsOut(props.conversationId, text, sent.reply, stale);
    } else {
        serverLetGo(text, null, false);
        if (sent.draft === true) noteIsOut(props.conversationId, text);
    }
    if (serverForm(text) !== '') sentIsOut(sent);
    // It is sent: "Not sent" from an earlier try of it is no longer true.
    sendFailure.value = null;
    // Only this send's own key: a later text of the conversation keeps the one it has.
    dropSeriesOf(currentUserId(), props.conversationId, sendMode, series);
    if (sendMode === 'reply') {
        macros.gone(sent.macros ?? []);
        // Only the Copilot text that was sent: one inserted meanwhile keeps its reference.
        if (aiArtifactId.value === artifact) aiArtifactId.value = null;
        reopenPrompt.value = false;
        reopenText.value = null;
        raceBy.value = null; // answered
    }
}
// A send of this conversation was answered "sent" after its box had gone: this box lets
// go of that text too — once it shows what it should (the saved draft has been asked for).
watch(
    [() => connection.sentAway[props.conversationId], () => draftChecked.value],
    ([sent, ready]) => {
        if (!sent || !ready) return;
        delete connection.sentAway[props.conversationId];
        const before = body.value;
        // (A reply that is only looked at in Note is a reply.)
        const looked = mode.value === 'note' && writtenAs === 'reply' && before !== '';
        if ((looked ? 'reply' : mode.value) !== sent.mode) {
            // Text of the OTHER kind is never let go. A note went out and the reply box
            // holds the same words: they are the agent's reply, and its draft is saved
            // again (the note door cleared a draft that was the note's own text).
            // (Not when it is still the note it was, in this box by the switch alone: N-04.)
            // (Nor when it came into this box from the draft that the note was before.)
            if (mode.value === 'reply' && turned === null && body.value === sent.text) {
                if (sent.draft === true && cameBack === sent.text) body.value = '';
                else void saveDraft(sent.text);
            }
        } else if (
            begunAfter === sent ||
            (sent.next !== undefined && serverForm(body.value) === serverForm(sent.next))
        ) {
            // The agent's next reply: nothing of it leaves.
        } else if (sent.exact) {
            // It went out from the waiting list: only a box that shows exactly it lets go.
            if (serverForm(body.value) === serverForm(sent.text)) body.value = '';
        } else {
            const intact = sent.intact ?? true;
            sentIsOut({ text: sent.text, kind: sent.mode, intact, reply: intact });
            // Or it shows the half of it that was saved before the whole was typed.
            if (sent.stale !== undefined && serverForm(body.value) === serverForm(sent.stale)) {
                body.value = '';
            }
        }
        begunAfter = null;
        // It is sent: "Not sent" from another try of it is no longer true. (A box that still
        // holds text keeps its line: that is the line of another send.)
        if (before !== '' && body.value === '') sendFailure.value = null;
        if (body.value !== before && mode.value === 'reply') {
            // Its draft goes with it — now: the box may have been filled from that draft
            // a moment ago, and the page's own slower save is held back then.
            dropPendingSave();
            void saveDraft(body.value);
        } else if (looked && body.value !== before) {
            cut = true;
            dropPendingSave();
            saveBehind(body.value, false);
        }
    },
    { immediate: true },
);

// Which box of this conversation is on the page, and what it shows: a send of an EARLIER
// box that fails now is not put on the waiting list while its text stands here.
const boxId = mintIdempotencyKey();
watch(
    [mode, body],
    ([boxMode, text]) => {
        connection.openBox[props.conversationId] = {
            mode: boxMode,
            text,
            box: boxId,
            kind: () => writtenAs,
        };
    },
    { immediate: true, flush: 'sync' },
);
onBeforeUnmount(() => {
    if (connection.openBox[props.conversationId]?.box === boxId) {
        delete connection.openBox[props.conversationId];
    }
});
watch(
    () => connection.failedAway[props.conversationId],
    (failed) => {
        if (!failed) return;
        delete connection.failedAway[props.conversationId];
        if (failed.kind === 'reopen' && mode.value === 'reply' && body.value === failed.text) {
            pendingThen.value = failed.then;
            pendingAbout = failed.ticketId;
            reopenText.value = failed.text;
            reopenFiles = readyFiles(props.conversationId);
            reopenStale = null;
            reopenMacros = macros.going();
            reopenPrompt.value = true; // Doc 06 EC-08's dialog
            return;
        }
        sendFailure.value =
            failed.kind === 'refused'
                ? { kind: 'refused', reason: failed.reason }
                : { kind: 'temporary', reason: '', unanswered: failed.unanswered };
    },
    { immediate: true },
);

// ── send paths — SEPARATE, per mode (FR-17's structural arm) ──────────────
/**
 * `fixed` = the reply a question was asked about (Doc 06 EC-08's "reopen and send"): that
 * text goes out, as a reply — not whatever the box holds, or is set to, by now.
 */
async function send(
    then: string | null = null,
    confirmReopen = false,
    fixed: string | null = null,
    about: string | null = props.panelTicketId,
): Promise<void> {
    if (sending.value) return;
    settleSent();
    const asReply = fixed !== null || mode.value === 'reply';
    const files = !asReply ? [] : fixed !== null ? reopenFiles : readyFiles(props.conversationId);
    // Never without a file that the agent has put there: it is still on its way, or it failed.
    fileHold.value = asReply && fixed === null ? holdsReply(props.conversationId) : null;
    if (fileHold.value !== null) return;
    if ((fixed ?? body.value).trim() === '' && files.length === 0) return;
    if (fixed === null && justLanded()) return;
    // Doc 12 BR-04: a placeholder nobody filled in stops the send here; the server refuses it too.
    if (fixed === null && macros.stopsSend()) return;

    // FR-16: a colleague replied since typing began → non-blocking confirm. Asked BEFORE the
    // queue below: a queued reply goes out by itself, so later there is nobody left to ask.
    if (
        raceBy.value !== null &&
        !raceConfirmOpen.value &&
        mode.value === 'reply' &&
        !confirmReopen
    ) {
        pendingThen.value = then;
        pendingAbout = about;
        raceConfirmOpen.value = true;
        return;
    }
    raceConfirmOpen.value = false;

    // Before the first await: a second press finds this and stops (one press, one send).
    sending.value = true;
    sendFailure.value = null;
    const sendMode = fixed !== null ? 'reply' : mode.value;
    const text = fixed ?? body.value;
    const worded = serverForm(text) !== ''; // else it is only files
    const artifact = aiArtifactId.value;
    const ticketId = about; // ADR 0045: also a plain reply says which ticket the page shows
    const begun = body.value.startsWith(text);
    const flight: Flight = { text, kind: sendMode, intact: begun, reply: begun, files };
    flight.macros = sendMode === 'reply' ? (fixed !== null ? reopenMacros : macros.going()) : [];
    flight.late = openSaves > 0;
    flight.draft =
        sendMode === 'note' &&
        (writtenAs === 'reply' ||
            [draftStored, draftOnServer].some(
                (one) => one !== null && own(one) && text.startsWith(one),
            ));
    inFlight = worded ? flight : null;
    if (sendMode === 'reply' && worded) {
        tried.push(serverForm(text));
        flying = text;
        if (turned !== null) turned.sent = true;
    } else if (sendMode === 'note') {
        writtenAs = 'note'; // also a reply text that was only looked at in Note until now
    }
    // The text is on its way: no draft of it is written from here on. (Behind Doc 06 EC-08's
    // question the box may hold the NEXT text already: that one is still to be saved.)
    const itsOwn = (pending: string): boolean =>
        sendMode === 'reply' ? fixed === null || pending === text : text.startsWith(pending);
    if (worded && pendingDraft !== null && (pendingDraft !== '' || sendMode === 'reply')) {
        if (itsOwn(pendingDraft)) dropPendingSave();
    }
    if (flight.draft) void noReplyDraftAnyMore(text);
    // Doc 04 FR-20: the server clears the draft of this text, its saved beginning, or the
    // earlier state this box names — and no other: what the agent writes next keeps its
    // draft. Named is the text this box last asked to save; when that is the sent text
    // itself (its save may never have arrived), the one the server last answered for.
    // A NOTE names nothing: a reply the agent had begun keeps its draft when a note is
    // added (the server clears only a draft that is the note's own text or beginning).
    const namedDraft = draftOnServer !== text ? draftOnServer : draftStored;
    const staleDraft = !worded
        ? null // only files: no draft is theirs
        : fixed !== null
          ? reopenStale // the answer to the question: what the asked reply itself named
          : sendMode === 'reply' && namedDraft !== text && own(namedDraft)
            ? namedDraft
            : null; // … nor does a text that has another reply behind it, not shown yet
    // The box has gone (the agent moved on) and the send did not end as "sent": the
    // waiting list takes it — it tries again, or asks, or keeps the text to put back.
    const handOver = async (failed: {
        kind: 'temporary' | 'refused' | 'reopen';
        reason: string;
        unanswered?: 'reply' | 'note';
    }): Promise<void> => {
        // The agent is back in this conversation and its box shows this text (as it was
        // — as the server stores it — or typed on): it is there to be sent again, under its key. A second copy
        // on the waiting list would reach the customer as a second message.
        const open = connection.openBox[props.conversationId];
        if (
            open !== undefined &&
            // (Also a reply that is looked at in Note - not a note that begins like it.)
            (open.mode === sendMode || (sendMode === 'reply' && open.kind() === 'reply')) &&
            serverForm(open.text).startsWith(serverForm(text))
        ) {
            connection.failedAway[props.conversationId] = { ...failed, text, then, ticketId };
            return;
        }
        const kept = await queueSend(waiting).catch(() => null);
        if (kept === null) {
            if (!worded) return; // the server has the files: they are in the box when it is back
            // Nowhere to keep it: this tab does, with what was written below it.
            const whole = flight.below === undefined ? text : `${text}\n${flight.below}`;
            if (sendMode === 'note') {
                const left = leftNote(props.conversationId);
                leaveNote(
                    props.conversationId,
                    left === flight.below ? whole : joined(text, left ?? ''),
                );
                return;
            }
            const left = leftReply(props.conversationId);
            const its = left === null || left.text === flight.below;
            leaveReply(props.conversationId, {
                text: its ? whole : joined(text, left.text),
                known: [...(left?.known ?? []), ...mine],
                early: left?.early === true,
                maySent: whole === text && its && failed.unanswered !== undefined,
            });
            return;
        }
        if (sendMode === 'reply') {
            filesAreOut(props.conversationId, files);
            if (worded) replyIsOut(props.conversationId, text, flight.reply);
        } else if (flight.draft === true) {
            noteIsOut(props.conversationId, text);
        }
        // The list has the text and its key now. The box's own memory of that key goes —
        // unless a newer box of this conversation has begun another text meanwhile: the
        // same words typed again later are a new message.
        dropSeriesOf(currentUserId(), props.conversationId, sendMode, series);
        void flushQueue();
    };
    /** The box holds something else by now: the list takes this one, and what follows it stays. */
    const toTheList = async (): Promise<boolean> => {
        if ((await queueSend(waiting)) === null) return false;
        if (sendMode === 'reply') filesAreOut(props.conversationId, files);
        if (!worded) {
            // only files: nothing leaves the box
        } else if (sendMode === 'reply') {
            out.push(flight);
            serverLetGo(text, null, flight.reply);
            replyIsOut(props.conversationId, text, flight.reply);
        } else if (flight.draft === true) {
            noteIsOut(props.conversationId, text);
        }
        if (worded) sentIsOut(flight);
        dropSeriesOf(currentUserId(), props.conversationId, sendMode, series);
        void flushQueue();
        return true;
    };
    /** The reply is behind a note: nothing in the box could be sent again. */
    const behindNote = (): boolean =>
        sendMode === 'reply' &&
        mode.value === 'note' &&
        !(writtenAs === 'reply' && without(body.value, text) !== null);
    /** The note is not saved, and Reply was pressed meanwhile: it waits in the note box (N-04). */
    const noteAgain = (): void => {
        if (flight.away !== true) return;
        flight.away = false;
        failedNote = { text, series };
        leaveNote(props.conversationId, joined(text, leftNote(props.conversationId) ?? ''));
        if (mode.value === 'note') void bringNoteBack();
    };
    const limit = new AbortController();
    const limitTimer = setTimeout(() => limit.abort(), sendTimeout());
    // The key belongs to this exact text (lib/sendSeries.ts): the same text sent again
    // is the same send; a changed text is a new one that names the key it replaces.
    const ids = files.map((file) => file.id);
    const series = seriesFor(currentUserId(), props.conversationId, text, sendMode, ids);
    flight.key = series.key;
    if (sendMode === 'reply' && worded) flyingKey = series.key;
    const waiting = {
        id: series.key,
        conversationId: props.conversationId,
        mode: sendMode,
        body: text,
        then,
        ticketId,
        confirmReopen,
        previousKeys: series.previousKeys,
        staleDraft,
        customer: props.customerName,
        ...(flight.macros.length > 0 ? { macros: flight.macros } : {}),
        ...(files.length > 0 ? { files } : {}),
    };
    try {
        // FR-29: offline/reconnecting → the send WAITS, visibly, under its key; the
        // composer clears the way a real send would (the chip carries the text now —
        // BR-01, no lying). Also while an older send of this conversation still waits:
        // a new one goes behind it, never past it (FR-15's order).
        if (connection.readOnly || connection.queuedFor(props.conversationId).length > 0) {
            if ((await queueSend(waiting)) === null) return; // nowhere to keep it: the text stays
            afterSend(flight, series, artifact, staleDraft);
            transitionFailures.value = [];
            if (!connection.readOnly) void flushQueue();
            return;
        }

        transitionFailures.value = [];
        markAttempted(currentUserId(), props.conversationId, sendMode);
        const response = await fetch(`/inbox/thread/${props.conversationId}/${sendMode}`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
            },
            signal: limit.signal,
            body: JSON.stringify({
                body: text,
                ...(ids.length > 0 ? { files: ids } : {}),
                idempotency_key: series.key,
                // Who is sending: the server refuses when the cookie is another person's now.
                ...(currentUserId() !== '' ? { queued_by: currentUserId() } : {}),
                stale_draft: staleDraft,
                ...supersedesField(series.previousKeys),
                ...(sendMode === 'reply'
                    ? {
                          ...(then ? { then } : {}),
                          ...(ticketId !== null ? { ticket_id: ticketId } : {}),
                          ...(confirmReopen ? { confirm_reopen: true } : {}),
                          // S09 step 12 (countersigned packet): the Copilot artifact this body
                          // came from — FR-15's original-in-metadata + FR-16's verdict ride the
                          // agent's own send (the 10b contract). Absent when nothing was inserted.
                          ...(artifact ? { ai_artifact_id: artifact } : {}),
                          ...(flight.macros.length > 0
                              ? { macros: flight.macros.map((macro) => macro.id) }
                              : {}),
                      }
                    : {}),
            }),
        });
        const payload = (await response.json().catch(() => null)) as {
            message_id?: unknown;
            code?: unknown;
            title?: unknown;
            transition?: { ok: boolean; to: string; detail?: string } | null;
            superseded?: { arrived?: boolean; waiting?: boolean } | null;
            macro_actions?: MacroOutcome[];
        } | null;

        if (payload?.code === 'queued_send_owner_mismatch') {
            // Another person is signed in on this browser now. Nothing was sent. The text
            // is kept for its writer — they are asked at their next sign-in — and the page
            // becomes the page of who is signed in.
            if ((await queueSend(waiting)) !== null)
                afterSend(flight, series, artifact, staleDraft);
            sessionLost();
            return;
        }
        if (response.status === 201 && typeof payload?.message_id === 'string') {
            emit('sent', payload.message_id);
            if (sendMode === 'reply') {
                connection.macrosDone(props.conversationId, payload.macro_actions);
            }
            const overtaken = openSaves > 0 || flight.late === true;
            if (worded && overtaken && (sendMode === 'reply' || flight.draft === true)) {
                void dropSentDraft(text, series.key, staleDraft, sendMode === 'note');
            }
            afterSend(flight, series, artifact, staleDraft);
            if (payload.superseded?.arrived === true) {
                connection.previousSent[props.conversationId] = sendMode;
            } else if (payload.superseded?.waiting === true) {
                // Not with the customer yet, but it will be: they get both all the same.
                connection.previousSent[props.conversationId] = 'waiting';
            }
            const refusedEdge =
                payload.transition && !payload.transition.ok
                    ? {
                          to: payload.transition.to,
                          detail: payload.transition.detail ?? '',
                          ticketId,
                      }
                    : null;
            if (!alive) {
                // The agent moved on meanwhile. The conversation's box, when it is there
                // again, lets go of the sent text and shows the refused status change.
                if (refusedEdge) connection.refuseTransition(props.conversationId, refusedEdge);
                if (!worded) return;
                connection.sentAway[props.conversationId] = {
                    mode: sendMode,
                    text,
                    intact: sendMode === 'reply' ? flight.reply : flight.intact,
                    ...(staleDraft !== null ? { stale: staleDraft } : {}),
                    ...(flight.draft === true ? { draft: true } : {}),
                    ...(flight.below !== undefined ? { next: flight.below } : {}),
                };
                return;
            }
            // FR-21: reply SENT, transition refused — rollback strip + retry.
            if (refusedEdge) {
                transitionFailures.value = withRefusal(transitionFailures.value, refusedEdge);
            }
            return;
        }
        // Refused for good, or only for now: the agent is told which.
        const refused =
            response.status >= 400 &&
            response.status < 500 &&
            response.status !== 408 &&
            response.status !== 429 &&
            typeof payload?.code === 'string';
        // "Not sent" needs our own server's word for it: its refusal code, for a "later" (429,
        // 503) the same, or its login page (signed out: no reply was taken). Anything else may
        // have come after the reply was stored: a gateway's 503, an error of ours after the
        // send, an answer that cannot be read — or this same reply went unanswered before.
        const signedOut =
            [401, 419].includes(response.status) ||
            (response.redirected && new URL(response.url).pathname === '/login');
        const unclear =
            series.unanswered === true ||
            (!signedOut &&
                (typeof payload?.code !== 'string' ||
                    response.status < 400 ||
                    response.status === 408 ||
                    (response.status >= 500 && response.status !== 503)));
        if (unclear) markUnanswered(currentUserId(), props.conversationId, series.key);
        const failure: SendFailure = refused
            ? {
                  kind: 'refused',
                  reason:
                      typeof payload?.title === 'string' ? payload.title : String(payload?.code),
              }
            : { kind: 'temporary', reason: '', ...(unclear ? { unanswered: sendMode } : {}) };
        if (payload?.code === 'file_gone') void refreshFiles(props.conversationId, true);
        if (!alive) {
            await handOver(
                response.status === 409 && sendMode === 'reply'
                    ? { kind: 'reopen', reason: '' }
                    : failure,
            );
            return;
        }
        if (response.status === 409 && sendMode === 'reply') {
            if (mode.value === 'reply' && body.value === text) {
                pendingThen.value = then;
                pendingAbout = ticketId;
                reopenText.value = text;
                reopenFiles = files;
                reopenStale = staleDraft;
                reopenMacros = flight.macros;
                reopenPrompt.value = true; // Doc 06 EC-08's dialog
                return;
            }
            // The box holds something else by now: the question is asked with its own
            // text (the waiting list's dialog), and what the agent is writing stays.
            await toTheList();
            return;
        }
        // Anything else: the text and its key stay, and the agent is told. The same text
        // sent again is the same send.
        noteAgain();
        if (behindNote() && (await toTheList())) return;
        sendFailure.value = failure;
    } catch {
        // No answer at all (or none in time). The text and its key stay: the next press —
        // direct or through the waiting list — is the same send, and the server answers
        // it only once.
        markUnanswered(currentUserId(), props.conversationId, series.key);
        if (!alive) {
            await handOver({ kind: 'temporary', reason: '', unanswered: sendMode }).catch(
                () => undefined,
            );
        } else if (!behindNote() || !(await toTheList().catch(() => false))) {
            noteAgain();
            sendFailure.value = { kind: 'temporary', reason: '', unanswered: sendMode };
        }
    } finally {
        clearTimeout(limitTimer);
        sending.value = false;
        flying = null;
        flyingKey = null;
        inFlight = null;
        // Not sent, and only looked at in Note: a note that is typed over it now saves it.
        const lookedAt = alive && sendMode === 'reply' && mode.value === 'note';
        if (lookedAt && writtenAs === 'reply' && sendFailure.value !== null) {
            stillToSave(body.value);
        }
        // A REPLY that is still in the reply box may have no saved draft: this send's
        // start held the save back. Nothing else is saved here — never a note (N-04),
        // also when the agent has switched to Reply while the note was on its way.
        if (
            alive &&
            worded &&
            sendMode === 'reply' &&
            mode.value === 'reply' &&
            body.value === text &&
            leaving === null && // it is sent, and leaves in a moment
            // Under Doc 06 EC-08's question another saved reply is not replaced yet.
            !(turned !== null && reopenPrompt.value && unseen())
        ) {
            sentAndHere(text);
        }
    }
}
/** It was sent as a reply and is still in the box: it is the agent's reply now. */
function sentAndHere(text: string): void {
    if (turned !== null) {
        // It takes the place of the older one - not of one that another tab wrote since, and
        // not while it may have arrived: then no draft of it is needed, and the older one waits.
        if (turned.before === draftOnServer && !maySent(text)) seen(draftOnServer);
        turned = null;
        writtenAs = 'reply';
    }
    void saveDraft(text);
}
/** "Cancel" under Doc 06 EC-08's question: the reply stays in the box, not sent. */
function reopenCancelled(): void {
    reopenPrompt.value = false;
    reopenText.value = null;
    // (While it is on its way after all, the end of that send decides.)
    if (sending.value || turned?.sent !== true || body.value !== turned.text) return;
    sentAndHere(turned.text);
}

// ── Kept texts of this conversation that wait for the agent's decision ─────
// Doc 06 EC-08's question for a reply whose ticket was resolved while it waited,
// and the same shape for a reply written under an earlier sign-in. The text is
// shown IN the question: the reply box may hold something else by now.
const heldHere = computed(() => connection.heldFor(props.conversationId));
const held = computed((): QueuedSend | null => heldHere.value[0] ?? null);
// "Decide later": the question steps aside for this visit, the reply stays kept, and a
// line in the reply box leads back to the question.
const heldLater = ref<string | null>(null);
const heldAsked = computed(
    () => held.value !== null && !reopenPrompt.value && heldLater.value !== held.value.id,
);
const laterButton = ref<HTMLButtonElement | null>(null);
// The question takes the keyboard — on the answer that changes nothing.
const focusQuestion = (): void => void nextTick(() => laterButton.value?.focus());
// Also for the NEXT question, when one was answered and another kept text waits.
watch(
    [heldAsked, () => held.value?.id ?? null],
    ([asked]) => {
        if (asked) focusQuestion();
    },
    { flush: 'post' },
);
/** "Decide later" (also Escape): the question steps aside and the reply box has the keyboard. */
function decideLater(): void {
    if (held.value === null) return;
    heldLater.value = held.value.id;
    void nextTick(() => inputEl.value?.focus());
}
onMounted(() => {
    if (heldAsked.value) focusQuestion();
});
const restoreHint = ref<'note' | 'reply' | null>(null);
const previousSent = computed(() => connection.previousSent[props.conversationId] ?? null);

/**
 * "Put the text back in the reply box" — never over what is there. An empty box
 * takes the text with its key (the same text is still the same send); a box that
 * holds text gets it appended below. A kept NOTE never goes into a customer reply
 * (and the reverse): then nothing moves and the agent is told why.
 */
/** The box cannot take this kept text now: it holds text of the other kind. */
const wrongModeFor = (send: QueuedSend): boolean =>
    body.value !== '' &&
    // (In the reply box by the switch alone: still a note, N-04.)
    (turned !== null && turned.sent !== true ? 'note' : mode.value) !== send.mode;
/** The box is here to stay and shows what it should: only then is a kept text moved. */
// One kept text is moved at a time: a second press waits until the first is done.
const restoring = ref(false);
const canRestore = computed(
    () => props.threadReady !== false && draftChecked.value && !sending.value && !restoring.value,
);
async function restoreKept(send: QueuedSend): Promise<boolean> {
    // No box, or a box that takes no text of this kind now (reply window closed,
    // connection paused, blocked): nothing moves, the text stays kept and is shown.
    if (!canRestore.value || !canTypeIn(send.mode)) {
        return false; // the row stays where it is
    }
    if (wrongModeFor(send)) {
        restoreHint.value = send.mode;
        return false;
    }
    restoring.value = true;
    try {
        restoreHint.value = null;
        const empty = body.value === '';
        // The box's own text may have been sent without an answer: its key is named too.
        const own = connection.sendSeries[`${props.conversationId}|${send.mode}`];
        const ownKeys =
            own === undefined
                ? []
                : own.attempted
                  ? [...own.previousKeys, own.key]
                  : own.previousKeys;
        if (send.mode === 'reply' && typeof send.staleDraft === 'string') {
            mine.add(serverForm(send.staleDraft)); // an older state of this one
        }
        mode.value = send.mode;
        putBack([body.value, send.body].filter((text) => text !== '').join('\n\n'));
        macros.back(send.macros ?? []);
        adoptSeries(currentUserId(), props.conversationId, {
            // The kept text alone is still the same send. Joined to other text it is a new
            // one — not tried yet — that names the kept send, so the server can say if THAT
            // arrived.
            key: empty ? send.id : mintIdempotencyKey(),
            mark: textMark(body.value),
            mode: send.mode,
            previousKeys: empty
                ? send.previousKeys
                : [...ownKeys, ...send.previousKeys, send.id].slice(-8),
            attempted: empty,
            ...(send.files === undefined ? {} : { files: send.files.map((file) => file.id) }),
        });
        await removeKept(send.id); // only now: the box holds the text
        await filesComeBack(props.conversationId, send.files ?? []);
        // The next question, if one waits, keeps the keyboard; else the box has it.
        void nextTick(() => {
            if (!heldAsked.value) inputEl.value?.focus();
        });
        return true;
    } finally {
        restoring.value = false;
    }
}
// A notice outside the composer asked for a kept text to come back here. Taken only
// when the box is here to stay; until then the request and the row are left alone.
watch(
    [() => connection.restoreRequest, canRestore],
    ([request, ready]) => {
        if (!ready || request === null || request.conversationId !== props.conversationId) return;
        connection.restoreRequest = null;
        const send = connection.kept.find((row) => row.id === request.id);
        if (send) void restoreKept(send);
    },
    { immediate: true },
);
watch(body, () => {
    if (body.value === '') {
        restoreHint.value = null;
        noteBack.value = false;
    }
});

// The same refusal, for a reply that waited in the queue first (offline.ts flushQueue).
watch(
    () => connection.refusedTransitions[props.conversationId],
    (refused) => {
        if (!refused) return;
        transitionFailures.value = withRefusal(transitionFailures.value, ...refused);
        delete connection.refusedTransitions[props.conversationId];
    },
    { immediate: true },
);

// B12-A01 AC-05: the one-tap retry.
async function retryTransition(refused: RefusedTransition): Promise<void> {
    const to = refused.to === 'resolved' ? 'resolve' : refused.to;
    const response = await fetch(`/inbox/thread/${props.conversationId}/transition`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: JSON.stringify({ to, ticket_id: refused.ticketId }),
    });
    if (response.ok) {
        transitionFailures.value = transitionFailures.value.filter(
            (one) => one.ticketId !== refused.ticketId,
        );
    }
}

function label(key: string, replacements: Record<string, string> = {}): string {
    let value = props.t[key] ?? '';
    for (const [token, replacement] of Object.entries(replacements))
        // A function: the replacement is put in as it is (a name may hold `$&`).
        value = value.replace(':' + token, () => replacement);
    return value;
}

// ── FR-31 (step 13): the shortcut map's composer commands ──────────────────
// R / N / ⌘Enter / Shift+E arrive as window CustomEvents from the one
// dispatcher — the composer keeps its internals private and answers the
// four commands the map names.
const inputEl = ref<HTMLTextAreaElement | null>(null);
// What is typed after a press on a button of this box goes on in it (lib/replyKeyboard.ts).
const pane = ref<HTMLElement | null>(null);
const { handBack } = useReplyKeyboard(
    () => pane.value,
    () => inputEl.value,
);
/** Send by a button: the next reply is written in the box, so the keyboard goes there. */
function pressSend(then: string | null = null): void {
    splitOpen.value = false;
    void send(then);
    if (!raceConfirmOpen.value) handBack();
}
/** As R and N do. (Chosen from the keyboard, the focus stays on the tab.) */
function pressMode(chosen: 'reply' | 'note', event: MouseEvent): void {
    mode.value = chosen;
    if (event.detail > 0) handBack();
}
// A question of this box is answered: its buttons are gone, and the keyboard with them.
watch(
    () => reopenPrompt.value || raceConfirmOpen.value,
    (asked) => {
        if (!asked && !heldAsked.value) handBack();
    },
    { flush: 'post' },
);

// S09 step 12 (the COUNTERSIGNED Doc 07 slot-fill packet): Doc 09's insert door.
// A Copilot artifact lands in the composer (reply or note mode), the artifact id
// is remembered for the send, and focus returns to the textarea (Doc 09 §13).
// Nothing here sends — the agent's send stays the agent's (BR-01).
const aiArtifactId = ref<string | null>(null);
function insertAi(
    text: string,
    kind: string,
    artifactId: string,
    target: 'reply' | 'note' = 'reply',
): void {
    void kind;
    mode.value = target;
    body.value = text;
    aiArtifactId.value = artifactId !== '' ? artifactId : null;
    inputEl.value?.focus();
}

// ── Doc 07 FR-18 (ADR 0083): files on a reply ──────────────────────────────
// Picked, dropped or pasted. A note carries none (N-04: it has no way out of the house, and the
// documents give it no files); the files of the reply wait until the box is a reply box again.
const fileBox = computed(() => boxOf(props.conversationId));
const fileHold = ref<'busy' | 'failed' | null>(null);
const fileSays = ref('');
const attachMenu = ref<InstanceType<typeof AttachMenu> | null>(null);
const takesFiles = computed(() => fileBox.value.maxBytes !== 0);
function addFiles(files: File[]): void {
    if (mode.value === 'note') fileSays.value = props.t.files_not_on_note ?? '';
    else if (!canTypeIn('reply')) fileSays.value = props.t.files_not_now ?? '';
    else if (!takesFiles.value) fileSays.value = props.t.files_not_here ?? '';
    else {
        const left = addToBox(props.conversationId, files);
        fileSays.value =
            left > 0 ? label('files_too_many', { most: String(fileBox.value.most) }) : '';
        inputEl.value?.focus();
    }
}
/** A picture from the clipboard. A copy that also has text (a table, a web page) is pasted as text. */
function pasted(event: ClipboardEvent): void {
    const files = [...(event.clipboardData?.files ?? [])];
    if (files.length === 0 || event.clipboardData?.types.includes('text/plain')) return;
    event.preventDefault();
    addFiles(files);
}
watch([mode, () => fileBox.value.files.map((file) => file.key + file.state).join()], () => {
    fileHold.value = null;
    fileSays.value = '';
});
onMounted(() => void refreshFiles(props.conversationId));
watch(
    () => [connection.threadRefetchTick, connection.threadLiveTick],
    () => {
        // Another tab or device may have sent them.
        if (fileBox.value.files.length > 0) void refreshFiles(props.conversationId);
    },
);
watch(
    () => connection.state,
    (state) => {
        if (state !== 'online') return;
        connectionIsBack(props.conversationId);
        void refreshFiles(props.conversationId);
    },
);
defineExpose({ insertAi, addFiles });
function onComposerCommand(event: Event): void {
    const command = (event as CustomEvent<{ command: string }>).detail?.command;
    switch (command) {
        case 'focus-reply':
            mode.value = 'reply';
            inputEl.value?.focus();
            return;
        case 'note-mode':
            mode.value = 'note';
            inputEl.value?.focus();
            return;
        case 'send':
            void send(null);
            return;
        case 'send-resolve':
            void send('resolve');
            return;
        default:
            return;
    }
}
onMounted(() => window.addEventListener('inbox:composer-command', onComposerCommand));
onBeforeUnmount(() => window.removeEventListener('inbox:composer-command', onComposerCommand));

// The scripted-stream hook (FR-16): the SAME entry points the realtime
// typing/message feed will call.
onMounted(() => {
    (window as unknown as Record<string, unknown>).__inboxComposer = {
        typing: (name: string | null) => (typingBy.value = name),
        colleagueReplied: (name: string) => (raceBy.value = name),
        // Doc 09's insert door, as the Copilot panel calls it.
        insertAi,
        state: () => ({
            mode: mode.value,
            state: composerState.value,
            transitionFailure: transitionFailures.value.at(-1) ?? null,
        }),
    };
});
</script>

<template>
    <div
        ref="pane"
        data-testid="composer"
        :data-mode="mode"
        :data-state="composerState"
        class="relative border-t"
        :style="{ borderColor: 'var(--ds-border)' }"
    >
        <!-- FR-29: the offline-queue strip + the queued chips (B1-S02's drawn
             states). role=status: the flush outcome is announced, not tinted. -->
        <p
            v-if="queuedHere.length > 0 && connection.readOnly"
            data-testid="offline-send-strip"
            role="status"
            class="px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            {{ label('offline_queued_strip', { count: String(queuedHere.length) }) }}
        </p>
        <div v-if="queuedHere.length > 0" class="flex flex-wrap gap-1.5 px-3 py-1">
            <span
                v-for="queued in queuedHere"
                :key="queued.id"
                data-testid="queued-send-chip"
                :data-state="connection.readOnly ? 'offline' : 'waiting'"
                class="rounded-full px-2 py-0.5 text-[10.5px]"
                :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
            >
                ◷ {{ connection.readOnly ? t.queued_chip : t.waiting_chip }}
            </span>
        </div>

        <!-- BR-01: a direct send that did not go out says so. -->
        <p
            v-if="sendFailure"
            data-testid="send-failed-line"
            :data-kind="sendFailure.kind"
            role="alert"
            class="px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{
                sendFailure.kind === 'refused'
                    ? label('send_refused', { reason: sendFailure.reason })
                    : sendFailure.unanswered === 'reply'
                      ? t.send_unanswered
                      : sendFailure.unanswered === 'note'
                        ? t.send_unanswered_note
                        : t.send_not_sent
            }}
        </p>

        <!-- The changed text went out as a NEW message, and the first one had arrived too. -->
        <p
            v-if="previousSent"
            data-testid="previous-sent-notice"
            :data-kind="previousSent === 'waiting' ? 'waiting' : 'sent'"
            role="status"
            class="flex items-center gap-2 px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{
                previousSent === 'waiting'
                    ? t.previous_waiting
                    : previousSent === 'note'
                      ? t.previous_sent_note
                      : t.previous_sent
            }}
            <button
                type="button"
                data-testid="previous-sent-close"
                class="ms-auto underline"
                @click="delete connection.previousSent[conversationId]"
            >
                {{ t.notice_close }}
            </button>
        </p>

        <!-- "Decide later" was the answer: the kept text still waits, and this leads back. -->
        <p
            v-if="held && !reopenPrompt && heldLater === held.id"
            data-testid="held-send-waiting"
            role="status"
            class="flex items-center gap-2 px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{ held.mode === 'note' ? t.held_waiting_note : t.held_waiting }}
            <button
                type="button"
                data-testid="held-send-decide"
                class="ms-auto underline"
                @click="heldLater = null"
            >
                {{ t.held_decide }}
            </button>
        </p>

        <!-- A kept note is never put into a customer reply (and the reverse). -->
        <p
            v-if="restoreHint"
            data-testid="restore-mode-hint"
            role="status"
            class="px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            {{ restoreHint === 'note' ? t.restore_wrong_mode_note : t.restore_wrong_mode_reply }}
        </p>

        <!-- EC-03: the other-device draft toast (Doc 04 EC-06's copy). -->
        <p
            v-if="draftSyncedToast"
            data-testid="draft-synced-toast"
            role="status"
            class="px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-text-ink)', color: 'var(--ds-page-bg)' }"
        >
            {{ t.draft_synced }}
        </p>

        <!-- FR-16: the collision strip (role=status; their draft NEVER shows). -->
        <p
            v-if="typingBy"
            data-testid="collision-strip"
            role="status"
            class="px-3 py-1 text-xs font-semibold"
            :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-ink)' }"
        >
            ✎ {{ label('collision_typing', { name: typingBy }) }}
        </p>

        <!-- FR-20: closing countdown strip (amber, inline over composer). -->
        <p
            v-if="composerState === 'closing'"
            data-testid="closing-strip"
            class="px-3 py-1 text-xs font-semibold"
            :style="{ background: 'var(--ds-window-soon-bg)', color: 'var(--ds-window-soon-fg)' }"
        >
            ⏱ {{ label('closing_strip', { time: windowExpiresAt ?? '' }) }}
        </p>

        <!-- FR-21: the rollback strip — reply SENT, transition refused. -->
        <p
            v-for="refused in transitionFailures"
            :key="refused.ticketId ?? ''"
            data-testid="transition-rollback"
            :data-detail="refused.detail"
            role="status"
            class="flex items-center gap-2 px-3 py-1 text-xs"
            :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
        >
            <!-- Not the ticket in the panel: its number says which one. -->
            <template
                v-if="refused.ticketId !== panelTicketId && ticketNumbers[refused.ticketId ?? '']"
            >
                #{{ ticketNumbers[refused.ticketId ?? ''] }}
            </template>
            {{ label('transition_failed', { detail: refused.detail }) }}
            <button
                type="button"
                data-testid="transition-retry"
                class="underline"
                @click="retryTransition(refused)"
            >
                {{ t.transition_retry }}
            </button>
        </p>

        <!-- FR-20: the terminal cards — the composer is their single renderer. -->
        <div
            v-if="composerState === 'expired' && mode === 'reply'"
            data-testid="expired-card"
            class="p-3"
        >
            <p class="text-sm font-semibold" :style="{ color: 'var(--ds-window-expired-fg)' }">
                {{ t.expired_title }}
            </p>
            <p
                data-testid="expired-hint"
                class="mt-1 text-xs"
                :style="{ color: 'var(--ds-text-secondary)' }"
            >
                {{ windowGuidance || t.expired_hint }}
            </p>
            <!-- P-EXPIRED-CARD (Doc 14): the drawn affordance (B1-S02) with the door behind it -->
            <template v-if="customerHasPhone && smsAvailable !== false">
                <button
                    type="button"
                    data-testid="expired-sms"
                    class="mt-2 rounded-md border px-2 py-1 text-xs"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        color: 'var(--ds-text-primary)',
                    }"
                    :disabled="smsSending || smsState?.kind === 'queued'"
                    @click="sendReengagementSms"
                >
                    {{ t.expired_sms }}
                </button>
                <p class="mt-1 text-xs" :style="{ color: 'var(--ds-text-muted)' }">
                    {{ t.expired_sms_notification_only }}
                </p>
                <p
                    v-if="smsState?.kind === 'queued'"
                    data-testid="expired-sms-queued"
                    class="mt-1 text-xs"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    role="status"
                >
                    {{ t.expired_sms_queued }}
                </p>
                <p
                    v-else-if="smsState?.kind === 'duplicate'"
                    data-testid="expired-sms-duplicate"
                    class="mt-1 text-xs"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    role="status"
                >
                    {{
                        (t.expired_sms_duplicate ?? '').replace(
                            ':minutes',
                            String(smsState.minutes),
                        )
                    }}
                </p>
                <p
                    v-else-if="smsState?.kind === 'skipped'"
                    data-testid="expired-sms-skipped"
                    class="mt-1 text-xs"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                    role="status"
                >
                    {{ (t.expired_sms_skipped ?? '').replace(':reason', smsState.reason) }}
                </p>
                <p
                    v-else-if="smsState?.kind === 'error'"
                    data-testid="expired-sms-error"
                    class="mt-1 text-xs"
                    :style="{ color: 'var(--ds-danger-fg)' }"
                    role="status"
                >
                    {{ t.expired_sms_error }}
                </p>
            </template>
            <p
                v-else-if="customerHasPhone"
                data-testid="expired-sms-unavailable"
                class="mt-2 text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                {{ t.expired_sms_unavailable }}
            </p>
            <p
                v-else
                data-testid="expired-no-phone"
                class="mt-2 text-xs"
                :style="{ color: 'var(--ds-text-muted)' }"
            >
                {{ t.expired_no_phone }}
            </p>
        </div>
        <div
            v-else-if="composerState === 'connection_paused' && mode === 'reply'"
            data-testid="paused-card"
            class="m-3 rounded-md border p-2 text-xs"
            :style="{
                background: 'var(--ds-danger-bg)',
                borderColor: 'var(--ds-danger-surface-border)',
                color: 'var(--ds-danger-text)',
            }"
        >
            {{ label('paused_card', { account: connectionAccount }) }}
            <a
                href="/admin/telegram/health"
                class="ms-1 underline"
                data-testid="paused-health-link"
                >{{ t.paused_link }}</a
            >
        </div>
        <p
            v-else-if="composerState === 'blocked_by_user' && mode === 'reply'"
            data-testid="blocked-user-card"
            class="m-3 rounded-md border p-2 text-xs"
            :style="{
                background: 'var(--ds-inset-bg)',
                borderColor: 'var(--ds-border)',
                color: 'var(--ds-text-ink)',
            }"
        >
            {{ t.blocked_user_card }}
        </p>
        <p
            v-else-if="composerState === 'conversation_blocked'"
            data-testid="conversation-blocked-card"
            class="m-3 rounded-md border p-2 text-xs"
            :style="{
                background: 'var(--ds-danger-bg)',
                borderColor: 'var(--ds-danger-surface-border)',
                color: 'var(--ds-danger-text)',
            }"
        >
            {{ t.blocked_conversation_card }}
        </p>

        <MacroStrip
            v-if="canType"
            :unfilled="macros.unfilled.value"
            :going="mode === 'reply' ? macros.going() : []"
            :outcomes="connection.macroOutcomes[conversationId] ?? []"
            :t="macros.t.value"
            @fill="macros.fillNext()"
            @drop="macros.drop"
            @close-outcomes="delete connection.macroOutcomes[conversationId]"
        />

        <!-- The input surface (FR-17's hard differentiation lives HERE). -->
        <div
            v-if="canType"
            data-testid="composer-surface"
            class="m-3 rounded-lg p-2"
            :style="
                mode === 'note'
                    ? {
                          background: 'var(--ds-note-bg)',
                          border: '2px dashed var(--ds-border-strong)',
                      }
                    : { background: 'var(--ds-panel-bg)', border: '1px solid var(--ds-border)' }
            "
        >
            <div class="mb-1 flex items-center gap-2">
                <div
                    role="tablist"
                    :aria-label="t.mode_reply + ' / ' + t.mode_note"
                    class="flex gap-1"
                >
                    <button
                        type="button"
                        role="tab"
                        data-testid="mode-reply"
                        :aria-selected="mode === 'reply'"
                        class="rounded px-2 py-0.5 text-xs font-semibold"
                        :style="
                            mode === 'reply'
                                ? {
                                      background: 'var(--ds-accent)',
                                      color: 'var(--ds-accent-contrast)',
                                  }
                                : { color: 'var(--ds-text-muted)' }
                        "
                        @click="pressMode('reply', $event)"
                    >
                        {{ t.mode_reply }}
                    </button>
                    <button
                        type="button"
                        role="tab"
                        data-testid="mode-note"
                        :aria-selected="mode === 'note'"
                        class="rounded px-2 py-0.5 text-xs font-semibold"
                        :style="
                            mode === 'note'
                                ? { background: 'var(--ds-note-fg)', color: 'var(--ds-note-bg)' }
                                : { color: 'var(--ds-text-muted)' }
                        "
                        @click="pressMode('note', $event)"
                    >
                        {{ t.mode_note }}
                    </button>
                </div>
                <p
                    v-if="mode === 'note'"
                    data-testid="note-mode-banner"
                    role="status"
                    class="text-[10px] font-bold uppercase"
                    :style="{ color: 'var(--ds-note-fg)' }"
                >
                    🔒 {{ t.note_banner }}
                </p>
                <span
                    v-if="body.length > 0 && (mode === 'reply' || noteBack)"
                    data-testid="draft-chip"
                    class="ms-auto rounded px-1.5 text-[10px]"
                    :style="{ background: 'var(--ds-inset-bg)', color: 'var(--ds-text-label)' }"
                >
                    ✏️ {{ t.draft_chip }}
                </span>
            </div>

            <textarea
                ref="inputEl"
                v-model="body"
                data-testid="composer-input"
                rows="3"
                class="w-full resize-y bg-transparent text-sm outline-none"
                :style="{ color: mode === 'note' ? 'var(--ds-note-fg)' : 'var(--ds-text-primary)' }"
                :placeholder="
                    mode === 'note'
                        ? t.placeholder_note
                        : label('placeholder_reply', { name: customerName })
                "
                :aria-label="
                    mode === 'note'
                        ? t.placeholder_note
                        : label('placeholder_reply', { name: customerName })
                "
                @paste="pasted"
                @compositionstart="composing = true"
                @compositionend="
                    composed();
                    macros.onComposed();
                "
                @beforeinput="macros.onBeforeInput($event as InputEvent)"
            ></textarea>

            <ReplyFileList
                v-if="mode === 'reply'"
                :conversation-id="conversationId"
                :t="t"
                @emptied="attachMenu?.focus()"
            />
            <p
                v-else-if="fileBox.files.length > 0"
                data-testid="files-wait-for-reply"
                class="my-1 text-xs"
                :style="{ color: 'var(--ds-note-fg)' }"
            >
                📎 {{ t.files_wait_for_reply }}
            </p>
            <p
                role="status"
                data-testid="files-say"
                class="text-xs"
                :style="{ color: mode === 'note' ? 'var(--ds-note-fg)' : 'var(--ds-text-ink)' }"
            >
                {{
                    fileHold === 'busy'
                        ? t.files_busy
                        : fileHold === 'failed'
                          ? t.files_failed
                          : fileSays
                }}
            </p>

            <div class="flex flex-wrap items-center gap-2">
                <AttachMenu
                    v-if="mode === 'reply' && takesFiles"
                    ref="attachMenu"
                    :endings="fileBox.endings"
                    :max-bytes="fileBox.maxBytes"
                    :most="fileBox.most"
                    :t="t"
                    @files="addFiles"
                />
                <!-- FR-19: palette trigger + the Doc 09 AI slot (violet law). -->
                <button
                    type="button"
                    data-testid="palette-trigger"
                    class="text-xs underline"
                    :style="{ color: 'var(--ds-text-muted)' }"
                    :aria-expanded="macros.open.value"
                    @click="macros.toggle()"
                >
                    {{ t.palette_hint }}
                </button>
                <button
                    v-if="voiceFlag"
                    type="button"
                    data-testid="voice-record"
                    class="rounded border px-1.5 py-0.5 text-[10px]"
                    :style="{
                        borderColor: 'var(--ds-border-strong)',
                        color: 'var(--ds-text-secondary)',
                    }"
                    :aria-label="t.voice_label"
                >
                    🎤
                </button>
                <!-- S09 step 12 (countersigned packet): the AI slot is a real slot — Doc 09 fills it; the placeholder is the fallback, unchanged. -->
                <slot name="ai-actions" :body="body" :mode="mode" :insert="insertAi">
                    <span
                        data-testid="ai-slot"
                        class="rounded border px-1.5 py-0.5 text-[10px]"
                        :style="{
                            borderColor: 'var(--ds-ai-fg)',
                            color: 'var(--ds-ai-fg)',
                            background: 'var(--ds-ai-bg)',
                        }"
                        :title="t.ai_slot_hint"
                        >✦ {{ t.ai_slot_title }}</span
                    >
                </slot>
                <!-- FR-18: live caps + the downgrade hint. -->
                <span
                    data-testid="caps-hint"
                    class="ms-auto text-[10px] tabular-nums"
                    :style="{ color: 'var(--ds-text-faint)' }"
                >
                    {{ label('caps_hint', { remaining: String(remaining), channel: channel }) }}
                </span>

                <!-- FR-21: the split button. -->
                <div class="relative">
                    <button
                        type="button"
                        data-testid="composer-send"
                        class="rounded-s-md px-3 py-1 text-xs font-semibold disabled:cursor-wait disabled:opacity-60"
                        :aria-busy="sending"
                        :style="
                            mode === 'note'
                                ? { background: 'var(--ds-note-fg)', color: 'var(--ds-note-bg)' }
                                : {
                                      background: 'var(--ds-accent)',
                                      color: 'var(--ds-accent-contrast)',
                                  }
                        "
                        :disabled="sending"
                        :aria-disabled="macros.unfilled.value.length > 0"
                        :aria-describedby="
                            macros.unfilled.value.length > 0 ? 'macro-unfilled' : undefined
                        "
                        :class="macros.unfilled.value.length > 0 ? 'opacity-60' : ''"
                        @click="pressSend()"
                    >
                        {{ mode === 'note' ? t.add_note : t.send_reply }}
                    </button>
                    <button
                        v-if="mode === 'reply'"
                        type="button"
                        data-testid="split-toggle"
                        class="rounded-e-md border-s px-1 py-1 text-xs"
                        :style="{
                            background: 'var(--ds-accent)',
                            color: 'var(--ds-accent-contrast)',
                            borderColor: 'var(--ds-accent-contrast)',
                        }"
                        :aria-label="t.split_menu"
                        :aria-expanded="splitOpen"
                        @click="splitOpen = !splitOpen"
                    >
                        ▾
                    </button>
                    <div
                        v-if="splitOpen && mode === 'reply'"
                        data-testid="split-menu"
                        role="menu"
                        class="absolute bottom-full end-0 z-30 mb-1 w-52 rounded-md border p-1"
                        :style="{
                            background: 'var(--ds-panel-bg)',
                            borderColor: 'var(--ds-border)',
                        }"
                    >
                        <button
                            type="button"
                            role="menuitem"
                            data-testid="send-resolve"
                            class="block w-full rounded px-2 py-1 text-start text-xs disabled:cursor-wait disabled:opacity-60"
                            :style="{ color: 'var(--ds-text-primary)' }"
                            :disabled="sending"
                            @click="pressSend('resolve')"
                        >
                            {{ t.send_and_resolve }}
                        </button>
                        <button
                            type="button"
                            role="menuitem"
                            data-testid="send-pending"
                            class="block w-full rounded px-2 py-1 text-start text-xs disabled:cursor-wait disabled:opacity-60"
                            :style="{ color: 'var(--ds-text-primary)' }"
                            :disabled="sending"
                            @click="pressSend('pending_customer')"
                        >
                            {{ t.send_and_pending }}
                        </button>
                    </div>
                </div>
            </div>

            <p
                v-if="mode === 'reply' && channel === 'telegram'"
                data-testid="downgrade-hint"
                class="mt-1 text-[10px]"
                :style="{ color: 'var(--ds-text-faint)' }"
            >
                {{ t.caps_downgrade }}
            </p>
        </div>

        <!-- FR-19: the ready answers. They hand words to the box; nothing in there sends. -->
        <MacroPalette
            v-if="macros.open.value && canType"
            :conversation-id="conversationId"
            :ticket-id="panelTicketId"
            :mode="mode"
            :by-slash="macros.bySlash.value"
            :early="macros.early.value"
            :t="macros.t.value"
            :xsrf="xsrf"
            @close="macros.close"
            @insert="macros.insert"
        />

        <!-- Doc 06 EC-08: the reopen prompt dialog. -->
        <div
            v-if="reopenPrompt"
            data-testid="reopen-dialog"
            role="alertdialog"
            aria-modal="true"
            :aria-label="t.reopen_title"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
        >
            <div class="w-80 rounded-lg p-4" :style="{ background: 'var(--ds-panel-bg)' }">
                <p class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ t.reopen_title }}
                </p>
                <p class="mt-1 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
                    {{ t.reopen_hint }}
                </p>
                <p
                    v-if="reopenText"
                    data-testid="reopen-text"
                    class="mt-2 max-h-32 overflow-auto whitespace-pre-wrap rounded border p-2 text-xs"
                    :style="{
                        borderColor: 'var(--ds-border)',
                        color: 'var(--ds-text-primary)',
                    }"
                >
                    {{ reopenText }}
                </p>
                <div class="mt-3 flex justify-end gap-2">
                    <button
                        type="button"
                        data-testid="reopen-cancel"
                        class="rounded border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="reopenCancelled"
                    >
                        {{ t.reopen_cancel }}
                    </button>
                    <button
                        type="button"
                        data-testid="reopen-confirm"
                        class="rounded px-2 py-1 text-xs font-semibold"
                        :style="{
                            background: 'var(--ds-accent)',
                            color: 'var(--ds-accent-contrast)',
                        }"
                        @click="send(pendingThen, true, reopenText, pendingAbout)"
                    >
                        {{ t.reopen_confirm }}
                    </button>
                </div>
            </div>
        </div>

        <!-- A kept reply that needs the agent's decision: the ticket was resolved while it
             waited (Doc 06 EC-08's question), or it was written under an earlier sign-in. -->
        <div
            v-if="held && heldAsked"
            data-testid="held-send-dialog"
            :data-reason="held.reason ?? ''"
            role="alertdialog"
            aria-modal="true"
            :aria-label="held.reason === 'ticket_resolved' ? t.reopen_title : t.held_earlier_title"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
            @keydown.stop
            @keydown.esc.stop="decideLater()"
        >
            <div class="w-96 rounded-lg p-4" :style="{ background: 'var(--ds-panel-bg)' }">
                <p class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ held.reason === 'ticket_resolved' ? t.reopen_title : t.held_earlier_title }}
                </p>
                <p
                    v-if="held.reason === 'ticket_resolved'"
                    class="mt-1 text-xs"
                    :style="{ color: 'var(--ds-text-secondary)' }"
                >
                    {{ t.held_not_sent }}
                </p>
                <p
                    data-testid="held-send-text"
                    class="mt-2 max-h-40 overflow-auto whitespace-pre-wrap rounded border p-2 text-xs"
                    :style="{ borderColor: 'var(--ds-border)', color: 'var(--ds-text-primary)' }"
                >
                    {{ keptWords(held) }}
                </p>
                <p class="mt-2 text-xs" :style="{ color: 'var(--ds-text-secondary)' }">
                    {{ held.reason === 'ticket_resolved' ? t.reopen_hint : t.held_earlier_hint }}
                </p>
                <!-- The box holds text of the other kind: said HERE, where the agent looks. -->
                <p
                    v-if="wrongModeFor(held)"
                    data-testid="held-send-wrong-mode"
                    role="status"
                    class="mt-2 rounded px-2 py-1 text-xs"
                    :style="{ background: 'var(--ds-warn-bg)', color: 'var(--ds-warn-text)' }"
                >
                    {{
                        held.mode === 'note'
                            ? t.restore_wrong_mode_note
                            : t.restore_wrong_mode_reply
                    }}
                </p>
                <div class="mt-3 flex flex-wrap justify-end gap-2">
                    <button
                        ref="laterButton"
                        type="button"
                        data-testid="held-send-later"
                        class="rounded border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="decideLater()"
                    >
                        {{ t.held_later }}
                    </button>
                    <button
                        type="button"
                        data-testid="held-send-restore"
                        class="rounded border px-2 py-1 text-xs disabled:opacity-50"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        :disabled="wrongModeFor(held) || !canRestore || !canTypeIn(held.mode)"
                        @click="restoreKept(held)"
                    >
                        {{ t.restore_text }}
                    </button>
                    <button
                        type="button"
                        data-testid="held-send-discard"
                        class="rounded border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="discardKept(held)"
                    >
                        {{ held.mode === 'note' ? t.held_discard_note : t.held_discard }}
                    </button>
                    <button
                        type="button"
                        data-testid="held-send-confirm"
                        class="rounded px-2 py-1 text-xs font-semibold"
                        :style="{
                            background: 'var(--ds-accent)',
                            color: 'var(--ds-accent-contrast)',
                        }"
                        @click="releaseHeld(held)"
                    >
                        {{ held.reason === 'ticket_resolved' ? t.reopen_confirm : t.held_send_now }}
                    </button>
                </div>
            </div>
        </div>

        <!-- FR-16: the send-race non-blocking confirm. -->
        <div
            v-if="raceConfirmOpen"
            data-testid="race-dialog"
            role="alertdialog"
            aria-modal="true"
            :aria-label="label('send_race_title', { name: raceBy ?? '' })"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-6"
        >
            <div class="w-80 rounded-lg p-4" :style="{ background: 'var(--ds-panel-bg)' }">
                <p class="text-sm font-semibold" :style="{ color: 'var(--ds-text-primary)' }">
                    {{ label('send_race_title', { name: raceBy ?? '' }) }}
                </p>
                <div class="mt-3 flex justify-end gap-2">
                    <button
                        type="button"
                        data-testid="race-cancel"
                        class="rounded border px-2 py-1 text-xs"
                        :style="{
                            borderColor: 'var(--ds-border)',
                            color: 'var(--ds-text-secondary)',
                        }"
                        @click="raceConfirmOpen = false"
                    >
                        {{ t.send_race_cancel }}
                    </button>
                    <button
                        type="button"
                        data-testid="race-send"
                        class="rounded px-2 py-1 text-xs font-semibold"
                        :style="{
                            background: 'var(--ds-accent)',
                            color: 'var(--ds-accent-contrast)',
                        }"
                        @click="
                            raceBy = null;
                            raceConfirmOpen = false;
                            send(pendingThen, false, null, pendingAbout);
                        "
                    >
                        {{ t.send_race_send }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
