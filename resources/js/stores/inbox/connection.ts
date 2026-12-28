// FR-29's connection truth (S07 step 13): one store, three states, and the
// visible queue. Every banner, chip, and read-only posture renders FROM here;
// nothing else keeps its own opinion of whether the socket is alive (BR-01:
// the inbox never lies about state — one source, visibly reconciled).
import { defineStore } from 'pinia';
import type { SyncedState } from '../../lib/offline';
import type { QueuedSend } from '../../lib/sendQueue';

export type ConnectionState = 'online' | 'reconnecting' | 'offline';

export type FlushFailure = {
    id: string;
    conversationId: string;
    body: string;
    reason: string; // stable C-04 code where the server gave one
};

export const useInboxConnection = defineStore('inbox-connection', {
    state: () => ({
        state: 'online' as ConnectionState,
        // Mirror of the IndexedDB queue for rendering (chips, counts). The
        // database row is the truth the flush reads; this is its shadow.
        queued: [] as QueuedSend[],
        // FS-05's honest loss report: -1 = store rebuilt, count unknown.
        lostFromStore: 0,
        flushing: false,
        // The last flush's visible outcome (BR-01: reconcile or roll back
        // VISIBLY): refusals are surfaced, never silently dropped.
        flushFailures: [] as FlushFailure[],
        flushedCount: 0,
        // A queued reply that went out while its status change was refused (FR-21), by
        // conversation: the composer shows it when that conversation is open.
        refusedTransitions: {} as Record<string, { to: string; detail: string }>,
        // FR-30: build skew detected on a sync response → passive toast only.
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
    },
});
