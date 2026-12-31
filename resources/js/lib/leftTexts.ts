import { currentSignIn } from './offline';
import { useInboxConnection } from '../stores/inbox/connection';

/**
 * A text that was in the reply box when the agent went to another conversation, and that the
 * server does not hold: a half-written internal note (a note is no customer-reply draft, N-04,
 * so the server never gets it), or a reply whose last save has not been confirmed.
 *
 * It lives in this tab's memory only (Doc 07 SEC-03), belongs to the sign-in of the person who
 * wrote it (nobody else gets it, and it is gone after a sign-out), and goes back into the box when the conversation is opened again.
 */
export interface LeftReply {
    text: string;
    /** What the server held or was asked to hold: another text there is a later one. */
    known: (string | null)[];
    /** Typed before the page had seen the saved reply: the two are joined, none wins. */
    early?: boolean;
    /** It was sent without a clear answer and may have arrived: nothing is joined to it. */
    maySent?: boolean;
    /** It is out by now: a box that has looked at it before does not take it any more. */
    out?: boolean;
}

export interface LeftTexts {
    owner: string;
    note?: string;
    reply?: LeftReply;
    /** The conversation has no reply box now (closed, spam): nothing the agent can do about it. */
    asleep?: boolean;
}

// The sign-in is over: what an open box still holds is not kept any more either.
let over = false;

function mine(conversationId: string): LeftTexts | undefined {
    const left = useInboxConnection().leftTexts[conversationId];
    return left !== undefined && left.owner === currentSignIn() ? left : undefined;
}

function leave(conversationId: string, what: Partial<LeftTexts>): void {
    if (over) return;
    useInboxConnection().leftTexts[conversationId] = {
        ...mine(conversationId),
        ...what,
        owner: currentSignIn(),
        asleep: false,
    };
}

export const leaveNote = (conversationId: string, note: string): void =>
    leave(conversationId, { note });

export const leaveReply = (conversationId: string, reply: LeftReply): void =>
    leave(conversationId, { reply });

export function leftNote(conversationId: string): string | null {
    return mine(conversationId)?.note ?? null;
}

export function leftReply(conversationId: string): LeftReply | null {
    return mine(conversationId)?.reply ?? null;
}

export function forgetNote(conversationId: string): void {
    delete mine(conversationId)?.note;
}

/** The reply text need not be kept any more — with `text`: only when it is this one. */
export function forgetReply(conversationId: string, text?: string): void {
    const left = mine(conversationId);
    if (left?.reply !== undefined && (text === undefined || left.reply.text === text)) {
        delete left.reply;
    }
}

/** The kept reply with this text is sent, or it is a note now: it goes, also for who holds it. */
export function keptIsOut(conversationId: string, text: string): void {
    const left = mine(conversationId)?.reply;
    if (left === undefined || left.text !== text) return;
    left.out = true;
    forgetReply(conversationId);
}

/** The conversation is on the screen without a reply box: gone for this person, or only closed. */
export function noBoxHere(conversationId: string, gone: boolean): void {
    if (gone) {
        delete useInboxConnection().leftTexts[conversationId];
        return;
    }
    const left = mine(conversationId);
    if (left !== undefined) left.asleep = true;
}

/** Doc 07 FR-22: the browser's question before the page goes is for more than 20 characters. */
export function longTextLeft(): boolean {
    return Object.keys(useInboxConnection().leftTexts).some((id) => {
        const left = mine(id);
        return (
            left !== undefined &&
            left.asleep !== true &&
            Math.max(left.note?.length ?? 0, left.reply?.text.length ?? 0) > 20
        );
    });
}

/** The sign-in ends: nothing of it stays in this tab. */
export function dropAllTexts(): void {
    over = true;
    useInboxConnection().leftTexts = {};
}

/** The inbox starts: what another person, or an earlier sign-in, left in this tab is gone. */
export function dropOthersTexts(): void {
    over = false;
    const connection = useInboxConnection();
    connection.leftTexts = Object.fromEntries(
        Object.entries(connection.leftTexts).filter(([, left]) => left.owner === currentSignIn()),
    );
}
