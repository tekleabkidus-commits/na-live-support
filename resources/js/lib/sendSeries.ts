// T-03's outbound half, minted client-side: the idempotency key belongs to the TEXT.
//
// One key for one exact text in one mode of one conversation (exact as the server
// stores it: blanks at its ends do not make another text). The same text sent
// again — after a lost answer, through the reopen question, after a reload, or
// from the waiting list — carries the SAME key, and the server answers with the
// message it already has. A CHANGED text is a new message under a new key; it
// names EVERY key it replaces that never got a clear answer, so the agent can be
// told when an earlier text had already been sent. Reply and note keep their own
// series: a note written in between forgets nothing about the reply.
//
// A text that the agent BEGINS in an empty box is a new text, also with the words of
// an earlier one: the key the box knew ends there (endSeries). A text that comes back
// by itself — the saved draft, a kept text, the waiting list — keeps its key.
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
    // The agent has begun a new text in the emptied box since: this key is no longer the
    // box's. It is kept only for the earlier text itself, should that come back by itself
    // from the draft the server still holds (endSeries, reviveSeries, settleEnded).
    ended?: boolean;
    /** A try got no clear answer: the server may have the text. */
    unanswered?: boolean;
    /** The files of that send, by id: the same text with other files is another send. */
    files?: string[];
};

const slot = (conversationId: string, mode: 'reply' | 'note'): string =>
    conversationId + '|' + mode;

const STORAGE = 'inbox-send-series';

// The characters the server takes off both ends of every text it is given (the
// framework's trim): a text with and without them is ONE text to the server, so it is
// one send here. Exactly the server's list, as code-point ranges — never more: a text
// the server keeps apart must keep its own key. tests/Unit/Inbox/ServerTrimListTest.php
// reads this list and fails when the framework's differs.
// prettier-ignore
export const SERVER_TRIMS: [number, number][] = [
    [0x0000, 0x0000], [0x0009, 0x000d], [0x0020, 0x0020], [0x0085, 0x0085], [0x00a0, 0x00a0],
    [0x00ad, 0x00ad], [0x034f, 0x034f], [0x061c, 0x061c], [0x115f, 0x1160], [0x1680, 0x1680],
    [0x17b4, 0x17b5], [0x180e, 0x180e], [0x2000, 0x200f], [0x2028, 0x2029], [0x202f, 0x202f],
    [0x205f, 0x205f], [0x2060, 0x2065], [0x206a, 0x206f], [0x2800, 0x2800], [0x3000, 0x3000],
    [0x3164, 0x3164], [0xfeff, 0xfeff], [0xffa0, 0xffa0], [0x1d159, 0x1d159],
    [0x1d173, 0x1d17a], [0xe0020, 0xe0020],
];
const trims = (point: number): boolean =>
    SERVER_TRIMS.some(([from, to]) => point >= from && point <= to);

/** The text as the server stores it: without the characters it takes off both ends. */
export function serverForm(text: string): string {
    let start = 0;
    while (start < text.length) {
        const point = text.codePointAt(start) as number;
        if (!trims(point)) break;
        start += point > 0xffff ? 2 : 1;
    }
    let end = text.length;
    while (end > start) {
        // The second half of a pair: the character begins one unit earlier.
        const unit = text.charCodeAt(end - 1);
        const before = end - 2 >= start ? text.charCodeAt(end - 2) : 0;
        const paired = unit >= 0xdc00 && unit <= 0xdfff && before >= 0xd800 && before <= 0xdbff;
        const at = paired ? end - 2 : end - 1;
        if (!trims(text.codePointAt(at) as number)) break;
        end = at;
    }
    return text.slice(start, end);
}

