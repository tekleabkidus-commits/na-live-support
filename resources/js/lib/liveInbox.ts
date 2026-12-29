/**
 * Doc 07 FR-04 / FR-29 / T-02 / T-03 / SEC-01 — what the inbox does with the live feed.
 *
 * It decides WHICH channels this page needs, and what each message means for the stores.
 * Every message is either a small patch the server made for exactly this view (T-02), a
 * count the server took (T-03, never one made here), or "something changed here" — and
 * then the page asks the ordinary routes, which check this person's rights again.
 */
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue';
import { useInboxConnection } from '../stores/inbox/connection';
import { useLiveList, type Delta } from '../stores/inbox/liveList';
import { LiveFeed } from './liveFeed';
import type { SocketAddress } from './liveSocket';
import { catchUp, poll, signalDrop, type SyncedState } from './offline';
import { checkStillSignedIn, signedOut } from './sessionState';

type LiveInboxOptions = {
    /** null = this installation has no WebSocket server; the page asks regularly instead. */
    address: SocketAddress | null;
    tenantId: string;
    userId: string;
    xsrf: () => string;
    conversationId: Ref<string | null>;
    /** The conversation and tickets on screen — what a sync slice is compared with. */
    openIds: () => string[];
};

// Several messages about one change arrive together (T-02's delta, the conversation signal).
const THREAD_WAIT_MS = 150;
const LIST_WAIT_MS = 700;
const LIST_MAX_MS = 3_000;
// Queue counts have no channel of their own; T-07's answer carries them.
const QUEUE_COUNTS_MS = 10_000;
const POLL_MS = 20_000;
// A little more than SyncReader::WATERMARK_SECONDS: from then on a slice has it all.
const SETTLED_MS = 11_000;
// SEC-01: a role change reaches everyone who holds it in the same second (EC-08).
const ACCESS_JITTER_MS = 5_000;
// What the page renders from the person's rights, beside the lists and the counts.
const RIGHTS_PROPS = ['can', 'transitions', 'savedViews', 'health'];

/** Run once things are quiet for `wait`, but at the latest `max` after the first call. */
function soon(run: () => void, wait: number, max: number): { (): void; cancel: () => void } {
    let timer: ReturnType<typeof setTimeout> | null = null;
    let first = 0;
    const cancel = (): void => {
        if (timer !== null) clearTimeout(timer);
        timer = null;
    };
    const call = (): void => {
        if (timer === null) first = Date.now();
        cancel();
        timer = setTimeout(
            () => {
                timer = null;
                run();
            },
            Math.min(wait, Math.max(0, first + max - Date.now())),
        );
    };
    return Object.assign(call, { cancel });
}

