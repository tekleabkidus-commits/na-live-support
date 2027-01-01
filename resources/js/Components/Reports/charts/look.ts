// B5-A01: a queue keeps its place in the ink ramp, its marker and its pattern on every chart of the session. The place is
// given out once, when a value is first seen, and remembered for the tab.

export const SLOTS = 6;

/** The marker order is fixed by the design system: ● ▲ ■ ◆ ✚ ✖. */
export const MARKS = ['●', '▲', '■', '◆', '✚', '✖'] as const;

const KEY = 'na.reports.looks';
type Memory = Record<string, Record<string, number>>;

let memory: Memory | null = null;

function remembered(): Memory {
    if (memory) return memory;
    try {
        const kept: unknown = JSON.parse(sessionStorage.getItem(KEY) ?? '{}');
        memory = kept && typeof kept === 'object' ? (kept as Memory) : {};
    } catch {
        memory = {}; // a closed or full storage costs only the memory, not the chart
    }
    return memory;
}

function keep(): void {
    try {
        sessionStorage.setItem(KEY, JSON.stringify(memory));
    } catch {
        // see above
    }
}

/**
 * Whose places are remembered together. A queue is the same queue on every chart; a "reason" is another list for every
 * number (why the AI handed over, why an SMS failed), so each number has its own places for it.
 */
export function slotsOf(panel: { by: string[]; metrics?: { key: string }[] }): string {
    const by = panel.by[0] ?? '';
    return ['reason', 'status', 'kind', 'source'].includes(by)
        ? `${by}:${panel.metrics?.[0]?.key ?? ''}`
        : by;
}

/**
 * The slots (0…5) for the values one chart shows together. A value that was seen before keeps its slot. Only where two of
 * them would look the same on this one chart, the later one borrows a free slot here, and its written label says who it is.
 */
export function looksFor(dimension: string, ids: string[]): number[] {
    const all = remembered();
    const mine = (all[dimension] ??= {});
    const taken = new Set<number>();
    const out = ids.map((id) => {
        const slot = mine[id];
        if (slot === undefined || slot < 0 || slot >= SLOTS || taken.has(slot)) return -1;
        taken.add(slot);
        return slot;
    });
    let changed = false;
    ids.forEach((id, index) => {
        if (out[index] !== -1) return;
        const known = mine[id] !== undefined;
        const slot = free(taken, mine, index);
        out[index] = slot;
        taken.add(slot);
        if (!known) {
            mine[id] = slot;
            changed = true;
        }
    });
    if (changed) keep();
    return out;
}

/** The slot nobody on this chart has and the fewest values of the session have; the darkest first. */
function free(taken: Set<number>, mine: Record<string, number>, index: number): number {
    const uses = Array.from({ length: SLOTS }, () => 0);
    for (const slot of Object.values(mine)) uses[slot] = (uses[slot] ?? 0) + 1;
    let best = -1;
    for (let slot = 0; slot < SLOTS; slot++) {
        if (taken.has(slot)) continue;
        if (best === -1 || (uses[slot] ?? 0) < (uses[best] ?? 0)) best = slot;
    }
    return best === -1 ? index % SLOTS : best;
}

/** For tests and for a new sign-in in the same tab. */
export function forgetLooks(): void {
    memory = null;
}
