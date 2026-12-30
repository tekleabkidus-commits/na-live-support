/**
 * One draft save at a time per conversation, in this tab: a slow save must not arrive after a
 * later one and put the older words back (Doc 07 FR-22). While one is on its way only the newest
 * of the others waits; the ones before it are not needed any more.
 *
 * When the page goes, what still waits goes out at once: there is no "later" then.
 */
export type Turn = 'mine' | 'page goes' | 'not needed';

const busy = new Set<string>();
const waiting = new Map<string, (turn: Turn) => void>();

/** null: it can go out now. The caller says `turnOver` when it has its answer (`mine` only). */
export function draftTurn(conversationId: string): Promise<Turn> | null {
    if (!busy.has(conversationId)) {
        busy.add(conversationId);
        return null;
    }
    waiting.get(conversationId)?.('not needed');
    return new Promise((resolve) => waiting.set(conversationId, resolve));
}

export function turnOver(conversationId: string): void {
    const next = waiting.get(conversationId);
    waiting.delete(conversationId);
    if (next === undefined) busy.delete(conversationId);
    else next('mine');
}

window.addEventListener('pagehide', () => {
    for (const go of waiting.values()) go('page goes');
    waiting.clear();
});
