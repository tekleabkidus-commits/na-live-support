// FR-29's waiting sends + FS-05's guarded store.
//
// SEC-03 posture, stated: no ticket or message CONTENT lands in localStorage.
// A waiting send is the named exception at its send moment: the agent's own
// unsent text, plus the routing minimums (conversation id, mode, the FR-21
// `then` intent), the idempotency key that makes a repeated send exactly-once,
// and WHO wrote it under WHICH sign-in. It lives in IndexedDB, which every tab
// of the browser shares — so each row is bound to its writer:
//
//   - another person who signs in on the same browser never sees, counts or
//     sends it (readQueue() returns only the asked person's rows);
//   - the writer's own rows from an EARLIER sign-in are not sent by themselves
//     (the machine asks first — see offline.ts);
//   - clearOfflineStore() (offline.ts) deletes every kept text of the person who
//     signs out. It is PROVIDED here and proven; the sign-out control that must
//     call it (after signOutWarning()) is built elsewhere.
//
// The owner is a USER id. No tenant id is stored in a row or sent from it.
//
// FS-05: the store is VERSIONED. A corrupt record does not take the session
// down — it is counted, deleted and reported ("2 queued replies could not be
// recovered"), never silently dropped and never sent. A store that cannot be
// opened or read at all is LEFT ALONE (other people's rows live in it): nothing
// is sent from it until it can be read again. Rows written before the rows had
// an owner live in the OLD database; they belong to nobody we can name, so they
// are counted, deleted and reported the same way (sweepLegacyQueue) — a
// provisional choice, reported to the owner.
// The new rows live under a NEW database name: an inbox tab that still runs the
// old page (FR-30's skew) keeps opening the old name and cannot harm them.

import type { InsertedMacro } from './macros';

export type SendState = 'waiting' | 'set_aside' | 'refused' | 'needs_decision';

export type QueuedSend = {
    id: string; // the idempotency key. It belongs to ONE exact text in ONE mode.
    ownerUserId: string; // the signed-in person who wrote it
    sessionMark: string; // the sign-in during which it was written or last confirmed
    conversationId: string;
    mode: 'reply' | 'note';
    body: string;
    then: string | null; // FR-21 split-button intent (reply only)
    ticketId?: string | null; // the ticket the page showed (ADR 0045); not there in older rows
    confirmReopen: boolean; // the agent answered "reopen and send" (reply only)
    // The keys of the texts this one replaced and that were never clearly answered
    // (the newest last) — the server says whether one of them arrived.
    previousKeys: string[];
    queuedAt: number; // the order, never changed: later than every row of this person before it
    state: SendState;
    // set_aside: 'server_unavailable' · needs_decision: 'ticket_resolved' | 'earlier_session'
    // refused: the stable code of the server's answer
    reason: string | null;
    attempts: number; // temporary failures of the current streak
    firstFailedAt: number | null; // ms of the first temporary failure of the streak
    notBefore: number | null; // ms before which it is not tried again — every tab and a reload keep the wait
    // The draft the page had saved for this text when it was queued, when that was an
    // earlier state of it (null: none). The server clears that draft or the sent text's,
    // and no other (Doc 04 FR-20): what the agent writes afterwards keeps its draft.
    staleDraft?: string | null;
    customer?: string; // the customer's name as the agent saw it — for a notice about this send
    said?: string | null; // refused: the server's own words (its translated title)
    macros?: InsertedMacro[]; // the macros in this reply that do more than write (Doc 12 FR-14)
    // The files of the reply (ADR 0083). They are on the server already: only their ids wait here.
    files?: { id: string; name: string }[];
};

/** A kept text as the agent is shown it, with the names of its files. */
export function keptWords(send: QueuedSend): string {
    const names = (send.files ?? []).map((file) => '📎 ' + file.name);
    return [...(send.body === '' ? [] : [send.body]), ...names].join('\n');
}

const DB_NAME = 'inbox-send-queue-2';
const LEGACY_DB_NAME = 'inbox-send-queue';
const STORE = 'sends';
// FS-05's tripwire: bump on any record-shape change.
// 3: `files`. A page of the build before cannot open it then, and so never sends a reply without its files.
export const SEND_QUEUE_SCHEMA_VERSION = 3;

const STATES: readonly string[] = ['waiting', 'set_aside', 'refused', 'needs_decision'];

function openDb(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, SEND_QUEUE_SCHEMA_VERSION);
        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains(STORE)) {
                db.createObjectStore(STORE, { keyPath: 'id' });
            }
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('indexeddb open failed'));
        request.onblocked = () => reject(new Error('indexeddb blocked'));
    });
}

