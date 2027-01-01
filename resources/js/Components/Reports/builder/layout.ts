import type { Place, Widget } from './types';

// The 12-column grid. Dragging, the arrow buttons and the phone list all go through these functions, so a board made
// one way opens the same everywhere (B5-H14, B5-H15). Widgets fall upwards: the board has no holes above a widget.

export const COLUMNS = 12;

export function overlap(a: Place, b: Place): boolean {
    return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
}

/** Row by row, then from the start of the line: the order in which a board is read. */
export function reading<T extends Place>(widgets: readonly T[]): T[] {
    return [...widgets].sort((a, b) => a.y - b.y || a.x - b.x);
}

/** Lets every widget fall up to the first row where it fits. `lead` goes first where two want the same place. */
export function settle<T extends Place & { id: string }>(
    widgets: readonly T[],
    lead?: string,
): T[] {
    const order = [...widgets].sort(
        (a, b) => a.y - b.y || Number(b.id === lead) - Number(a.id === lead) || a.x - b.x,
    );
    const placed: T[] = [];
    for (const widget of order) {
        const here = { ...widget, y: 0 };
        while (placed.some((other) => overlap(here, other))) here.y++;
        placed.push(here);
    }
    return widgets.map((widget) => placed.find((one) => one.id === widget.id) ?? widget);
}

const inside = (value: number, least: number, most: number): number =>
    Math.max(least, Math.min(most, value));

/** Puts one widget to a new place and makes room for it. */
export function put(
    widgets: readonly Widget[],
    id: string,
    to: Partial<Place>,
    min: [number, number],
): Widget[] {
    return settle(
        widgets.map((widget) => {
            if (widget.id !== id) return widget;
            const w = inside(to.w ?? widget.w, min[0], COLUMNS);
            const h = inside(to.h ?? widget.h, min[1], 16);
            const x = inside(to.x ?? widget.x, 0, COLUMNS - w);
            return { ...widget, x, w, h, y: Math.max(0, to.y ?? widget.y) };
        }),
        id,
    );
}

/** Several numbers on one card need room for each; the card grows by itself and never shrinks by itself. */
export function grow(widgets: readonly Widget[], id: string): Widget[] {
    const widget = widgets.find((one) => one.id === id);
    const many = widget?.spec.type === 'kpi_card' ? widget.spec.metrics.length : 1;
    if (!widget || many < 2) return [...widgets];
    const w = Math.max(widget.w, Math.min(COLUMNS, 3 * many));
    const h = Math.max(widget.h, 4);
    return w === widget.w && h === widget.h ? [...widgets] : put(widgets, id, { w, h }, [2, 2]);
}

/** One step up or down: past the nearest widget that stands in the same columns. */
export function step(widgets: readonly Widget[], id: string, direction: -1 | 1): Widget[] {
    const me = widgets.find((widget) => widget.id === id);
    if (!me) return [...widgets];
    const near = reading(widgets).filter(
        (other) =>
            other.id !== id &&
            other.x < me.x + me.w &&
            me.x < other.x + other.w &&
            (direction === 1 ? other.y >= me.y + me.h : other.y + other.h <= me.y),
    );
    if (direction === 1) {
        const next = near[0];
        if (!next) return [...widgets];
        // it stands above me now, so it falls into my place and I land under it
        return settle(widgets.map((w) => (w.id === id ? { ...w, y: next.y + next.h } : w)));
    }
    const next = near[near.length - 1];
    if (!next) return [...widgets];
    return settle(
        widgets.map((w) => (w.id === id ? { ...w, y: next.y } : w)),
        id,
    );
}

export function canStep(widgets: readonly Widget[], id: string, direction: -1 | 1): boolean {
    const at = (list: readonly Widget[]): number => list.find((w) => w.id === id)?.y ?? 0;
    return at(step(widgets, id, direction)) !== at(widgets);
}

/** The phone's list: the new reading order, laid out line by line with the widths the widgets have. */
export function reorder(widgets: readonly Widget[], id: string, direction: -1 | 1): Widget[] {
    const order = reading(widgets);
    const from = order.findIndex((widget) => widget.id === id);
    const to = from + direction;
    const mine = order[from];
    const other = order[to];
    if (!mine || !other) return [...widgets];
    order[from] = other;
    order[to] = mine;
    let x = 0;
    let y = 0;
    let tallest = 0;
    const flowing = order.map((widget) => {
        if (x + widget.w > COLUMNS) {
            x = 0;
            y += tallest;
            tallest = 0;
        }
        const here = { ...widget, x, y };
        x += widget.w;
        tallest = Math.max(tallest, widget.h);
        return here;
    });
    return settle(flowing);
}

/** The first place that is free for a widget of this size. */
export function freePlace(widgets: readonly Widget[], w: number, h: number): Place {
    for (let y = 0; ; y++) {
        for (let x = 0; x + w <= COLUMNS; x++) {
            const place = { x, y, w, h };
            if (!widgets.some((other) => overlap(place, other))) return place;
        }
    }
}

export function rowsOf(widgets: readonly Place[]): number {
    return widgets.reduce((most, widget) => Math.max(most, widget.y + widget.h), 0);
}

export interface Changes {
    added: number;
    removed: number;
    moved: number;
    changed: number;
}

/** What is different from the saved board, for the question before leaving (B5-H13). */
export function changes(now: readonly Widget[], saved: readonly Widget[]): Changes {
    const before = new Map(saved.map((widget) => [widget.id, widget]));
    const out: Changes = { added: 0, removed: 0, moved: 0, changed: 0 };
    for (const widget of now) {
        const old = before.get(widget.id);
        if (!old) {
            out.added++;
            continue;
        }
        before.delete(widget.id);
        if (old.x !== widget.x || old.y !== widget.y || old.w !== widget.w || old.h !== widget.h)
            out.moved++;
        if (JSON.stringify(plain(old.spec)) !== JSON.stringify(plain(widget.spec))) out.changed++;
    }
    out.removed = before.size;
    return out;
}

/** The same content is the same text, whatever order its parts were written in; an empty part is no part. */
export function plain(value: unknown): unknown {
    if (Array.isArray(value)) return value.map(plain);
    if (typeof value !== 'object' || value === null) return value;
    return Object.fromEntries(
        Object.entries(value)
            .filter(
                ([key, part]) =>
                    part !== null &&
                    part !== undefined &&
                    part !== '' &&
                    !(key === 'compare' && part === 'none') &&
                    !(typeof part === 'object' && Object.keys(part as object).length === 0),
            )
            .sort(([a], [b]) => (a < b ? -1 : 1))
            .map(([key, part]) => [key, plain(part)]),
    );
}
