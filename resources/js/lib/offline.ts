// FR-29 / T-07-client / EC-08 / FR-30 — the offline machine (S07 step 13).
//
// One machine, one reconciliation path: a drop flips the store to
// `reconnecting` the moment it is seen (FR-29's ≤2 s pill is render latency,
// not detection latency), a full browser-offline shows the cached last view
// read-only, and EVERY return to life runs the same sequence —
//
//   jitter (0–10 s, EC-08) → GET /inbox/sync?cursor (T-07, the SINGLE path)
//     → 429? honor Retry-After with backoff, try again (EC-08's shed)
//     → 401/403/419, or sent to the login page? the person was signed out or may not be here: reload
//     → anchor server clock (EC-07) · compare build_id (FR-30, passive)
//     → listen again (liveFeed.ts), with the channels of the rights they have NOW
//     → and only then refetch what is on screen: whatever happened before we were
//       listening is in that answer, whatever happens after it arrives live
//     → flush waiting sends IN ORDER with their idempotency keys
//       (SS-03: zero dupes — the key, not optimism, is the guarantee)
//
// WHAT HAPPENS TO A WAITING SEND (owner rulings 2026-12-29) — nothing is ever
// deleted silently; the text stays on the device until it is sent, or the agent
// decides:
//   - SENT (201 with a message id — a first send or a repeat, the same answer):
//     removed from the waiting list.
//   - The NETWORK failed: untouched; the flush stops, the reconnect starts over.
//   - A TEMPORARY server answer (429, 5xx, no clear answer, our own time-out):
//     kept, and the queue STOPS at it so order holds. Tried again after 2, 4, 8,
//     16 s and then every 30 s (never sooner than Retry-After). After 10 minutes
//     it is SET ASIDE with its text, and the sends behind it go on.
//   - The ticket was RESOLVED meanwhile (409 reopen_confirmation_required): kept,
//     and the agent is asked Doc 06 EC-08's question in that conversation.
//   - REFUSED for good (any other 4xx): kept, out of the way of the sends behind
//     it (BR-01: rolled back VISIBLY), and the agent can put the text back.
//   - SIGNED OUT, or the server says the send belongs to ANOTHER PERSON:
//     untouched and never sent here; the page reloads to who is signed in now.
// A waiting send belongs to the person who wrote it and to their sign-in
// (sendQueue.ts). Only one tab of a person flushes at a time (Web Locks): two
// tabs share one store, and two requests for one row would be two attempts.
//
// The live feed calls signalDrop()/catchUp() from its callbacks — the same seam
// the browser events and the test hook drive. The machine does not care who
// noticed the drop.
//
// When HTTP works but the WebSocket does not, the machine goes back to `online`:
// nobody may be kept from answering a customer because live updates are off. The
// amber pill stays (Workspace.vue) and poll() brings the news meanwhile.

import { anchorServerNow, serverNow } from './serverClock';
import {
    countFor,
    enqueueSend,
    readQueue,
    supersedesField,
    removeAllFor,
    removeSend,
    sweepLegacyQueue,
    updateSend,
    type QueuedSend,
} from './sendQueue';
import type { InsertedMacro, MacroOutcome } from './macros';
import { clearSeries, clearStoredSeries, hydrateSeries } from './sendSeries';
import { dropAllTexts } from './leftTexts';
import { useInboxConnection } from '../stores/inbox/connection';

/** The parts of T-07's answer the page renders from. */
export type SyncedState = {
    views: { key: string; hash: string; count: number }[];
    queues: { id: string; name: string; count: number }[];
};

/**
 * The tickets and conversations a sync slice is about, or `null` for "assume everything".
 * The ids live in each event's PAYLOAD (Doc 01 T-04's envelope) — reading them one level
 * higher found nothing, ever, and the slice was silently ignored.
 */
export function idsInSlice(events: { payload?: Record<string, unknown> | null }[]): Set<string> {
    const ids = new Set<string>();
    for (const event of events) {
        for (const [key, value] of Object.entries(event.payload ?? {})) {
            if (/(^|_)(ticket|conversation)_id$/.test(key) && typeof value === 'string') {
                ids.add(value);
            }
        }
    }
    return ids;
}