/** The mark of a text — of the text as the server stores it. */
export function textMark(given: string): string {
    const text = serverForm(given);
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
        typeof v.attempted === 'boolean' &&
        (v.ended === undefined || typeof v.ended === 'boolean') &&
        (v.unanswered === undefined || typeof v.unanswered === 'boolean') &&
        (v.files === undefined ||
            (Array.isArray(v.files) && v.files.every((id) => typeof id === 'string')))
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

const sameFiles = (one: string[] = [], other: string[] = []): boolean =>
    one.length === other.length && one.every((id, index) => id === other[index]);

/** The key this exact text goes out under — with these files, in this order. */
export function seriesFor(
    owner: string,
    conversationId: string,
    text: string,
    mode: 'reply' | 'note',
    files: string[] = [],
): SendSeries {
    const connection = useInboxConnection();
    const mark = textMark(text);
    const key = slot(conversationId, mode);
    const known = connection.sendSeries[key];
    if (
        known !== undefined &&
        known.mark === mark &&
        known.ended !== true &&
        sameFiles(known.files, files)
    ) {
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
        ...(files.length === 0 ? {} : { files }),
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

/**
 * A try under this key got no clear answer: the server may have the text, whatever a later
 * try is told. Kept with the key — a send of the other kind or a reload does not change it.
 */
export function markUnanswered(owner: string, conversationId: string, key: string): void {
    const series = useInboxConnection().sendSeries;
    for (const mode of ['reply', 'note'] as const) {
        const known = series[slot(conversationId, mode)];
        if (known?.key === key) {
            known.unanswered = true;
            persist(owner);
        }
    }
}

/**
 * The key this reply text was tried under without a clear answer, if it still is that send:
 * the reply may have arrived. A draft save names it, and the server stores no draft of a
 * reply it has (Doc 04 FR-20).
 */
export function unansweredReplyKey(conversationId: string, text: string): string | null {
    const known = useInboxConnection().sendSeries[slot(conversationId, 'reply')];
    return known !== undefined &&
        known.attempted &&
        known.ended !== true &&
        known.mark === textMark(text)
        ? known.key
        : null;
}

/** A kept text came back into the reply box: it brings its key, or names it as replaced. */
export function adoptSeries(owner: string, conversationId: string, series: SendSeries): void {
    useInboxConnection().sendSeries[slot(conversationId, series.mode)] = series;
    persist(owner);
}

/**
 * A text BEGINS in an empty box, by the agent's own hand: it is a new text, whatever the
 * words. The key the box knew is ENDED: the next send gets its own key and names the ended
 * one as replaced, so the server can say whether that earlier send arrived. (A text that
 * comes back by itself — the saved draft, a kept text, the waiting list — is not a
 * beginning: this is not called.)
 *
 * The ended key is not forgotten yet. The earlier text may still be the draft the server
 * holds, and come back from there: see reviveSeries and settleEnded.
 */
export function endSeries(owner: string, conversationId: string): void {
    const connection = useInboxConnection();
    let ended = false;
    for (const mode of ['reply', 'note'] as const) {
        const known = connection.sendSeries[slot(conversationId, mode)];
        if (known === undefined || !known.attempted || known.ended === true) continue;
        known.ended = true;
        ended = true;
    }
    if (ended) persist(owner);
}

/** The reply key of this conversation is ended, and its text may still be the saved draft. */
export function replyKeyEnded(conversationId: string): boolean {
    return useInboxConnection().sendSeries[slot(conversationId, 'reply')]?.ended === true;
}

/**
 * The saved draft came back by itself (at page start, or from the other tab) and it is the
 * text of the ended key: no newer draft was sent to the server from here, so this IS the
 * earlier text — the same send, under its key.
 */
export function reviveSeries(owner: string, conversationId: string, text: string): void {
    const known = useInboxConnection().sendSeries[slot(conversationId, 'reply')];
    if (known === undefined || known.ended !== true || known.mark !== textMark(text)) return;
    known.ended = false;
    persist(owner);
}

/**
 * A draft of the text the agent began after the reply key was ended goes to the server:
 * what comes back from there from now on is taken for the new text — with the same words
 * too — and gets its own key, which names the ended one. (Should that save never arrive
 * and the earlier text come back after all, it is sent as a new message and the agent is
 * told that the first one had arrived: never the other way round, a send that looks done
 * and reached nobody.)
 */
export function settleEnded(owner: string, conversationId: string): void {
    const connection = useInboxConnection();
    const known = connection.sendSeries[slot(conversationId, 'reply')];
    if (known === undefined || known.ended !== true) return;
    connection.sendSeries[slot(conversationId, 'reply')] = {
        key: mintIdempotencyKey(),
        mark: '', // no text has this mark
        mode: 'reply',
        previousKeys: [...known.previousKeys, known.key].slice(-8),
        attempted: false,
    };
    persist(owner);
}

/** Sent, or handed to the waiting list: the text is no longer the reply box's. */
export function dropSeries(owner: string, conversationId: string, mode: 'reply' | 'note'): void {
    delete useInboxConnection().sendSeries[slot(conversationId, mode)];
    persist(owner);
}

/**
 * The same — for the send that went out under THIS key only. Another text of the
 * conversation may have its key in the slot by now (a late answer): that one stays, and it
 * no longer names this key — nor the keys this send itself named — as sends it replaces:
 * this send was answered, or the waiting list has it, and the agent has been told.
 */
export function dropSeriesOf(
    owner: string,
    conversationId: string,
    mode: 'reply' | 'note',
    sent: { key: string; previousKeys: string[] },
): void {
    const known = useInboxConnection().sendSeries[slot(conversationId, mode)];
    if (known === undefined) return;
    if (known.key === sent.key) {
        dropSeries(owner, conversationId, mode);
        return;
    }
    const told = [sent.key, ...sent.previousKeys];
    if (known.previousKeys.some((one) => told.includes(one))) {
        known.previousKeys = known.previousKeys.filter((one) => !told.includes(one));
        persist(owner);
    }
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
