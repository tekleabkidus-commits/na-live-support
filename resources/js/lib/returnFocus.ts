/**
 * Doc 07 §13: a window that closes gives the keyboard back to where it came from — but in the
 * ticket list the light and the keyboard belong together. When another row is lit by now, the
 * keyboard goes to that one: focus on the old row would light it again, and the next key would
 * act on a ticket the agent has left. When no row is lit, the opener has the keyboard again.
 */
export function returnFocus(opener: HTMLElement | null): void {
    const row = opener?.closest('[data-ticket]') ?? null;
    if (row === null) {
        opener?.focus();
        return;
    }
    const lit = document.querySelector<HTMLElement>('[data-ticket][data-active]');
    (lit ?? opener)?.focus();
}