type MachineOptions = {
    buildId: string;
    xsrf: () => string;
    /** Every successful sync: the channel hashes and counts of the rights they have now. */
    onSynced: (state: SyncedState) => void;
    /** Start listening again; `false` = the WebSocket could not be reached. */
    listen: () => Promise<boolean>;
    /** Refetch what is on screen. `null` = everything, else only what these ids touch. */
    onCaughtUp: (changed: Set<string> | null) => void;
    /** The server no longer accepts this person here. */
    onSignedOut: () => void;
    /** §13 / B12-A01 AC-09: offline transitions + flush outcomes are ANNOUNCED. */
    announce: (message: string) => void;
    /** A flushed send landed — the thread refreshes to show the real bubble. */
    onFlushed: (conversationId: string) => void;
    /** The signed-in person: the owner of every send this page queues. */
    userId: string;
    /** Used ONLY in the names of this person's lock and channel between tabs. Never stored, never sent. */
    tenantId: string;
    /** The same for one sign-in, different after a new one (the server's page prop). */
    sessionMark: string;
};

let options: MachineOptions | null = null;
let jitterMaxMs = 10_000;
let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
let reconnectAttempt = 0;
// Only the newest attempt may decide anything: one that was still waiting for an answer when
// the network went away is over, whatever it hears later.
let currentAttempt = 0;
// Two questions can be on their way at once. Each has a number; an answer older than one that
// was already applied changes nothing: clock, cursor, rights and counts stay the newer ones.
let lastAsked = 0;
let lastApplied = 0;
// EC-08: the server asked not to be asked again before this moment (performance.now()).
let shedUntil = 0;
// The page is being left (or reloaded): that goes wherever it was told to go.
let leavingPage = false;

function store(): ReturnType<typeof useInboxConnection> {
    return useInboxConnection();
}

export function initOfflineMachine(opts: MachineOptions): void {
    options = opts;
    window.addEventListener('offline', () => signalDrop('browser-offline'));
    window.addEventListener('online', () => signalUp());
    window.addEventListener('beforeunload', () => {
        leavingPage = true;
        // Not every one of them ends the page: a file download, or "stay on this page".
        setTimeout(() => (leavingPage = false), 10_000);
    });
    hydrateSeries(opts.userId);
    if (typeof BroadcastChannel !== 'undefined') {
        queueChannel?.close();
        queueChannel = new BroadcastChannel(`inbox-send-queue:${opts.tenantId}:${opts.userId}`);
        // Another tab of this person changed the shared store: show what is there now —
        // and take care of what waits there. The tab that queued it or held its retry
        // timer may be gone; "will send by itself" must be true in every tab.
        queueChannel.onmessage = () =>
            void refreshQueueMirror().then(() => {
                const head = store().queued[0];
                if (head !== undefined && store().state === 'online' && !store().flushing) {
                    armRetry(head.notBefore === null ? 0 : head.notBefore - sendClock());
                }
            });
    }
    // Rows from before a row had an owner are never sent — counted, deleted, reported.
    // Then: a previous page may have died with sends still waiting (B12-A01 AC-07's
    // reload case): mirror them, and flush if we are online.
    void sweepLegacyQueue()
        .then((legacy) => {
            if (legacy > 0) {
                store().lostFromStore = Math.max(0, store().lostFromStore) + legacy;
            }
            return refreshQueueMirror();
        })
        .then(() => {
            if (store().state === 'online' && store().queued.length > 0) {
                void flushQueue();
            }
        });
}

/** The signed-in person of this page, or '' before the machine started. */
export function currentUserId(): string {
    return options?.userId ?? '';
}

/** This person's sign-in on this page: another one after a new sign-in, also of the same person. */
export function currentSignIn(): string {
    return options === null ? '' : `${options.userId}|${options.sessionMark}`;
}

/** The server no longer takes this page for who it says it is: go to who is signed in now. */
export function sessionLost(): void {
    if (!leavingPage) {
        dropAllTexts();
        options?.onSignedOut();
    }
}

/** EC-08's jitter is real by default; tests pin it to zero. */
export function setJitterMax(ms: number): void {
    jitterMaxMs = ms;
}

