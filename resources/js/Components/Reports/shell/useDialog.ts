// What every layer over the report pages owes the keyboard (Doc 15 §13): the focus goes in, stays in, and comes back to
// where it was; Escape closes the topmost layer only.
import { nextTick, onBeforeUnmount, watch, type Ref } from 'vue';

const REACHABLE =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const layers: symbol[] = [];

export function useDialog(
    open: Ref<boolean>,
    box: Ref<HTMLElement | null>,
    close: () => void,
    options: { modal?: boolean } = {},
): void {
    const me = Symbol('layer');
    const modal = options.modal ?? true;
    let cameFrom: HTMLElement | null = null;

    const inside = (): HTMLElement[] =>
        Array.from(box.value?.querySelectorAll<HTMLElement>(REACHABLE) ?? []).filter(
            (element) => element.offsetParent !== null,
        );

    function onKeydown(event: KeyboardEvent): void {
        if (layers[layers.length - 1] !== me) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close();
            return;
        }
        if (event.key !== 'Tab' || !modal) return;
        const stops = inside();
        const first = stops[0];
        const last = stops[stops.length - 1];
        if (first === undefined || last === undefined) {
            event.preventDefault();
            return;
        }
        const at = document.activeElement;
        const outside = !(at instanceof Node && box.value?.contains(at));
        if (event.shiftKey ? at === first || outside || at === box.value : at === last || outside) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        }
    }

    function enter(): void {
        cameFrom = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        layers.push(me);
        document.addEventListener('keydown', onKeydown, true);
        if (modal) document.documentElement.style.overflow = 'hidden';
        void nextTick(() => {
            const start = box.value?.querySelector<HTMLElement>('[data-autofocus]') ?? inside()[0];
            (start ?? box.value)?.focus();
        });
    }

    function leave(): void {
        const at = layers.indexOf(me);
        if (at === -1) return;
        layers.splice(at, 1);
        document.removeEventListener('keydown', onKeydown, true);
        if (modal && layers.length === 0) document.documentElement.style.overflow = '';
        // A click elsewhere has already taken the focus where the person wanted it: leave it there.
        const now = document.activeElement;
        if (now === null || now === document.body || box.value?.contains(now) || modal)
            cameFrom?.focus();
        cameFrom = null;
    }

    watch(open, (is) => (is ? enter() : leave()), { immediate: true, flush: 'post' });
    onBeforeUnmount(leave);
}
