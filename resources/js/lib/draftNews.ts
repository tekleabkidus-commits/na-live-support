import { keptIsOut, leftReply } from './leftTexts';
import { currentUserId } from './offline';
import { mintIdempotencyKey } from './sendQueue';
import { serverForm } from './sendSeries';

/**
 * What the tabs of one person tell each other about the reply draft of a conversation (Doc 07
 * EC-03): the text that was saved, or — `sent` — a reply that is out of the box for good, because
 * it was sent or waits on the list. Never a note (N-04) - but a saved reply that became one says
 * so (`note`), for its words to leave the reply boxes.
 */
export type DraftNews = {
    conversationId: string;
    by: string;
    body: string;
    sent?: string;
    /** The earlier state of the sent reply that was saved as the draft. */
    stale?: string;
    /** The box that saved it has gone: the saved text that this one took the place of. */
    over?: string;
    /** It was a reply draft, and is a note now. */
    note?: boolean;
    from?: string;
};

const NAME = 'inbox-draft-sync';
/** This page, for the other tabs and for the server, which puts its saves in order. */
const thisPage = mintIdempotencyKey();
let saves = 0;
/** Doc 07 FR-22: a save that arrives after a later one of this page is not stored. */
export const saveNumber = (): { writer: string; writer_seq: number } => ({
    writer: thisPage,
    writer_seq: ++saves,
});

const answered = new Map<string, number>();
/** The answers may come in another order too: only the newest one counts, whichever box asked. */
export function isNewest(conversationId: string, number: number): boolean {
    if (number < (answered.get(conversationId) ?? 0)) return false;
    answered.set(conversationId, number);
    return true;
}

// The page's own, not the box's: a save or a send is often answered after its box has gone.
let channel: BroadcastChannel | null = null;
export function tellOtherTabs(
    conversationId: string,
    news: { body: string; sent?: string; stale?: string; over?: string; note?: boolean },
): void {
    if (typeof BroadcastChannel === 'undefined') return;
    channel ??= new BroadcastChannel(NAME);
    channel.postMessage({ conversationId, by: currentUserId(), from: thisPage, ...news });
}
/** Until the returned function is called. */
export function onDraftNews(conversationId: string, heard: (news: DraftNews) => void): () => void {
    if (typeof BroadcastChannel === 'undefined') return () => undefined;
    const ear = new BroadcastChannel(NAME);
    ear.onmessage = (event: MessageEvent) => {
        const news = event.data as DraftNews;
        // An old tab of another person who was signed in on this browser, or this page itself.
        if (news.by !== currentUserId() || news.from === thisPage) return;
        if (news.conversationId === conversationId) heard(news);
    };
    return () => ear.close();
}

/**
 * What stays of `value` without the sent text at its beginning — null when the sent text is not
 * there: what goes on in the same line, or merely begins like it, is the agent's new text.
 */
export function without(value: string, text: string): string | null {
    // The same text as the server stores it: a box that was filled from the saved draft
    // shows the sent text without the blanks at its ends.
    if (serverForm(value) === serverForm(text)) return '';
    // Begins like it — as it was typed, or as the server stores it (the box may have been
    // filled from the saved draft, which has no blanks at its ends).
    const asTyped = value.startsWith(text);
    const begins = asTyped ? text : serverForm(text);
    if (begins === '' || !value.startsWith(begins)) return null;
    const rest = value.slice(begins.length);
    return (asTyped && /\n\s*$/.test(text)) || /^[ \t\r]*\n/.test(rest)
        ? rest.replace(/^\s+/, '')
        : null;
}

/** What this tab keeps for the reply box, without the reply it was typed on from. */
export function keptWithout(conversationId: string, text: string): void {
    const left = leftReply(conversationId);
    const rest = left === null ? null : without(left.text, text);
    if (left === null || rest === null) return;
    if (rest === '') return keptIsOut(conversationId, left.text);
    left.text = rest;
    left.known.push(rest);
}
/**
 * A reply is out of the box: it leaves what this tab keeps for it, and the other tabs hear it.
 * (`its`: what is kept there was typed on from it - a text begun anew is another one.)
 */
export function replyIsOut(
    conversationId: string,
    text: string,
    its: boolean,
    stale: string | null = null,
): void {
    if (its) keptWithout(conversationId, text);
    tellOtherTabs(conversationId, {
        body: '',
        sent: text,
        ...(stale !== null ? { stale } : {}),
    });
}
/** The words of a reply draft are in the thread as a note now: no reply box keeps them (N-04). */
export function noteIsOut(conversationId: string, text: string): void {
    keptWithout(conversationId, text);
    tellOtherTabs(conversationId, { body: '', sent: text, note: true });
}

const became = new Map<string, string>();
/** Until a reply is saved again, the server's draft with these words is the note they became. */
export function noteWords(conversationId: string, text: string | null): void {
    if (text === null) became.delete(conversationId);
    else became.set(conversationId, text);
}
/** The saved reply draft as the server says it — null: there is none, or it is a note by now. */
export function noNote(conversationId: string, draft: string | null): string | null {
    const note = became.get(conversationId);
    if (draft === null || draft === '') return null;
    if (note === undefined) return draft;
    return serverForm(note).startsWith(serverForm(draft)) ? null : without(draft, note) || draft;
}
