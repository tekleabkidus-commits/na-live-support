// A small menu behind a button (Doc 07 §13): the first row has the keyboard when it opens, the arrows walk,
// Escape and a choice give the keyboard back to the button.
import { nextTick, ref, type Ref } from 'vue';

export type Menu = {
    open: Ref<boolean>;
    opener: Ref<HTMLButtonElement | null>;
    box: Ref<HTMLElement | null>;
    toggle: () => Promise<void>;
    close: () => void;
    onKey: (event: KeyboardEvent) => void;
};

export function useMenu(): Menu {
    const open = ref(false);
    const opener = ref<HTMLButtonElement | null>(null);
    const box = ref<HTMLElement | null>(null);

    const rows = (): HTMLElement[] =>
        [...(box.value?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? [])].filter(
            (row) => row.offsetParent !== null,
        ); // the phone's Cancel is not there on a wide screen

    async function toggle(): Promise<void> {
        open.value = !open.value;
        await nextTick();
        if (open.value) rows()[0]?.focus();
    }
    function close(): void {
        open.value = false;
        opener.value?.focus();
    }
    /** While a menu is open its keys are its own: a letter is no shortcut of the inbox. */
    function onKey(event: KeyboardEvent): void {
        if (!open.value) return;
        event.stopPropagation();
        if (event.key === 'Escape') return close();
        if (event.key === 'Tab') return void (open.value = false);
        const all = rows();
        const at = all.indexOf(document.activeElement as HTMLElement);
        const to = {
            ArrowDown: at + 1,
            ArrowUp: at - 1 + all.length,
            Home: 0,
            End: all.length - 1,
        }[event.key];
        if (to === undefined || all.length === 0) return;
        event.preventDefault();
        all[to % all.length]?.focus();
    }

    return { open, opener, box, toggle, close, onKey };
}