export function signalDrop(reason: string, jitterMs: number = jitterMaxMs): void {
    // navigator.onLine false = the browser KNOWS there is no network — the
    // full-offline screen posture; a socket drop with a live network is the
    // amber reconnecting posture. Both are read-only (FR-29).
    if (reason === 'browser-offline' || !navigator.onLine) {
        goOffline();
        return;
    }
    const connection = store();
    if (connection.state !== 'online') {
        return;
    }
    connection.state = 'reconnecting';
    options?.announce('reconnecting');
    scheduleReconnect(jitterMs);
}

/**
 * No network at all — also when the page was ALREADY reconnecting: the live connection often
 * goes first, and the banner must still say so within 2 s (FR-29). What was planned or under
 * way for the old network ends here; the browser's `online` event starts again from zero.
 */
function goOffline(): void {
    const connection = store();
    if (connection.state === 'offline') {
        return;
    }
    connection.state = 'offline';
    if (reconnectTimer !== null) {
        clearTimeout(reconnectTimer);
        reconnectTimer = null;
    }
    reconnectAttempt = 0;
    currentAttempt += 1;
    options?.announce('offline');
}

export function signalUp(): void {
    const connection = store();
    if (connection.state === 'online') {
        return;
    }
    connection.state = 'reconnecting';
    scheduleReconnect();
}

function scheduleReconnect(jitterMs: number = jitterMaxMs): void {
    if (reconnectTimer !== null) {
        return;
    }
    const jitter = Math.floor(Math.random() * (Math.min(jitterMs, jitterMaxMs) + 1));
    reconnectTimer = setTimeout(
        () => {
            reconnectTimer = null;
            void attemptReconnect();
        },
        Math.max(jitter, shedUntil - performance.now()),
    );
}

function retryIn(ms: number): void {
    reconnectAttempt += 1;
    reconnectTimer = setTimeout(() => {
        reconnectTimer = null;
        void attemptReconnect();
    }, ms);
}

/**
 * FR-30: an answer of the server names its build. Skew is a PASSIVE toast — never a forced
 * reload, never mid-composition interruption. The banner renders from this flag.
 */
export function noticeBuild(id: string | undefined): void {
    if (options !== null && typeof id === 'string' && id !== options.buildId) {
        store().skewDetected = true;
    }
}

/** One T-07 round trip: its answer applied, or the milliseconds to wait before another. */
async function sync(): Promise<{ changed: Set<string> | null } | { waitMs: number } | null> {
    if (options === null) {
        return null;
    }
    const connection = store();
    const slower = Math.min(30_000, 2_000 * 2 ** Math.min(reconnectAttempt + 1, 4));
    let response: Response;
    const number = ++lastAsked;
    try {
        const cursor = connection.syncCursor;
        response = await fetch(
            '/inbox/sync' + (cursor ? '?cursor=' + encodeURIComponent(cursor) : ''),
            { headers: { Accept: 'application/json' } },
        );
    } catch {
        // Still down — the browser online event or the next signalUp retries;
        // hold a slow heartbeat so a silent recovery is still found.
        return { waitMs: slower };
    }

    if (response.status === 429) {
        // EC-08: the server is shedding a storm — honor it, with headroom.
        const retryAfter = Number(response.headers.get('Retry-After') ?? '0');
        const backoff = Math.min(30_000, 1_000 * 2 ** Math.min(reconnectAttempt + 1, 5));
        const waitMs = Math.max(retryAfter * 1000, backoff) + Math.floor(Math.random() * 1_000);
        shedUntil = performance.now() + waitMs;
        return { waitMs };
    }
    // A page route sends a signed-out person to the login page: a redirect, not a 401.
    if (response.redirected || [401, 403, 419].includes(response.status)) {
        if (!leavingPage) {
            sessionLost();
            return null;
        }
        return { waitMs: slower }; // still here then? ask again
    }
    if (!response.ok) {
        return { waitMs: slower };
    }

    const body = (await response.json()) as Partial<SyncedState> & {
        events: { payload?: Record<string, unknown> | null }[];
        next_cursor: string | null;
        start_cursor?: string | null;
        overflow: boolean;
        server_now: string;
        build_id: string;
    };

    if (number < lastApplied) {
        return { changed: new Set() }; // the newer answer covered the same news, and more
    }
    lastApplied = number;

    anchorServerNow(body.server_now);
    connection.syncCursor = body.next_cursor ?? body.start_cursor ?? null;

    noticeBuild(body.build_id);
    if (body.views && body.queues) {
        options.onSynced({ views: body.views, queues: body.queues });
    }

    // T-07: an overflow means "abandon deltas, refetch whole".
    return { changed: body.overflow ? null : idsInSlice(body.events) };
}

