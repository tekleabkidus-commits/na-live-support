// Doc 07 FR-17, FR-31, §13 — THE REPLY BOX AND ITS BUTTONS ARE ONE PLACE TO WRITE.
//
// A press with the mouse on "Send reply", on "Reply" or on an AI action takes the keyboard away from
// the text: the button has it, or nobody has (the button is off while it sends, or it is gone). The
// first letters of the agent's next words were shortcuts then: N turned the box to Note, E closed the
// ticket, I took it. So after a press in the reply box a letter is a letter of the text - until the
// agent goes elsewhere: a press outside the box, Tab or Escape, and the letters are shortcuts again.
// (Who works with the keyboard alone leaves the box with Tab, and then E resolves: SS-01.)
import { onBeforeUnmount, onMounted } from 'vue';

const WRITES = 'input, textarea, select, [contenteditable=""], [contenteditable="true"]';

export function useReplyKeyboard(
    pane: () => HTMLElement | null,
    box: () => HTMLTextAreaElement | null,
): { handBack: () => void } {
    /** The last press was in the reply box, and the agent has not gone elsewhere since. */
    let here = false;

    const inPane = (event: Event): boolean =>
        event.target instanceof Node && pane()?.contains(event.target) === true;
    function pressed(event: Event): void {
        here = inPane(event);
    }
    function wentTo(event: Event): void {
        if (!inPane(event)) here = false;
    }

    function typeOn(event: KeyboardEvent): void {
        if (event.key === 'Escape' || event.key === 'Tab') {
            here = false;
            return;
        }
        if (!here || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.isComposing || event.key.length !== 1) return; // no letter: Enter, an arrow
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest(WRITES)) return; // it is being typed somewhere already
        const text = box();
        if (text === null) return; // nothing can be written here now
        event.stopPropagation(); // never a shortcut …
        // … and in a menu, or behind a question, not a letter of the text either.
        if (target?.closest('[role="menu"], [role="dialog"]')) return;
        if (document.querySelector('[aria-modal="true"]') === null) text.focus();
    }

    /** After a press on a button: the next word goes on in the box. */
    function handBack(): void {
        // (Not on a phone: there the focus would open the keyboard over the chat.)
        if (!window.matchMedia('(hover: none)').matches) box()?.focus();
    }

    // In the capture phase: before the shortcut map, which listens on the window as well.
    onMounted(() => {
        window.addEventListener('pointerdown', pressed, true);
        window.addEventListener('focusin', wentTo, true);
        window.addEventListener('keydown', typeOn, true);
    });
    onBeforeUnmount(() => {
        window.removeEventListener('pointerdown', pressed, true);
        window.removeEventListener('focusin', wentTo, true);
        window.removeEventListener('keydown', typeOn, true);
    });

    return { handBack };
}
