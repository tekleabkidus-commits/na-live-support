import { useLiveList } from '../stores/inbox/liveList';

/** What had the keyboard when a window opened, and which ticket was lit then. */
export type Opener = { element: HTMLElement | null; lit: string | null };

export function rememberOpener(): Opener {
    const at = document.activeElement;
    return { element: at instanceof HTMLElement ? at : null, lit: useLiveList().activeId };
}

/**
 * Doc 07 §13: a window that closes gives the keyboard back to where it came from — but in the
 * ticket list the light and the keyboard belong together. When another row is lit by now, the
 * keyboard goes to that one: focus on the old row would light it again, and the next key would
 * act on a ticket the agent has left. When the light has gone out meanwhile, the agent is in a chat
 * that is not in the list: no row gets the keyboard. (The light is asked from the store: the page
 * may not have drawn it yet.)
 */
export function returnFocus(opener: Opener | null): void {
    const element = opener?.element ?? null;
    if (opener === null || element === null) return;
    const lit = useLiveList().activeId;
    if (element.closest('[data-ticket]') === null || (lit === null && opener.lit === null)) {
        element.focus();
        // A row that gets the keyboard lights itself: a light that was put out stays out.
        useLiveList().activeId = lit;
    } else if (lit !== null) {
        document.getElementById('inbox-row-' + lit)?.focus();
    }
}
