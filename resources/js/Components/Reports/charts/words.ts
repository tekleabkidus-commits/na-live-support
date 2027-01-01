import { formatBucket, formatChange, formatValue, formatWeekday, say } from '../format';
import type { ChartCopy, Grain, Head, HeatCell, Panel, Row, Series } from '../types';

// B5-A12, Doc 15 §13: one written sentence for every picture. It repeats what the server said (total, earlier total,
// difference) and picks the highest point; it works nothing out.

/** The parts of a long name that tell it from the others with the same short name: "median" and "90th percentile". */
function apartBy(head: Head, all: Head[]): string[] {
    const alike = all.filter((other) => other.key !== head.key && other.label === head.label);
    const parts = head.full_label.split(' · ').slice(1);
    // Nine of ten is not what anybody expects behind a plain name, so it is said even where nothing else shares it.
    if (alike.length === 0) return head.aggregation === 'p90' ? parts.slice(0, 1) : [];
    const own = parts.filter((part) =>
        alike.some((other) => !other.full_label.split(' · ').includes(part)),
    );
    return own.length > 0 ? own : parts;
}

/** The short name of a number, with what tells it apart where two numbers on the panel share the short one. */
export function nameOf(head: Head, all: Head[]): string {
    return [head.label, ...apartBy(head, all)].join(' · ');
}

/** The same at the end of a line, where there is room for a word or two and the heading says the rest. */
export function endNameOf(head: Head, all: Head[]): string {
    const own = apartBy(head, all);
    return own.length > 0 && all.every((other) => other.label === head.label)
        ? own.join(' · ')
        : nameOf(head, all);
}

export function written(head: Head, value: number | null | undefined, copy: ChartCopy): string {
    return formatValue(value, head.unit, { currency: head.currency, locale: copy.locale });
}

/** "First reply time fell 12% against the earlier period, from 3m 03s to 2m 41s." */
export function trend(head: Head, all: Head[], copy: ChartCopy): string {
    const now = head.total?.value ?? null;
    const before = head.before?.value ?? null;
    const metric = nameOf(head, all);
    // Two values that look the same and differ are written out: "from 3.96 to 4.04", never "from 4.0 to 4.0".
    const close =
        now !== before && written(head, now, copy) === written(head, before, copy) && !!head.delta;
    const write = (value: number | null): string =>
        close && value !== null
            ? formatValue(value, head.unit, {
                  currency: head.currency,
                  locale: copy.locale,
                  exact: true,
              })
            : written(head, value, copy);
    const values = { metric, now: write(now), before: write(before) };
    if (now === null) return before === null ? '' : say(copy.sum_gone, values);
    if (head.before === null || head.before === undefined || !head.delta)
        return say(copy.sum_now, values);
    const delta = head.delta;
    if (before === null || delta.kind === 'new' || delta.value === null)
        return say(copy.sum_new, values);
    if (delta.direction === 'flat') return say(copy.sum_flat, values);
    const change =
        delta.kind === 'points'
            ? say(copy.points, {
                  value: formatChange({ ...delta, kind: 'percent' }, copy).slice(0, -1),
              })
            : formatChange(delta, copy);
    return say(copy[`sum_${delta.direction}`], { ...values, change });
}

/** The highest point; a step that is still running has not reached its height and is left out (`until`). */
function peak(
    series: Series[],
    until = Number.POSITIVE_INFINITY,
): { series: Series; index: number; value: number } | null {
    let best: { series: Series; index: number; value: number } | null = null;
    for (const one of series) {
        one.values.forEach((value, index) => {
            if (index < until && value !== null && (best === null || value > best.value))
                best = { series: one, index, value };
        });
    }
    return best;
}

export function summaryOf(panel: Panel, copy: ChartCopy, timezone: string): string {
    const heads = panel.metrics ?? [];
    const first = heads[0];
    if (!first) return '';

    if (panel.type === 'line') return ofLine(panel, heads, first, copy, timezone);
    if (panel.type === 'heatmap') return ofHeat(panel.cells ?? [], first, copy);
    if (panel.type === 'bar' || panel.type === 'pie') {
        // Steps have an order of their own; which rate among them is highest says nothing.
        return panel.options.draw === 'steps' && first.unit === 'percent'
            ? trend(first, heads, copy)
            : ofRows(panel.rows ?? [], heads, first, copy);
    }
    return '';
}

function ofLine(
    panel: Panel,
    heads: Head[],
    first: Head,
    copy: ChartCopy,
    timezone: string,
): string {
    const grain: Grain = panel.grain ?? 'day';
    const series = (panel.series ?? []).filter((one) => !one.earlier);
    const running = panel.buckets?.findIndex((one) => one.partial) ?? -1;
    const top = peak(series, running > 0 && !first.level ? running : undefined);
    const when = (index: number): string => {
        const bucket = panel.buckets?.[index];
        return bucket ? formatBucket(bucket, grain, timezone, copy.locale) : '';
    };
    if (panel.by.length > 0) {
        return top
            ? say(copy.sum_series, {
                  name: top.series.label,
                  value: written(first, top.value, copy),
                  when: when(top.index),
              })
            : '';
    }
    const said = heads.map((head) => trend(head, heads, copy)).filter(Boolean);
    if (heads.length === 1 && top) {
        said.push(
            say(copy.sum_peak, { value: written(first, top.value, copy), when: when(top.index) }),
        );
    }
    return said.join(' ');
}

function ofRows(rows: Row[], heads: Head[], first: Head, copy: ChartCopy): string {
    const top = rows.reduce<Row | null>((best, row) => {
        const value = row.cells[first.key]?.value ?? null;
        const beaten = best?.cells[first.key]?.value ?? null;
        return value !== null && (beaten === null || value > beaten) ? row : best;
    }, null);
    const said = [trend(first, heads, copy)];
    const value = top?.cells[first.key]?.value ?? null;
    const ahead = rows.filter((row) => row.cells[first.key]?.value === value).length === 1;
    if (top && value !== null && rows.length > 1 && ahead && top.group[0]?.dimension !== 'opened') {
        const whole = first.unit === 'count' ? (first.total?.value ?? null) : null;
        said.push(
            say(whole === null ? copy.sum_first : copy.sum_first_of, {
                name: top.group.map((one) => one.label).join(' · '),
                value: written(first, value, copy),
                total: written(first, whole, copy),
            }),
        );
    }
    return said.filter(Boolean).join(' ');
}

function ofHeat(cells: HeatCell[], head: Head, copy: ChartCopy): string {
    const top = cells.reduce<HeatCell | null>(
        (best, cell) =>
            cell.value !== null && (best === null || cell.value > (best.value ?? 0)) ? cell : best,
        null,
    );
    if (!top) return '';
    return say(copy.sum_heat, {
        day: formatWeekday(top.weekday, copy.locale, 'long'),
        hour: hourSpan(top.hour),
        value: written(head, top.value, copy),
    });
}

/** "16:00–17:00" */
export function hourSpan(hour: number): string {
    const two = (value: number): string => `${String(value).padStart(2, '0')}:00`;
    return `${two(hour)}–${two(hour + 1)}`;
}

/** The name of a dimension above a column, and the word for many of it in "Showing 6 of 9 queues". */
export function dimensionName(
    dimension: string | undefined,
    copy: ChartCopy,
    many = false,
): string {
    if (!dimension) return '';
    return copy[`${many ? 'dims' : 'dim'}_${dimension}`] ?? '';
}