async function attemptReconnect(): Promise<void> {
    const connection = store();
    if (connection.state === 'online' || options === null) {
        return;
    }
    const attempt = ++currentAttempt;
    const answer = await sync();
    if (answer === null || attempt !== currentAttempt) {
        return;
    }
    if ('waitMs' in answer) {
        retryIn(answer.waitMs);
        return;
    }
    await options.listen();
    if (attempt !== currentAttempt) {
        return;
    }
    if (!navigator.onLine) {
        goOffline(); // gone again meanwhile; its return starts over
        return;
    }
    reconnectAttempt = 0;
    connection.state = 'online';
    // Everything, not only the slice: the slice stops at the server's watermark, some
    // seconds ago (A-33), and the last seconds are the ones we were not listening.
    options.onCaughtUp(null);
    options.announce('online');
    await flushQueue();
}

let catchingUp = false;

/**
 * The live feed is up, or back, while the page itself never left `online`. `everything`:
 * refetch all that is on screen; otherwise only what the slice says has changed.
 */
export async function catchUp(everything = true): Promise<void> {
    if (catchingUp || store().state !== 'online' || options === null) {
        return; // one is on its way already, or attemptReconnect() does the same
    }
    catchingUp = true;
    const answer = await sync();
    if (answer !== null && 'waitMs' in answer) {
        setTimeout(() => {
            catchingUp = false;
            void catchUp(everything);
        }, answer.waitMs);
        return;
    }
    catchingUp = false;
    if (answer !== null) {
        options.onCaughtUp(everything ? null : answer.changed);
    }
}

/** Without a WebSocket: ask what changed, refetch only that. Quiet when it fails. */
export async function poll(): Promise<void> {
    if (store().state !== 'online') {
        return;
    }
    const answer = await sync();
    if (answer !== null && 'changed' in answer) {
        options?.onCaughtUp(answer.changed);
    }
}

// ── The waiting list ────────────────────────────────────────────────────────

let sendRetrySteps: readonly number[] = [2_000, 4_000, 8_000, 16_000];
let sendRetrySteadyMs = 30_000;
const SEND_GIVE_UP_MS = 600_000; // 10 minutes without an answer: set aside, text kept
// A request that never ends would hold this person's flush lock for ever.
let sendTimeoutMs = 30_000;
// The injected clock of the 10 minutes (tests move it; it is 0 otherwise).
let sendClockSkewMs = 0;
let retryTimer: ReturnType<typeof setTimeout> | null = null;
// Tests switch the timer off: the wait is still computed, stored and shown.
let autoRetry = true;
// Rows of an earlier sign-in become a question ONCE, when the page starts. A row
// that shows up later under another sign-in was written by another tab — its tab's.
let bootMirrored = false;
let queueChannel: BroadcastChannel | null = null;
// One flush after the other in this tab; the lock keeps the tabs apart.
let flushChain: Promise<void> = Promise.resolve();

function sendClock(): number {
    return serverNow() + sendClockSkewMs;
}

/** Test seams: the 10-minute clock and the request time-out are parameters. */
export function advanceSendClock(ms: number): void {
    sendClockSkewMs += ms;
}
/** How long one send may wait for its answer (the waiting list and a direct press alike). */
export function sendTimeout(): number {
    return sendTimeoutMs;
}
export function setSendTimeout(ms: number): void {
    sendTimeoutMs = ms;
}
export function setAutoRetry(on: boolean): void {
    autoRetry = on;
    if (!on && retryTimer !== null) {
        clearTimeout(retryTimer);
        retryTimer = null;
    }
}
export function setRetrySteps(steps: readonly number[], steadyMs: number): void {
    sendRetrySteps = steps;
    sendRetrySteadyMs = steadyMs;
}
/** The minutes after which a send the server never took is set aside (for the notice). */
export const SEND_GIVE_UP_MINUTES = SEND_GIVE_UP_MS / 60_000;

function tellOtherTabs(): void {
    try {
        queueChannel?.postMessage({ type: 'changed' });
    } catch {
        // a closed channel: the other tab reads the store on its next action
    }
}

