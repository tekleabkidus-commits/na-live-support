import { formatBucket, formatChange, formatValue, formatWeekday, say } from '../format';
import type { ChartCopy, Grain, Head, HeatCell, Panel, Row, Series } from '../types';

// B5-A12, Doc 15 §13: one written sentence for every picture. It repeats what the server said (total, earlier total,
// difference) and picks the highest point; it works nothing out.

/** The short name of a number, and the long one where two numbers on the panel share the short one. */
export function nameOf(head: Head, all: Head[]): string {
    return all.some((other) => other.key !== head.key && other.label === head.label)
        ? head.full_label
        : head.label;
}

export function written(head: Head, value: number | null | undefined, copy: ChartCopy): string {
    return formatValue(value, head.unit, { currency: head.currency, locale: copy.locale });
}

/** "First reply time fell 12% against the earlier period, from 3m 03s to 2m 41s." */
export function trend(head: Head, all: Head[], copy: ChartCopy): string {
    const now = head.total?.value ?? null;
    const before = head.before?.value ?? null;
    const metric = nameOf(head, all);
    const values = { metric, now: written(head, now, copy), before: written(head, before, copy) };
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

function peak(series: Series[]): { series: Series; index: number; value: number } | null {
    let best: { series: Series; index: number; value: number } | null = null;
    for (const one of series) {
        one.values.forEach((value, index) => {
            if (value !== null && (best === null || value > best.value))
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
    if (panel.type === 'bar' || panel.type === 'pie')
        return ofRows(panel.rows ?? [], heads, first, copy);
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
    const top = peak(series);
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
    if (top && value !== null && rows.length > 1 && top.group[0]?.dimension !== 'opened') {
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