function isQueuedSend(row: unknown): row is QueuedSend {
    if (typeof row !== 'object' || row === null) return false;
    const r = row as Record<string, unknown>;
    return (
        typeof r.id === 'string' &&
        typeof r.ownerUserId === 'string' &&
        r.ownerUserId !== '' &&
        typeof r.sessionMark === 'string' &&
        typeof r.conversationId === 'string' &&
        (r.mode === 'reply' || r.mode === 'note') &&
        typeof r.body === 'string' &&
        (r.then === null || typeof r.then === 'string') &&
        (r.ticketId === undefined || r.ticketId === null || typeof r.ticketId === 'string') &&
        typeof r.confirmReopen === 'boolean' &&
        Array.isArray(r.previousKeys) &&
        r.previousKeys.every((key) => typeof key === 'string') &&
        typeof r.queuedAt === 'number' &&
        typeof r.state === 'string' &&
        STATES.includes(r.state) &&
        (r.reason === null || typeof r.reason === 'string') &&
        typeof r.attempts === 'number' &&
        (r.firstFailedAt === null || typeof r.firstFailedAt === 'number') &&
        (r.notBefore === null || typeof r.notBefore === 'number') &&
        (r.staleDraft === undefined || r.staleDraft === null || typeof r.staleDraft === 'string') &&
        (r.customer === undefined || typeof r.customer === 'string') &&
        (r.said === undefined || r.said === null || typeof r.said === 'string') &&
        (r.macros === undefined || Array.isArray(r.macros)) &&
        (r.files === undefined ||
            (Array.isArray(r.files) &&
                r.files.every(
                    (file) => typeof file?.id === 'string' && typeof file?.name === 'string',
                )))
    );
}

function done(tx: IDBTransaction): Promise<void> {
    return new Promise<void>((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error ?? new Error('indexeddb write failed'));
        tx.onabort = () => reject(tx.error ?? new Error('indexeddb write aborted'));
    });
}

/** A row as the database can store it: plain values, no live view of the page's state. */
const plain = (send: QueuedSend): QueuedSend => ({
    ...send,
    previousKeys: [...send.previousKeys],
    ...(send.macros === undefined
        ? {}
        : {
              macros: send.macros.map(({ id, actions }) => ({
                  id,
                  actions: actions.map((action) => ({ ...action })),
              })),
          }),
    ...(send.files === undefined ? {} : { files: send.files.map((file) => ({ ...file })) }),
});

/** Writes a row. The same id overwrites: one key is one row, however often it is queued. */
export async function enqueueSend(send: QueuedSend): Promise<void> {
    const db = await openDb();
    try {
        const tx = db.transaction(STORE, 'readwrite');
        tx.objectStore(STORE).put(plain(send));
        await done(tx);
    } finally {
        db.close();
    }
}

/**
 * A changed row (state, attempts, …) — written ONLY if the row is still there.
 * A row that was deleted meanwhile (sign-out, the agent's own decision, another
 * tab that sent it) is never brought back by an answer that arrives late.
 * Answers whether the row was written.
 */
export async function updateSend(send: QueuedSend): Promise<boolean> {
    const db = await openDb();
    try {
        const tx = db.transaction(STORE, 'readwrite');
        const store = tx.objectStore(STORE);
        let written = false;
        const lookup = store.get(send.id);
        lookup.onsuccess = () => {
            if (lookup.result !== undefined) {
                store.put(plain(send));
                written = true;
            }
        };
        await done(tx);
        return written;
    } finally {
        db.close();
    }
}

/** The wire form of "the texts this one replaced": one key, or a short list. */
export function supersedesField(keys: readonly string[]): { supersedes?: string | string[] } {
    if (keys.length === 0) {
        return {};
    }
    return { supersedes: keys.length === 1 ? keys[0] : keys.slice(-8) };
}

export async function removeSend(id: string): Promise<void> {
    const db = await openDb();
    try {
        const tx = db.transaction(STORE, 'readwrite');
        tx.objectStore(STORE).delete(id);
        await done(tx);
    } finally {
        db.close();
    }
}

async function allRows(db: IDBDatabase): Promise<unknown[] | null> {
    return new Promise<unknown[]>((resolve, reject) => {
        const tx = db.transaction(STORE, 'readonly');
        const request = tx.objectStore(STORE).getAll();
        request.onsuccess = () => resolve(request.result as unknown[]);
        request.onerror = () => reject(request.error ?? new Error('read failed'));
    }).catch(() => null);
}

/**
 * FS-05's honest read, for ONE person: every valid row of theirs, in every
 * state, oldest first (the in-order flush contract), plus the count of rows
 * that were present but unreadable. Unreadable rows are deleted one by one
 * after being counted — reported lost, never silently dropped, never sent.
 * Valid rows of OTHER people are left exactly as they are: not returned, not
 * counted, not deleted.
 */
