/**
 * The S07 step-9 scripted-stream hook (AC-03): ListPane exposes the SAME
 * store entry points the realtime consumer will call. Shared declaration so
 * every inbox spec sees one type.
 */
type InboxListDelta = {
    op: string;
    id: string;
    sort_key?: number;
    patch?: Record<string, unknown>;
};
type InboxListHook = {
    applyDelta: (delta: InboxListDelta) => void;
    /** What the live feed calls. */
    applyLive: (delta: InboxListDelta) => 'applied' | 'refetch';
    /** How many live changes the page has heard, about any list. */
    heard: () => number;
    viewRemoved: (viewKey: string) => void;
    flush: () => void;
    state: () => {
        order: string[];
        affordance: boolean;
        selected: string[];
        viewKey: string;
        activeId: string | null;
    };
    row: (id: string) => Record<string, unknown> | null;
};

declare interface Window {
    __inboxList: InboxListHook;
}