export function useLiveInbox(options: LiveInboxOptions): {
    listen: () => Promise<boolean>;
    onSynced: (state: SyncedState) => void;
    onCaughtUp: (changed: Set<string> | null) => void;
} {
    const connection = useInboxConnection();
    const list = useLiveList();
    const prefix = `private-tenant.${options.tenantId}.`;
    const conversationPrefix = `presence-tenant.${options.tenantId}.conversation.`;

    let feed: LiveFeed | null = null;
    let polling: ReturnType<typeof setInterval> | null = null;
    let settling: ReturnType<typeof setTimeout> | null = null;
    let opening = true;
    // The page's buttons and saved views may show old rights…
    let rightsStale = false;
    // …and these rights decide which TICKETS they see (the view hashes are made from them).
    let scopeChanged = false;
    // A hidden tab does not fetch; it catches up when somebody looks at it.
    let missedList = false;
    let missedThread = false;

    const refreshList = soon(
        () => {
            if (document.hidden) missedList = true;
            else connection.viewLiveTick += 1;
        },
        LIST_WAIT_MS,
        LIST_MAX_MS,
    );
    const refreshThread = soon(
        () => {
            if (document.hidden) missedThread = true;
            else connection.threadLiveTick += 1;
        },
        THREAD_WAIT_MS,
        THREAD_WAIT_MS * 4,
    );
    const refreshQueueCounts = soon(
        () => {
            if (!document.hidden) void poll();
        },
        QUEUE_COUNTS_MS,
        QUEUE_COUNTS_MS,
    );

    function channels(): string[] {
        const conversationId = options.conversationId.value;
        return [
            ...new Set([
                ...connection.views.map((view) => `${prefix}view.${view.hash}`),
                `${prefix}inbox`,
                `${prefix}user.${options.userId}`,
                ...(conversationId === null || conversationId === connection.lostConversation
                    ? []
                    : [conversationPrefix + conversationId]),
            ]),
        ];
    }

    function onEvent(channel: string, event: string, data: unknown): void {
        if (channel.startsWith(conversationPrefix)) {
            // Any signal here means one thing: ask the thread route again.
            if (channel === conversationPrefix + options.conversationId.value) refreshThread();
            return;
        }
        if (event === 'inbox.channel_health') {
            reload(['health']);
            return;
        }
        const view = connection.views.find((v) => channel === `${prefix}view.${v.hash}`);
        if (view === undefined) return;
        if (event === 'inbox.view_count') {
            view.count = (data as { count: number }).count;
            list.onServerCount(view.key, view.count);
        } else if (event === 'inbox.view_delta') {
            onDelta(view.key, data as Delta);
        }
    }

    function onDelta(viewKey: string, delta: Delta): void {
        connection.deltasHeard += 1;
        if (connection.queues.length > 0 && delta.op !== 'patch') refreshQueueCounts();
        if (viewKey === list.viewKey && list.plain) {
            if (list.applyLive(delta) === 'refetch') refreshList();
        } else if (
            viewKey === list.viewKey ||
            !connection.views.some((v) => v.key === list.viewKey)
        ) {
            // A filtered or re-sorted list, a queue or a saved view: only the server knows
            // whether this ticket belongs in it, and where.
            refreshList();
        }
    }

    function reload(only: string[]): void {
        router.reload({
            only,
            showProgress: false,
            // The page's own address may be a ticket they may no longer open (EC-01).
            onHttpException: () => {
                window.location.assign('/inbox');
                return false;
            },
        });
    }

    function start(): void {
        if (options.address === null || feed !== null) return;
        connection.live = 'connecting';
        feed = new LiveFeed({
            address: options.address,
            tenantId: options.tenantId,
            userId: options.userId,
            xsrf: options.xsrf,
            onEvent,
            onUp: () => {
                connection.live = 'up';
                if (!opening) {
                    void catchUp();
                    return;
                }
                // Only the moment between the page's own answer and this one can hide something.
                // The counts say at once whether a ticket came or went; the rest is in the slice
                // a little later (A-33). Refetch only then: opening must not load all twice.
                opening = false;
                void catchUp(false);
                settling = setTimeout(() => void catchUp(false), SETTLED_MS);
            },
            onDown: (why) => {
                connection.live = 'down';
                rightsStale ||= why === 'access';
                // The server cuts the connection of a session it has ended: ask, so
                // the page can say "You are signed out" instead of only "reconnecting".
                void checkStillSignedIn();
                if (why === 'access') signalDrop('access', ACCESS_JITTER_MS);
                else signalDrop('socket-lost');
            },
            onRefused: (channel) => {
                // A conversation: its thread route has said, or will say, the same (404).
                if (channel.startsWith(conversationPrefix)) return;
                rightsStale = true;
                void catchUp();
            },
        });
        feed.listen(channels());
    }

    function stop(): void {
        feed?.stop();
        feed = null;
    }

    const onPageShow = (event: PageTransitionEvent): void => {
        if (event.persisted) start(); // back from the browser's page cache
    };
    const onVisible = (): void => {
        if (document.hidden) return;
        if (missedList) connection.viewLiveTick += 1;
        if (missedThread) connection.threadLiveTick += 1;
        missedList = missedThread = false;
    };

    // Doc 02 FR-12 / Doc 07 SEC-01: a page that has learned it is signed out
    // stops listening AT ONCE — no customer message arrives on a signed-out
    // page. It listens again when an answer shows the person is back.
    watch(signedOut, (out) => {
        if (out) {
            stop();
            connection.live = 'down';
        } else {
            start();
        }
    });

    watch(channels, (next, previous) => {
        if (next.join() !== previous.join()) feed?.listen(next);
    });

    onMounted(() => {
        start();
        polling = setInterval(() => {
            if (signedOut.value) return; // nothing to ask: the answer would be "sign in"
            if (connection.live !== 'up' && connection.live !== 'connecting' && !document.hidden) {
                void poll();
            }
        }, POLL_MS);
        window.addEventListener('pagehide', stop);
        window.addEventListener('pageshow', onPageShow);
        document.addEventListener('visibilitychange', onVisible);
        (window as unknown as Record<string, unknown>).__inboxLive = () => feed?.inspect() ?? null;
    });
    onBeforeUnmount(() => {
        stop();
        for (const pending of [refreshList, refreshThread, refreshQueueCounts]) pending.cancel();
        if (polling !== null) clearInterval(polling);
        if (settling !== null) clearTimeout(settling);
        window.removeEventListener('pagehide', stop);
        window.removeEventListener('pageshow', onPageShow);
        document.removeEventListener('visibilitychange', onVisible);
    });

    return {
        listen: () => {
            if (feed === null) return Promise.resolve(false);
            feed.listen(channels()); // the hashes the sync just brought, not the old ones
            return feed.connect();
        },
        onSynced: (state) => {
            const before = connection.views.map((view) => view.hash).join();
            scopeChanged ||= before !== state.views.map((view) => view.hash).join();
            connection.views = state.views;
            connection.queues = state.queues;
            for (const view of state.views) {
                if (view.key === list.viewKey && list.plain && view.count !== list.total) {
                    refreshList();
                }
                list.onServerCount(view.key, view.count);
            }
        },
        onCaughtUp: (changed) => {
            if (rightsStale || scopeChanged) reload(RIGHTS_PROPS);
            rightsStale = false;
            if (scopeChanged) {
                scopeChanged = false;
                // SEC-01: gone at once, also from under the pointer. The quiet refresh would
                // keep those rows until the pointer leaves the list (FR-11). ONLY then: "check
                // your rights" also comes when any session of this person ends, and somebody who
                // lost nothing keeps their list, their place in it and what waits for the batch.
                list.hydrate(list.viewKey, [], 0, null, list.plain);
                connection.viewRefetchTick += 1;
            } else if (changed?.size !== 0) {
                connection.viewLiveTick += 1;
            }
            if (changed === null || options.openIds().some((id) => changed.has(id))) {
                connection.threadLiveTick += 1;
            }
        },
    };
}
