// FR-29's connection truth (S07 step 13): one store, three states, and the
// visible queue. Every banner, chip, and read-only posture renders FROM here;
// nothing else keeps its own opinion of whether the socket is alive (BR-01:
// the inbox never lies about state — one source, visibly reconciled).
import { defineStore } from 'pinia';
import type { LeftTexts } from '../../lib/leftTexts';
import type { InsertedMacro, MacroOutcome } from '../../lib/macros';
import type { SyncedState } from '../../lib/offline';
import type { QueuedSend } from '../../lib/sendQueue';
import type { SendSeries } from '../../lib/sendSeries';

export type ConnectionState = 'online' | 'reconnecting' | 'offline';

/** A refused waiting send, as the notice shows it: never its text (BR-01). */
export type FlushFailure = {
    id: string;
    conversationId: string;
    reason: string; // stable C-04 code where the server gave one
};

/** FR-21: a reply went out, the status change it carried did not. */
export type RefusedTransition = { to: string; detail: string; ticketId: string | null };

/** One for each ticket: a later refusal of the same ticket takes the place of the earlier one. */
export function withRefusal(
    known: RefusedTransition[],
    ...more: RefusedTransition[]
): RefusedTransition[] {
    return [
        ...known.filter((one) => !more.some((other) => other.ticketId === one.ticketId)),
        ...more,
    ];
}

