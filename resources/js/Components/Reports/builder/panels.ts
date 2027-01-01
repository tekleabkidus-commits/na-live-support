// What a board says about a panel before the panel says it itself. Used by the board and by the wall, so both say the same.
import type { Panel } from '../types';

/**
 * B5-H12, EC-11: the filter names something that was deleted and nothing is left to show. A deleted queue keeps its past:
 * as long as there is some, the panel shows it, with a chip.
 */
export function emptied(panel: Panel | null | undefined): boolean {
    if (!panel?.gone?.length) return false;
    return (
        panel.state === 'empty' ||
        (panel.state === 'ok' && (panel.metrics ?? []).every((head) => !head.total?.value))
    );
}