function clearRetry(): void {
    if (retryTimer !== null) {
        clearTimeout(retryTimer);
        retryTimer = null;
    }
    store().sendRetry = null;
}

/** Come back when the waiting head may be tried again. One timer, the newest wait. */
function armRetry(delayMs: number): void {
    if (retryTimer !== null) {
        clearTimeout(retryTimer);
        retryTimer = null;
    }
    if (!autoRetry) {
        return;
    }
    retryTimer = setTimeout(
        () => {
            retryTimer = null;
            void flushQueue();
        },
        Math.max(0, delayMs),
    );
}

/**
 * FR-29: a send that cannot go out now WAITS, visibly. The caller gives the key:
 * it belongs to the exact text, so a text that was already tried directly keeps
 * its key in the queue, and the same text queued twice is one row.
 */
export async function queueSend(input: {
    id: string;
    conversationId: string;
    mode: 'reply' | 'note';
    body: string;
    then: string | null;
    ticketId: string | null;
    confirmReopen: boolean;
    previousKeys: string[];
    staleDraft: string | null;
    customer: string;
    macros?: InsertedMacro[];
    files?: { id: string; name: string }[];
}): Promise<QueuedSend | null> {
    if (options === null || options.userId === '') {
        return null;
    }
    // The order is a sequence, not a clock: later than everything this person already
    // keeps, whatever the clock of this tab says (it is re-set by every sync answer).
    const before = await readQueue(options.userId);
    if (before.unreadable) {
        return null; // nowhere to keep it: the text stays in the reply box
    }
    const last = before.sends.reduce((latest, row) => Math.max(latest, row.queuedAt), 0);
    const send: QueuedSend = {
        ...input,
        then: input.mode === 'reply' ? input.then : null,
        confirmReopen: input.mode === 'reply' && input.confirmReopen,
        ownerUserId: options.userId,
        sessionMark: options.sessionMark,
        queuedAt: Math.max(serverNow(), last + 1),
        state: 'waiting',
        reason: null,
        attempts: 0,
        firstFailedAt: null,
        notBefore: null,
    };
    await enqueueSend(send);
    await refreshQueueMirror();
    tellOtherTabs();
    return send;
}

/**
 * The mirror the chips and notices render from — refreshed after every change.
 * Only the signed-in person's rows are read. A row of theirs that was written
 * under an EARLIER sign-in does not go out by itself: it becomes a question.
 */
export async function refreshQueueMirror(): Promise<boolean> {
    if (options === null) {
        return false;
    }
    const connection = store();
    const mark = options.sessionMark;
    const { sends, lost, unreadable } = await readQueue(options.userId);
    if (unreadable) {
        return false; // the picture stays as it was; nothing is sent from a store nobody can read
    }
    if (!bootMirrored) {
        bootMirrored = true;
        // What was waiting when this page started and is not of THIS sign-in (or the
        // page was told no sign-in at all): never sent by itself — the agent is asked.
        for (const send of sends) {
            if (send.state === 'waiting' && (mark === '' || send.sessionMark !== mark)) {
                send.state = 'needs_decision';
                send.reason = 'earlier_session';
                send.attempts = 0;
                send.firstFailedAt = null;
                send.notBefore = null;
                await updateSend(send);
            }
        }
    }
    // This page sends only what was queued under its own sign-in.
    connection.queued = sends.filter(
        (send) => send.state === 'waiting' && send.sessionMark === mark,
    );
    connection.kept = sends.filter((send) => send.state !== 'waiting');
    if (lost > 0) {
        connection.lostFromStore += lost;
    }
    return true;
}

type Outcome = 'sent' | 'kept' | 'stop';

/**
 * "This tab already reloaded once because of this send." Kept per TAB (session
 * storage), never in the shared row: every tab of the earlier person must become
 * the page of who is signed in now, each by its own reload.
 */
function mismatchSeenHere(id: string): boolean {
    const key = 'inbox-mismatch:' + id;
    try {
        if (sessionStorage.getItem(key) !== null) {
            return true;
        }
        sessionStorage.setItem(key, '1');
        return false;
    } catch {
        return false; // no session storage: reload again rather than mark a text refused
    }
}

