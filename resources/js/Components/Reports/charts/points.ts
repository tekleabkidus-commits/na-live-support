import { computed, onBeforeUnmount, onMounted, ref, type Ref } from 'vue';

// Doc 15 §13: the points of a chart can be read with a mouse, a finger and the keyboard, by the same code. The plot is one
// stop of the Tab key; the arrow keys walk along the time axis, Enter keeps the figures open and Escape closes them.

export function usePoints(
    root: Ref<HTMLElement | null>,
    count: Ref<number>,
    indexAt: (x: number) => number,
    opened: () => void = () => {},
) {
    const index = ref<number | null>(null);
    const pinned = ref(false);
    const shown = computed(() =>
        index.value === null ? null : Math.min(index.value, Math.max(0, count.value - 1)),
    );

    function pick(event: PointerEvent | MouseEvent): number {
        const box = (event.currentTarget as HTMLElement).getBoundingClientRect();
        return Math.max(0, Math.min(count.value - 1, indexAt(event.clientX - box.left)));
    }
    function move(event: PointerEvent): void {
        if (pinned.value && event.pointerType === 'mouse') return;
        index.value = pick(event);
    }
    function leave(event: PointerEvent): void {
        if (
            event.pointerType === 'mouse' &&
            !pinned.value &&
            document.activeElement !== event.currentTarget
        ) {
            index.value = null;
        }
    }
    function press(event: MouseEvent): void {
        const at = pick(event);
        pinned.value = !(pinned.value && at === index.value);
        index.value = pinned.value ? at : null;
    }
    function key(event: KeyboardEvent): void {
        const last = count.value - 1;
        const at = shown.value ?? last;
        const to: Record<string, number> = {
            ArrowLeft: at - 1,
            ArrowDown: at - 1,
            ArrowRight: at + 1,
            ArrowUp: at + 1,
            PageDown: at - 7,
            PageUp: at + 7,
            Home: 0,
            End: last,
        };
        if (event.key in to) {
            index.value =
                shown.value === null ? last : Math.max(0, Math.min(last, to[event.key] ?? at));
        } else if (event.key === 'Enter' || event.key === ' ') {
            index.value = at;
            pinned.value = true;
            opened();
        } else if (event.key === 'Escape' && index.value !== null) {
            close();
        } else {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
    }
    function focus(event: FocusEvent): void {
        if (
            index.value === null &&
            (event.currentTarget as HTMLElement).matches(':focus-visible')
        ) {
            index.value = count.value - 1;
        }
    }
    function close(): void {
        index.value = null;
        pinned.value = false;
    }
    function outside(event: Event): void {
        if (index.value !== null && !root.value?.contains(event.target as Node)) close();
    }

    onMounted(() => {
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
    });
    onBeforeUnmount(() => {
        document.removeEventListener('pointerdown', outside);
        document.removeEventListener('focusin', outside);
    });

    return { index: shown, pinned, move, leave, press, key, focus, close };
}

/** The width of an element, followed as it changes. */
export function useWidth(root: Ref<HTMLElement | null>, first = 640): Ref<number> {
    const width = ref(first);
    let watcher: ResizeObserver | null = null;
    onMounted(() => {
        if (!root.value) return;
        width.value = root.value.clientWidth || first;
        watcher = new ResizeObserver((entries) => {
            const now = Math.round(entries[0]?.contentRect.width ?? 0);
            if (now > 0) width.value = now;
        });
        watcher.observe(root.value);
    });
    onBeforeUnmount(() => watcher?.disconnect());
    return width;
}
