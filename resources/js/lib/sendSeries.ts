// T-03's outbound half, minted client-side: the idempotency key belongs to the TEXT.
//
// One key for one exact text in one mode of one conversation. The same text sent
// again — after a lost answer, through the reopen question, after a reload, or
// from the waiting list — carries the SAME key, and the server answers with the
// message it already has. A CHANGED text is a new message under a new key; it
// names EVERY key it replaces that never got a clear answer, so the agent can be
// told when an earlier text had already been sent. Reply and note keep their own
// series: a note written in between forgets nothing about the reply.
//
// Kept in the connection store (it survives a thread switch and FS-05's remount)
// and in sessionStorage (it survives a reload of this tab). What is stored is the
// key and a MARK of the text — its length and a checksum — never the text itself
// (SEC-03). Two different texts with one mark would share a key; the server
// compares the exact text and refuses, so nothing wrong can be sent.

import { mintIdempotencyKey } from './sendQueue';
import { useInboxConnection } from '../stores/inbox/connection';

export type SendSeries = {
    key: string;
    mark: string; // textMark() of the exact text this key belongs to
    mode: 'reply' | 'note';
    // The keys of the texts this one replaced that were tried and never clearly
    // answered — the newest last.
    previousKeys: string[];
    attempted: boolean; // a send with this key was started and never clearly answered
};

const slot = (conversationId: string, mode: 'reply' | 'note'): string =>
    conversationId + '|' + mode;

const STORAGE = 'inbox-send-series';

export function textMark(text: string): string {
    let hash = 0x811c9dc5;
    for (let i = 0; i < text.length; i++) {
        hash ^= text.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193);
    }
    return text.length + ':' + (hash >>> 0).toString(16);
}

function isSeries(value: unknown): value is SendSeries {
    if (typeof value !== 'object' || value === null) return false;
    const v = value as Record<string, unknown>;
    return (
        typeof v.key === 'string' &&
        typeof v.mark === 'string' &&
        (v.mode === 'reply' || v.mode === 'note') &&
        Array.isArray(v.previousKeys) &&
        v.previousKeys.every((key) => typeof key === 'string') &&
        typeof v.attempted === 'boolean'
    );
}

function persist(owner: string): void {
    try {
        sessionStorage.setItem(
            STORAGE,
            JSON.stringify({ owner, series: useInboxConnection().sendSeries }),
        );
    } catch {
        // no session storage: the keys live for this page only
    }
}

/** At page start: the keys this tab was sending under, if they are this person's. */
export function hydrateSeries(owner: string): void {
    const connection = useInboxConnection();
    try {
        const stored = JSON.parse(sessionStorage.getItem(STORAGE) ?? 'null') as {
            owner?: unknown;
            series?: unknown;
        } | null;
        if (stored === null || stored.owner !== owner || typeof stored.series !== 'object') {
            sessionStorage.removeItem(STORAGE);
            return;
        }
        for (const [key, series] of Object.entries(stored.series ?? {})) {
            if (isSeries(series) && connection.sendSeries[key] === undefined) {
                connection.sendSeries[key] = series;
            }
        }
    } catch {
        sessionStorage.removeItem(STORAGE); // unreadable: start clean, never guess a key
    }
}

/** The key this exact text goes out under. */
export function seriesFor(
    owner: string,
    conversationId: string,
    text: string,
    mode: 'reply' | 'note',
): SendSeries {
    const connection = useInboxConnection();
    const mark = textMark(text);
    const key = slot(conversationId, mode);
    const known = connection.sendSeries[key];
    if (known !== undefined && known.mark === mark) {
        return known;
    }
    const before =
        known === undefined
            ? []
            : known.attempted
              ? [...known.previousKeys, known.key]
              : known.previousKeys;
    connection.sendSeries[key] = {
        key: mintIdempotencyKey(),
        mark,
        mode,
        previousKeys: before.slice(-8),
        attempted: false,
    };
    persist(owner);
    return connection.sendSeries[key] as SendSeries;
}

/** A send with this key has started; until a clear answer, the same text is the same send. */
export function markAttempted(owner: string, conversationId: string, mode: 'reply' | 'note'): void {
    const series = useInboxConnection().sendSeries[slot(conversationId, mode)];
    if (series !== undefined) {
        series.attempted = true;
        persist(owner);
    }
}

/** A kept text came back into the reply box: it brings its key, or names it as replaced. */
export function adoptSeries(owner: string, conversationId: string, series: SendSeries): void {
    useInboxConnection().sendSeries[slot(conversationId, series.mode)] = series;
    persist(owner);
}

/** Sent, or handed to the waiting list: the text is no longer the reply box's. */
export function dropSeries(owner: string, conversationId: string, mode: 'reply' | 'note'): void {
    delete useInboxConnection().sendSeries[slot(conversationId, mode)];
    persist(owner);
}

/** Sign-out from a page without the inbox: the stored keys go; there is no page state. */
export function clearStoredSeries(): void {
    try {
        sessionStorage.removeItem(STORAGE);
    } catch {
        // nothing was stored
    }
}

/** Sign-out: no key of this person stays behind. */
export function clearSeries(): void {
    useInboxConnection().sendSeries = {};
    try {
        sessionStorage.removeItem(STORAGE);
    } catch {
        // nothing was stored
    }
}