function retryAfterMs(response: Response): number {
    const header = response.headers.get('Retry-After');
    if (header === null || header.trim() === '') {
        return 0;
    }
    const seconds = Number(header);
    if (Number.isFinite(seconds)) {
        return Math.max(0, seconds * 1000);
    }
    const date = Date.parse(header);
    return Number.isNaN(date) ? 0 : Math.max(0, date - serverNow());
}

/** A temporary answer: keep the send; wait and stop the queue, or set it aside after 10 minutes. */
async function temporary(send: QueuedSend, waitAtLeastMs: number): Promise<Outcome> {
    const connection = store();
    send.attempts += 1;
    send.firstFailedAt ??= sendClock();
    if (sendClock() - send.firstFailedAt >= SEND_GIVE_UP_MS) {
        send.state = 'set_aside';
        send.reason = 'server_unavailable';
        send.notBefore = null;
        clearRetry();
        return (await updateSend(send)) ? 'kept' : 'stop';
    }
    // Never past the ten minutes: a server that asks for an hour still gets its last
    // try then, and the sends behind this one go on.
    const delay = Math.min(
        Math.max(sendRetrySteps[send.attempts - 1] ?? sendRetrySteadyMs, waitAtLeastMs),
        Math.max(0, send.firstFailedAt + SEND_GIVE_UP_MS - sendClock()),
    );
    // In the row: a second tab and a reload keep the wait too (and Retry-After with it).
    send.notBefore = sendClock() + delay;
    if (!(await updateSend(send))) {
        return 'stop'; // deleted meanwhile (sign-out, the agent's decision): it stays deleted
    }
    connection.sendRetry = { attempts: send.attempts, delayMs: delay };
    armRetry(delay);
    if (send.attempts === 1) {
        options?.announce('server_waiting');
    }
    return 'stop';
}

async function keep(
    send: QueuedSend,
    state: 'refused' | 'needs_decision',
    reason: string,
    said: string | null = null,
): Promise<Outcome> {
    send.state = state;
    send.reason = reason;
    send.said = said;
    send.attempts = 0;
    send.firstFailedAt = null;
    send.notBefore = null;
    clearRetry();
    return (await updateSend(send)) ? 'kept' : 'stop';
}

