import { leftReply, forgetReply } from './leftTexts';
import { currentUserId } from './offline';
import { mintIdempotencyKey } from './sendQueue';
import { serverForm } from './sendSeries';

/**
 * What the tabs of one person tell each other about the reply draft of a conversation (Doc 07
 * EC-03): the text that was saved, or — `sent` — a reply that is out of the box for good, because
 * it was sent or waits on the list. Never a note (N-04).
 */
export type DraftNews = {
    conversationId: string;
    by: string;
    body: string;
    sent?: string;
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

// The page's own, not the box's: a save or a send is often answered after its box has gone.
let channel: BroadcastChannel | null = null;
export function tellOtherTabs(conversationId: string, news: { body: string; sent?: string }): void {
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

/**
 * A reply is out of the box: the other tabs hear it, and it leaves what this tab keeps for the
 * box. (`its`: what is kept there was typed on from it - a text begun anew is another one.)
 */
export function replyIsOut(conversationId: string, text: string, its: boolean): void {
    const left = leftReply(conversationId);
    const rest = left === null || !its ? null : without(left.text, text);
    if (left !== null && rest === '') forgetReply(conversationId);
    else if (left !== null && rest !== null) {
        left.text = rest;
        left.known.push(rest);
    }
    tellOtherTabs(conversationId, { body: '', sent: text });
}
