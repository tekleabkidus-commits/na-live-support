// Doc 11 §8/§13: one order, two ways to change it. The mouse drags a row by its grip; everybody else presses ↑ and ↓.
import { nextTick, ref } from 'vue';

export function useOrder(options: { move: (from: number, to: number) => void }) {
    const from = ref<number | null>(null);
    const over = ref<number | null>(null);

    function grip(index: number) {
        return {
            draggable: true,
            onDragstart: (event: DragEvent) => {
                from.value = index;
                event.dataTransfer?.setData('text/plain', String(index));
            },
            onDragend: () => ((from.value = null), (over.value = null)),
        };
    }
    function row(index: number) {
        return {
            onDragover: (event: DragEvent) => {
                if (from.value === null) return;
                event.preventDefault();
                over.value = index;
            },
            onDrop: (event: DragEvent) => {
                if (from.value === null) return;
                event.preventDefault();
                const start = from.value;
                from.value = over.value = null;
                if (start !== index) options.move(start, index);
            },
        };
    }
    return { grip, row, over, dragging: from };
}

/** The button that was pressed keeps the focus where its row went; at the end of the list the other one takes it. */
export async function followFocus(name: string, delta: number): Promise<void> {
    await nextTick();
    const find = (side: string): HTMLButtonElement | null =>
        document.querySelector(`[data-move-${side}="${CSS.escape(name)}"]`);
    const [wanted, other] = delta < 0 ? [find('up'), find('down')] : [find('down'), find('up')];
    (wanted?.disabled === false ? wanted : other)?.focus();
}