/** One waiting send, one request, one outcome (the table at the top of this file). */
async function attempt(send: QueuedSend, counters: { sent: number }): Promise<Outcome> {
    if (options === null) {
        return 'stop';
    }
    const connection = store();
    const controller = new AbortController();
    let timedOut = false;
    const timeout = setTimeout(() => {
        timedOut = true;
        controller.abort();
    }, sendTimeoutMs);
    let response: Response;
    try {
        response = await fetch('/inbox/thread/' + send.conversationId + '/' + send.mode, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': options.xsrf(),
            },
            body: JSON.stringify({
                body: send.body,
                ...(send.files?.length ? { files: send.files.map((file) => file.id) } : {}),
                idempotency_key: send.id,
                queued_by: send.ownerUserId,
                // Doc 04 FR-20: the server clears this draft or the sent text's, no other.
                stale_draft: send.staleDraft ?? null,
                ...supersedesField(send.previousKeys),
                ...(send.mode === 'reply' && send.then ? { then: send.then } : {}),
                ...(send.mode === 'reply' && send.ticketId ? { ticket_id: send.ticketId } : {}),
                ...(send.mode === 'reply' && send.confirmReopen ? { confirm_reopen: true } : {}),
                ...(send.mode === 'reply' && send.macros?.length
                    ? { macros: send.macros.map((macro) => macro.id) }
                    : {}),
            }),
            signal: controller.signal,
        });
    } catch {
        clearTimeout(timeout);
        if (timedOut) {
            return temporary(send, 0);
        }
        // Network died mid-flush: stop HERE. Nothing later was attempted, so
        // order holds for the next reconnect — and the send keeps its key.
        signalDrop('flush-network-loss');
        return 'stop';
    }

    const sentToLogin = response.redirected && new URL(response.url).pathname === '/login';
    if (sentToLogin || response.status === 401 || response.status === 419) {
        clearTimeout(timeout);
        sessionLost(); // the send stays; its writer is asked at their next sign-in
        return 'stop';
    }

    // The time limit covers the reading of the answer too: a body that never ends
    // must not hold the flush lock either.
    const answer = (await response.json().catch(() => null)) as {
        message_id?: unknown;
        code?: unknown;
        title?: unknown;
        transition?: { ok: boolean; to: string; detail?: string } | null;
        superseded?: { arrived?: boolean; waiting?: boolean } | null;
        macro_actions?: MacroOutcome[];
    } | null;
    clearTimeout(timeout);
    if (timedOut) {
        return temporary(send, 0);
    }
    const code = typeof answer?.code === 'string' ? answer.code : null;
    // The server's own words for a refusal (its title, in the agent's language).
    const said = typeof answer?.title === 'string' && answer.title !== code ? answer.title : null;

    if (response.status === 201 && typeof answer?.message_id === 'string') {
        // FR-21: the reply is SENT but its "& Resolve" / "& Pending" did not happen —
        // the composer shows the same strip and retry as for a send that never waited.
        if (answer.transition && !answer.transition.ok) {
            connection.refuseTransition(send.conversationId, {
                to: answer.transition.to,
                detail: answer.transition.detail ?? '',
                ticketId: send.ticketId ?? null,
            });
        }
        connection.macrosDone(send.conversationId, answer.macro_actions);
        if (answer.superseded?.arrived === true) {
            connection.previousSent[send.conversationId] = send.mode;
        } else if (answer.superseded?.waiting === true) {
            connection.previousSent[send.conversationId] = 'waiting';
        }
        // The server has this text now: a reply box that shows exactly it lets go of it.
        if (send.body.trim() !== '') {
            connection.sentAway[send.conversationId] = {
                mode: send.mode,
                text: send.body,
                exact: true,
            };
        }
        await removeSend(send.id);
        clearRetry();
        counters.sent += 1;
        connection.flushedCount += 1;
        options.onFlushed(send.conversationId);
        return 'sent';
    }
    if (code === 'queued_send_owner_mismatch') {
        if (!mismatchSeenHere(send.id)) {
            // The cookie is another person's now. Never sent here; the page becomes theirs.
            sessionLost();
            return 'stop';
        }
        return keep(send, 'refused', code, said); // still said after THIS tab's reload: do not loop
    }
    if (response.status === 409 && code === 'reopen_confirmation_required') {
        return keep(send, 'needs_decision', 'ticket_resolved');
    }
    if (response.status === 429 || response.status >= 500) {
        return temporary(send, retryAfterMs(response));
    }
    if (response.status >= 400) {
        return keep(send, 'refused', code ?? 'send_failed', said);
    }
    return temporary(send, 0); // a 2xx or 3xx that is not a clear "sent"
}

async function runFlush(force: boolean): Promise<void> {
    const connection = store();
    const counters = { sent: 0 };
    let trouble = 0;
    let tried = false;
    connection.flushing = true;
    try {
        while (options !== null && connection.state === 'online') {
            // Read again every time: nothing is ever sent from an old picture of the store.
            if (!(await refreshQueueMirror())) {
                break;
            }
            const head = connection.queued[0];
            if (head === undefined) {
                break;
            }
            if (!force && head.notBefore !== null && sendClock() < head.notBefore) {
                armRetry(head.notBefore - sendClock()); // the server asked for time
                break;
            }
            tried = true;
            const outcome = await attempt({ ...head }, counters);
            if (outcome === 'stop') {
                break;
            }
            if (outcome === 'kept') {
                trouble += 1; // out of the way: the sends behind it go on (BR-01)
            }
        }
    } finally {
        connection.flushing = false;
        await refreshQueueMirror();
        if (tried) {
            tellOtherTabs(); // only when something happened: two tabs never ping each other for ever
        }
        if (trouble > 0) {
            options?.announce('flush_attention');
        } else if (counters.sent > 0 && connection.queued.length === 0) {
            options?.announce('flushed');
        }
    }
}

async function flushOnce(force: boolean): Promise<void> {
    const connection = store();
    if (options === null || connection.state !== 'online') {
        return;
    }
    const locks = typeof navigator === 'undefined' ? undefined : navigator.locks;
    if (!locks) {
        await runFlush(force); // no lock in this browser: the server's own lock still makes one row
        return;
    }
    connection.lockWait = true;
    try {
        // A waiting request, not "if available": the tab that comes second reads the
        // store again when its turn comes and sends only what is still waiting.
        await locks.request(`inbox-flush:${options.tenantId}:${options.userId}`, async () => {
            connection.lockWait = false;
            await runFlush(force);
        });
    } finally {
        connection.lockWait = false;
    }
}