export async function readQueue(
    ownerUserId: string,
): Promise<{ sends: QueuedSend[]; lost: number; unreadable: boolean }> {
    let db: IDBDatabase;
    try {
        db = await openDb();
    } catch {
        // Cannot be opened right now. NOTHING is deleted: every person's kept texts
        // live in this database. The caller keeps what it knew and sends nothing.
        return { sends: [], lost: 0, unreadable: true };
    }
    const rows = await allRows(db);
    if (rows === null) {
        db.close();
        return { sends: [], lost: 0, unreadable: true };
    }

    const sends: QueuedSend[] = [];
    const garbage: IDBValidKey[] = [];
    let lost = 0;
    for (const row of rows) {
        if (isQueuedSend(row)) {
            if (row.ownerUserId === ownerUserId) {
                sends.push(row);
            }
            continue;
        }
        lost += 1;
        const key = (row as { id?: unknown } | null)?.id;
        if (typeof key === 'string' || typeof key === 'number') {
            garbage.push(key);
        }
    }
    if (garbage.length > 0) {
        // Purge the garbage so it is counted exactly once — by key, never the
        // whole store: other people's rows live here too.
        const tx = db.transaction(STORE, 'readwrite');
        for (const key of garbage) {
            tx.objectStore(STORE).delete(key);
        }
        await done(tx).catch(() => undefined);
    }
    db.close();
    sends.sort((a, b) => a.queuedAt - b.queuedAt || a.id.localeCompare(b.id));
    return { sends, lost, unreadable: false };
}

/** How many texts of this person the device keeps, in any state (the sign-out warning). */
export async function countFor(ownerUserId: string): Promise<number> {
    return (await readQueue(ownerUserId)).sends.length;
}

/** Deletes every row of this person, in every state. Other people's rows stay. */
export async function removeAllFor(ownerUserId: string): Promise<void> {
    const { sends } = await readQueue(ownerUserId);
    if (sends.length === 0) {
        return;
    }
    const db = await openDb();
    try {
        const tx = db.transaction(STORE, 'readwrite');
        for (const send of sends) {
            tx.objectStore(STORE).delete(send.id);
        }
        await done(tx);
    } finally {
        db.close();
    }
}

/** Test seam: every row of the device, whoever wrote it — ids, owner and state, never a text. */
export async function storedIds(): Promise<{ id: string; owner: string; state: string }[]> {
    let db: IDBDatabase;
    try {
        db = await openDb();
    } catch {
        return [];
    }
    const rows = (await allRows(db)) ?? [];
    db.close();
    return rows
        .filter(isQueuedSend)
        .map((row) => ({ id: row.id, owner: row.ownerUserId, state: row.state }));
}

function deleteDatabase(name: string): Promise<void> {
    return new Promise<void>((resolve) => {
        const request = indexedDB.deleteDatabase(name);
        request.onsuccess = () => resolve();
        request.onerror = () => resolve();
        request.onblocked = () => resolve();
    });
}

/**
 * Rows stored before a row had an owner: nobody can say whose they are, so they
 * are never sent. They are counted, deleted with their database, and the count
 * is reported to the agent. Returns the number of rows that were there.
 */
export async function sweepLegacyQueue(): Promise<number> {
    try {
        if (typeof indexedDB.databases === 'function') {
            const known = await indexedDB.databases();
            if (!known.some((entry) => entry.name === LEGACY_DB_NAME)) {
                return 0; // never create it just to look into it
            }
        }
        const db = await new Promise<IDBDatabase>((resolve, reject) => {
            const request = indexedDB.open(LEGACY_DB_NAME);
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error ?? new Error('legacy open failed'));
            request.onblocked = () => reject(new Error('legacy blocked'));
        });
        let count = 0;
        if (db.objectStoreNames.contains(STORE)) {
            count = await new Promise<number>((resolve) => {
                const request = db.transaction(STORE, 'readonly').objectStore(STORE).count();
                request.onsuccess = () => resolve(request.result);
                request.onerror = () => resolve(0);
            });
        }
        db.close();
        await deleteDatabase(LEGACY_DB_NAME);
        return count;
    } catch {
        await deleteDatabase(LEGACY_DB_NAME);
        return 0;
    }
}

/** A collision-safe idempotency key (T-03's outbound half, minted client-side). */
export function mintIdempotencyKey(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
        return crypto.randomUUID();
    }
    return 'q-' + Math.random().toString(36).slice(2) + '-' + Date.now().toString(36);
}