export const useInboxConnection = defineStore('inbox-connection', {
    state: () => ({
        state: 'online' as ConnectionState,
        // Mirror of the IndexedDB queue for rendering (chips, counts). The
        // database row is the truth the flush reads; this is its shadow.
        // ONLY the signed-in person's sends that are waiting to go out by themselves.
        queued: [] as QueuedSend[],
        // The same person's kept texts that do NOT go out by themselves: set aside
        // after the server stayed silent, refused, or waiting for the agent's decision.
        kept: [] as QueuedSend[],
        // The wait after a temporary server error, for the hook and the tests.
        sendRetry: null as { attempts: number; delayMs: number } | null,
        // This tab asked to flush while another tab of the same person is flushing.
        lockWait: false,
        // The key each conversation's text is being sent under (lib/sendSeries.ts).
        sendSeries: {} as Record<string, SendSeries>,
        // "Your first text was already sent" — per conversation, until closed.
        // 'waiting': the first text has not left for the customer yet, but it will.
        previousSent: {} as Record<string, 'reply' | 'note' | 'waiting'>,
        // A send was answered "sent" after its reply box had gone (the agent moved on):
        // the box of that conversation, when it is there again, lets go of that text.
        // `exact`: it went out from the waiting list — a box lets go of it only when it
        // shows exactly that text.
        sentAway: {} as Record<
            string,
            // `intact`: the box held the text as its beginning until the agent left.
            // `next`: the text begun after it that a box was left with: that one stays.
            {
                mode: 'reply' | 'note';
                text: string;
                exact?: boolean;
                intact?: boolean;
                next?: string;
                /** The half of it that was saved as the draft before the whole was typed. */
                stale?: string;
                /** A note whose words were saved as a reply draft before. */
                draft?: boolean;
            }
        >,
        // The reply box that is on the page now, per conversation: its mode, its text, and what
        // that text was written as (a reply may be looked at in Note).
        openBox: {} as Record<
            string,
            {
                mode: 'reply' | 'note';
                text: string;
                box: string;
                kind: () => 'reply' | 'note';
            }
        >,
        // A send failed after its box had gone, and the conversation's new box shows that
        // text: nothing was put on the waiting list — the box says so (and asks Doc 06
        // EC-08's question itself, when that was the answer).
        failedAway: {} as Record<
            string,
            {
                kind: 'temporary' | 'refused' | 'reopen';
                reason: string;
                unanswered?: 'reply' | 'note';
                text: string;
                then: string | null;
                ticketId: string | null;
            }
        >,
        // A notice asked for a kept text to be put back into its conversation's box.
        restoreRequest: null as { id: string; conversationId: string } | null,
        // The open conversation has NO reply box (out of scope, closed, spam): a kept
        // text of it cannot be put back or decided there — the workspace shows it itself.
        composerAbsent: null as string | null,
        // The conversation on screen has a reply box, but it takes no customer reply now
        // (reply window closed, connection paused, blocked): a kept REPLY cannot be put back.
        composerClosed: null as string | null,
        // FS-05's honest loss report: -1 = store rebuilt, count unknown.
        lostFromStore: 0,
        flushing: false,
        flushedCount: 0,
        // FR-21: a queued reply went out, the status change it carried did not — kept per
        // conversation until its composer shows it: one for each ticket (ADR 0045).
        refusedTransitions: {} as Record<string, RefusedTransition[]>,
        // FR-30: build skew detected on a sync or status answer → passive toast only.
        skewDetected: false,
        // FS-05: the session store was reset and rebuilt — tell the agent.
        storeRebuilt: false,
        syncCursor: null as string | null,
        // The live connection (lib/liveInbox.ts). `off` = this installation has none.
        // It is NOT `state`: without it the inbox still works, only later.
        live: 'off' as 'off' | 'connecting' | 'up' | 'down',
        // SEC-01/T-03: channel hashes and counts as the server last gave them.
        views: [] as SyncedState['views'],
        queues: [] as SyncedState['queues'],
        // A conversation that answered 404: no longer theirs, so no longer listened to.
        lostConversation: null as string | null,
        // "Something changed": the panes refetch QUIETLY — nothing jumps, nothing blanks.
        viewLiveTick: 0,
        // List changes the live feed brought, for any view.
        deltasHeard: 0,
        threadLiveTick: 0,
        // Refetch signals (T-02's full-row-fetch idiom, store-shaped): sync
        // and recovery bump these; the panes watch and refetch themselves.
        viewRefetchTick: 0,
        threadRefetchTick: 0,
        // FS-05: recovery REMOUNTS the thread (the refetch that makes the
        // composer-text preserve/restore guard load-bearing — sabotage #17's
        // target). The composer mirrors its live text here and recovery
        // hands it back through preservedText.
        threadRemountTick: 0,
        composerLiveText: {} as Record<string, string>,
        preservedText: {} as Record<string, string>,
        // Texts an agent left behind that the server does not hold (lib/leftTexts.ts).
        leftTexts: {} as Record<string, LeftTexts>,
        // Doc 12 FR-14: the macros in the reply of a chat that do more than write, and what those of
        // the last reply did not do. This tab's memory only: what is not shown is not done.
        insertedMacros: {} as Record<string, InsertedMacro[]>,
        macroOutcomes: {} as Record<string, MacroOutcome[]>,
    }),
    getters: {
        readOnly: (state): boolean => state.state !== 'online',
        // FR-29's amber pill: also while only the live connection is missing.
        reconnecting: (state): boolean =>
            state.state === 'reconnecting' || (state.state === 'online' && state.live === 'down'),
        queuedFor: (state) => {
            return (conversationId: string): QueuedSend[] =>
                state.queued.filter((send) => send.conversationId === conversationId);
        },
        // The server is reachable but did not take the oldest waiting send: the inbox
        // stays usable and says so. Read from the rows, so every tab and a reload agree.
        serverWaiting: (state): boolean => state.queued.some((send) => send.attempts > 0),
        // BR-01: a refusal is rolled back VISIBLY — from the kept rows, so the notice
        // is still there after a reload, until the agent uses or closes it.
        refused: (state): QueuedSend[] => state.kept.filter((send) => send.state === 'refused'),
        flushFailures(): FlushFailure[] {
            return this.refused.map((send) => ({
                id: send.id,
                conversationId: send.conversationId,
                reason: send.reason ?? 'send_failed',
            }));
        },
        setAside: (state): QueuedSend[] => state.kept.filter((send) => send.state === 'set_aside'),
        held: (state): QueuedSend[] => state.kept.filter((send) => send.state === 'needs_decision'),
        // Kept texts that wait for the agent in a conversation without a reply box.
        stranded: (state): QueuedSend[] =>
            state.kept.filter(
                (send) =>
                    (send.conversationId === state.composerAbsent &&
                        (send.state === 'refused' || send.state === 'needs_decision')) ||
                    // Its own question shows a held reply; the refused one has only this.
                    (send.conversationId === state.composerClosed &&
                        send.mode === 'reply' &&
                        send.state === 'refused'),
            ),
        /** No reply box on screen can take this kept text now. */
        noBoxFor: (state) => {
            return (send: { conversationId: string; mode: 'reply' | 'note' }): boolean =>
                send.conversationId === state.composerAbsent ||
                (send.mode === 'reply' && send.conversationId === state.composerClosed);
        },
        heldFor: (state) => {
            return (conversationId: string): QueuedSend[] =>
                state.kept.filter(
                    (send) =>
                        send.state === 'needs_decision' && send.conversationId === conversationId,
                );
        },
        heldElsewhere: (state) => {
            return (activeConversationId: string | null): string[] => [
                ...new Set(
                    state.kept
                        .filter(
                            (send) =>
                                send.state === 'needs_decision' &&
                                send.conversationId !== activeConversationId,
                        )
                        .map((send) => send.conversationId),
                ),
            ];
        },
    },
    actions: {
        refuseTransition(conversationId: string, refused: RefusedTransition): void {
            this.refusedTransitions[conversationId] = withRefusal(
                this.refusedTransitions[conversationId] ?? [],
                refused,
            );
        },
        /** EC-09: what went as announced needs no words; the rest is said beside the reply box. */
        macrosDone(conversationId: string, outcomes: MacroOutcome[] | undefined): void {
            const open = (outcomes ?? []).filter((one) => one.outcome !== 'applied');
            if (open.length > 0) this.macroOutcomes[conversationId] = open;
            else delete this.macroOutcomes[conversationId];
        },
    },
});
