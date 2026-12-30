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
//     → flush queued sends IN ORDER with their minted idempotency keys
//       (SS-03: zero dupes — the key, not optimism, is the guarantee)
//
// Sends that the server REFUSES (4xx) are removed from the queue and surfaced
// as visible failures (BR-01) — a refusal retried forever would hold the whole
// in-order queue hostage behind a send that can never land. A NETWORK failure
// mid-flush stops the flush where it stands; order is preserved for the next
// attempt because nothing after the stall was attempted.
//
// The live feed calls signalDrop()/catchUp() from its callbacks — the same seam
// the browser events and the test hook drive. The machine does not care who
// noticed the drop.
//
// When HTTP works but the WebSocket does not, the machine goes back to `online`:
// nobody may be kept from answering a customer because live updates are off. The
// amber pill stays (Workspace.vue) and poll() brings the news meanwhile.

import { anchorServerNow } from './serverClock';
import {
    destroyQueue,
    enqueueSend,
    mintIdempotencyKey,
    readQueue,
    removeSend,
    type QueuedSend,
} from './sendQueue';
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
    // A previous session may have died with sends still queued (B12-A01
    // AC-07's reload case): mirror them, then flush if we are online.
    void refreshQueueMirror().then(() => {
        if (store().state === 'online' && store().queued.length > 0) {
            void flushQueue();
        }
    });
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
            options.onSignedOut();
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

/** FR-29: an offline send is QUEUED, visibly, with its key minted at queue time. */
export async function queueSend(input: {
    conversationId: string;
    mode: 'reply' | 'note';
    body: string;
    then: string | null;
    queuedAt: number;
}): Promise<QueuedSend> {
    const send: QueuedSend = { id: mintIdempotencyKey(), ...input };
    await enqueueSend(send);
    await refreshQueueMirror();
    return send;
}

/** The mirror the chips render from — refreshed after every queue mutation. */
export async function refreshQueueMirror(): Promise<void> {
    const connection = store();
    const { sends, lost } = await readQueue();
    connection.queued = sends;
    if (lost !== 0) {
        connection.lostFromStore = lost;
    }
}

/**
 * The in-order flush (AC-07's heart). Sequential by construction — one send
 * must land (or be refused) before the next is attempted.
 */
export async function flushQueue(): Promise<void> {
    const connection = store();
    if (connection.flushing || options === null) {
        return;
    }
    connection.flushing = true;
    try {
        const { sends } = await readQueue();
        for (const send of sends) {
            if (connection.state !== 'online') {
                break;
            }
            let response: Response;
            try {
                response = await fetch('/inbox/thread/' + send.conversationId + '/' + send.mode, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': options.xsrf(),
                    },
                    body: JSON.stringify(
                        send.mode === 'reply'
                            ? {
                                  body: send.body,
                                  idempotency_key: send.id,
                                  ...(send.then ? { then: send.then } : {}),
                              }
                            : { body: send.body },
                    ),
                });
            } catch {
                // Network died mid-flush: stop HERE. Nothing later was
                // attempted, so order holds for the next reconnect.
                signalDrop('flush-network-loss');
                break;
            }
            if (response.ok || response.status === 201) {
                // FR-21: the reply is SENT but its "& Resolve" / "& Pending" was refused —
                // the composer shows the same strip and retry as for a send that never waited.
                const { transition } = (await response.json().catch(() => ({}))) as {
                    transition?: { ok: boolean; to: string; detail?: string } | null;
                };
                if (transition && !transition.ok) {
                    connection.refusedTransitions[send.conversationId] = {
                        to: transition.to,
                        detail: transition.detail ?? '',
                    };
                }
                await removeSend(send.id);
                connection.flushedCount += 1;
                options.onFlushed(send.conversationId);
                continue;
            }
            // A refusal (4xx/5xx): visible failure, out of the queue — it
            // would otherwise hold every later send hostage (BR-01: rolled
            // back VISIBLY, never silently).
            let reason = 'send_failed';
            try {
                const problem = (await response.json()) as { code?: string };
                if (typeof problem.code === 'string') {
                    reason = problem.code;
                }
            } catch {
                // keep the generic reason
            }
            await removeSend(send.id);
            connection.flushFailures.push({
                id: send.id,
                conversationId: send.conversationId,
                body: send.body,
                reason,
            });
        }
    } finally {
        connection.flushing = false;
        await refreshQueueMirror();
        if (store().queued.length === 0 && store().flushedCount > 0) {
            options.announce('flushed');
        }
    }
}

/**
 * FS-05: hard store recovery. Preserves NOTHING from the dead database (that
 * is the point) and reports what could not be carried — the composer text is
 * not this store's to lose, and the caller re-persists it after the reset.
 */
export async function recoverStore(): Promise<void> {
    const connection = store();
    const { sends, lost } = await readQueue();
    if (lost !== 0) {
        connection.lostFromStore = lost;
    }
    connection.queued = sends;
    connection.storeRebuilt = true;
}

/** Logout hygiene (SEC-03): the queue dies with the session. */
export async function clearOfflineStore(): Promise<void> {
    await destroyQueue();
}
