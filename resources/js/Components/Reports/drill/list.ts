// FR-08, BR-06: which list stands behind a number. The address holds it (`list=`), so a list can be sent to a colleague
// and the way back from a ticket ends in the list again. Names never travel in the address: they come from the page.
import type { Cell, Drill, Grain, Head, Panel, Range, Side, Unit } from '../types';
import { narrow, type Ask } from '../shell/ask';

export interface ListState {
    /** The panel the number stood in; its grain and its value are read from there. */
    panel: string;
    metric: string;
    /** null = a rate that still shows its two halves (F12). */
    side: Side | null;
    group: Record<string, string | null>;
    at: string | null;
    /** Filters of the page that were taken out of this list with the ✕ of their chip. */
    without: string[];
}

export function writeState(state: ListState): string {
    return JSON.stringify([
        state.panel,
        state.metric,
        state.side,
        state.group,
        state.at,
        state.without,
    ]);
}

export function readState(given: string | null): ListState | null {
    if (given === null || given.length > 2000) return null;
    try {
        const parts: unknown = JSON.parse(given);
        if (!Array.isArray(parts)) return null;
        const [panel, metric, side, group, at, without] = parts as unknown[];
        if (typeof panel !== 'string' || typeof metric !== 'string') return null;
        const slice: Record<string, string | null> = {};
        if (typeof group === 'object' && group !== null) {
            for (const [name, id] of Object.entries(group)) {
                if (id === null || typeof id === 'string') slice[name] = id;
            }
        }
        return {
            panel,
            metric,
            side: side === 'value' || side === 'of' || side === 'per' ? side : null,
            group: slice,
            at: typeof at === 'string' && /^\d{4}-\d{2}-\d{2}T/.test(at) ? at : null,
            without: Array.isArray(without) ? without.filter((one) => typeof one === 'string') : [],
        };
    } catch {
        return null;
    }
}

/** A rate is two lists; the server gives both halves with its value. */
export const isRate = (head: Head | null | undefined): boolean =>
    head != null &&
    !head.formula.list &&
    (head.formula.per !== null || (head.total?.per ?? null) !== null);

/** A click on a number becomes a list; a rate begins with its two halves. */
export function openList(panel: string, drill: Drill, rate: boolean): ListState {
    return {
        panel,
        metric: drill.metric,
        side: drill.side === 'value' && rate ? null : drill.side,
        group: { ...drill.group },
        at: drill.at ?? null,
        without: [],
    };
}

/** The server's word for "none": no queue, nobody, topic not known. */
export const NONE = '(none)';

const plus = (day: string, days: number): string => {
    const at = new Date(`${day}T12:00:00Z`);
    at.setUTCDate(at.getUTCDate() + days);
    return at.toISOString().slice(0, 10);
};

/** The days of one bucket, never beyond the range of the report. `at` is written in the company's own offset. */
export function daysOf(at: string, grain: Grain, range: Range): Range {
    const first = at.slice(0, 10);
    let last = first;
    if (grain === 'week') last = plus(first, 6);
    if (grain === 'month') {
        const [year = 0, month = 1] = first.split('-').map(Number);
        last = new Date(Date.UTC(year, month, 0, 12)).toISOString().slice(0, 10);
    }
    return {
        preset: 'custom',
        from: first < range.from ? range.from : first,
        to: last > range.to ? range.to : last,
    };
}

/** What the door is asked: the question of the page, cut to the slice the number stood in. */
export function askOf(state: ListState, page: Ask, grain: Grain): Ask {
    const own = Object.fromEntries(
        Object.entries(page.filters).filter(([name]) => !state.without.includes(name)),
    );
    const slice: Record<string, string[]> = {};
    for (const [name, id] of Object.entries(state.group)) slice[name] = [id ?? NONE];
    // A point of an hourly line is that hour and not its day; the hour that comes twice is told apart by its instant.
    if (state.at !== null && grain === 'hour') slice.moment = [state.at];
    const range = state.at === null ? page : daysOf(state.at, grain, page);
    return {
        preset: range.preset,
        from: range.from,
        to: range.to,
        compare: 'none',
        filters: narrow(own, slice),
    };
}

/** The value the person pressed, found again in the panel it came from. */
export function cellOf(state: ListState, panel: Panel): { cell: Cell | null; unit: Unit } | null {
    const head = panel.metrics?.find((one) => one.key === state.metric);
    if (!head) return null;
    const slice = Object.entries(state.group);
    if (slice.length === 0 && state.at === null)
        return { cell: head.total ?? null, unit: head.unit };
    if (state.at !== null) {
        const bucket = panel.buckets?.findIndex((one) => one.at === state.at) ?? -1;
        const group = slice[0]?.[1];
        const line = panel.series?.find(
            (one) =>
                one.metric === state.metric && !one.earlier && (one.group ?? undefined) === group,
        );
        const value = line?.values[bucket];
        return value === undefined
            ? null
            : {
                  cell: { value, n: line?.counts[bucket] ?? 0, of: null, per: null },
                  unit: head.unit,
              };
    }
    const spot = panel.cells?.find(
        (one) =>
            String(one.weekday) === state.group.weekday && String(one.hour) === state.group.hour,
    );
    if (spot) return { cell: { ...spot, of: null, per: null }, unit: head.unit };
    const row = panel.rows?.find((one) =>
        slice.every(([name, id]) =>
            one.group.some((group) => group.dimension === name && group.id === id),
        ),
    );
    return row ? { cell: row.cells[state.metric] ?? null, unit: head.unit } : null;
}

export type ListKind = 'ticket' | 'message' | 'conversation' | 'sms' | 'none';

export interface Line {
    id: string;
    at_us: number;
    value: number;
    ticket: {
        id: string;
        number: number;
        subject: string | null;
        status: string;
        priority: string;
        customer: string | null;
        merged_into: string | null;
        conversation_id: string;
    } | null;
    hidden: boolean;
    department: string | null;
    queue: string | null;
    channel: string | null;
    chat: { id: string; channel: string; customer: string | null; open: boolean } | null;
    details: { dimension: string; label: string; value: string }[];
    agent?: string | null;
    sms?: { phone: string; state: string; template: string | null; gateway: string | null } | null;
}

export interface ListPage {
    list: ListKind;
    total: number;
    capped: boolean;
    cap: number;
    agents: boolean;
    value_unit: Unit | null;
    rows: Line[];
    next: string | null;
    chosen: { dimension: string; id: string; label: string; deleted: boolean }[];
}