/**
 * The in-order flush (AC-07's heart). Sequential by construction — one send
 * must be settled before the next is attempted. `force` ignores the wait after
 * a temporary error (the test seam; the page itself always honours the wait).
 */
export function flushQueue(opts: { force?: boolean } = {}): Promise<void> {
    const run = flushChain.then(() => flushOnce(opts.force === true));
    flushChain = run.catch(() => undefined);
    return run;
}

// ── The agent's decisions about a kept text ─────────────────────────────────

async function changed(): Promise<void> {
    await refreshQueueMirror();
    tellOtherTabs();
}

/**
 * "Send it": the kept send goes back into the waiting list at its old place.
 * For a ticket that was resolved meanwhile this IS Doc 06 EC-08's "reopen and
 * send". ONLY the text the agent was shown: another held reply of the same
 * conversation is its own question.
 */
export async function releaseHeld(send: QueuedSend): Promise<void> {
    if (options === null) {
        return;
    }
    try {
        sessionStorage.removeItem('inbox-mismatch:' + send.id); // a new decision, a new start
    } catch {
        // nothing was stored
    }
    await updateSend({
        ...send,
        state: 'waiting',
        reason: null,
        sessionMark: options.sessionMark,
        confirmReopen:
            send.confirmReopen || (send.reason === 'ticket_resolved' && send.mode === 'reply'),
        attempts: 0,
        firstFailedAt: null,
        notBefore: null,
    });
    await changed();
    void flushQueue();
}

/** The agent's own decision to delete a kept text, or its move back into the reply box. */
export async function removeKept(id: string): Promise<void> {
    await removeSend(id);
    await changed();
}

/**
 * FS-05: hard store recovery. Preserves NOTHING from the dead database (that
 * is the point) and reports what could not be carried — the composer text is
 * not this store's to lose, and the caller re-persists it after the reset.
 */
export async function recoverStore(): Promise<void> {
    await refreshQueueMirror();
    store().storeRebuilt = true;
}

/**
 * Sign-out hygiene (Doc 07 SEC-03): every text this device keeps for the person
 * who signs out is deleted — waiting, set aside, refused or held, all of them —
 * and an answer that arrives late cannot bring one back (updateSend writes only
 * a row that still exists). PROVIDED for the sign-out control, which is built
 * elsewhere: it calls signOutWarning() first, shows the sentence, then calls this,
 * then signs out. It works on ANY page — the inbox need not be open — and the
 * caller always names the person: without one it throws, it never does nothing.
 * Another person's hidden rows are not this person's to delete.
 */
export async function clearOfflineStore(ownerUserId: string): Promise<void> {
    if (typeof ownerUserId !== 'string' || ownerUserId === '') {
        throw new Error('clearOfflineStore: no person named — nothing was deleted');
    }
    await removeAllFor(ownerUserId);
    if (options === null) {
        clearStoredSeries(); // a page without the inbox: the stored keys go too
        return;
    }
    if (ownerUserId === options.userId) {
        const connection = store();
        clearRetry();
        clearSeries();
        connection.previousSent = {};
        connection.restoreRequest = null;
        dropAllTexts();
        await changed();
    }
}

/**
 * What the sign-out control must show before it signs out: how many kept texts
 * would be deleted, and the sentence (`t` holds the two translated sentences —
 * `offline.signout_warning` and `offline.signout_warning_one` of the inbox
 * catalogue). `null` when nothing is kept — then there is nothing to warn about.
 * Works on any page; throws when no person is named.
 */
export async function signOutWarning(
    ownerUserId: string,
    t: { signout_warning: string; signout_warning_one: string },
): Promise<{ count: number; text: string } | null> {
    if (typeof ownerUserId !== 'string' || ownerUserId === '') {
        throw new Error('signOutWarning: no person named — nothing was counted');
    }
    const count = await countFor(ownerUserId);
    if (count === 0) {
        return null;
    }
    const sentence = count === 1 ? t.signout_warning_one : t.signout_warning;
    return { count, text: sentence.replace(':count', String(count)) };
}
