// What a person asks a report for: a range, a period to compare with, filters. The same words in the address, at every
// door and in what is kept for tomorrow (App\Domain\Reports\Query\ReportAsk).
import type { Range } from '../types';

export type Compare = 'none' | 'previous' | 'year';
export type Filters = Record<string, string[]>;
export interface Ask extends Range {
    compare: Compare;
    filters: Filters;
}

/** One chosen value with its name; `deleted` = the thing was removed since (EC-11). */
export interface Chosen {
    dimension: string;
    id: string;
    label: string;
    deleted: boolean;
}

/** How a fresh report opens; Reset goes back to it. */
export const DEFAULT_PRESET = 'last_30_days';

/** From the server an empty set of filters arrives as [] or {}. */
export function readAsk(given: Omit<Ask, 'filters'> & { filters?: unknown }): Ask {
    const filters: Filters = {};
    if (typeof given.filters === 'object' && given.filters !== null) {
        for (const [name, values] of Object.entries(given.filters)) {
            if (Array.isArray(values) && values.length > 0) filters[name] = values.map(String);
        }
    }
    return {
        preset: given.preset,
        from: given.from,
        to: given.to,
        compare: given.compare ?? 'none',
        filters,
    };
}

/** A moving range travels by its name, a fixed one by its days. */
export function askBody(ask: Ask): Record<string, unknown> {
    return {
        preset: ask.preset,
        ...(ask.preset === 'custom' ? { from: ask.from, to: ask.to } : {}),
        compare: ask.compare,
        filters: ask.filters,
    };
}

export function askQuery(ask: Ask, more: Record<string, string> = {}): string {
    const query = new URLSearchParams();
    query.set('preset', ask.preset);
    if (ask.preset === 'custom') {
        query.set('from', ask.from);
        query.set('to', ask.to);
    }
    query.set('compare', ask.compare);
    for (const [name, values] of Object.entries(ask.filters)) {
        for (const value of values) query.append(`filters[${name}][]`, value);
    }
    for (const [name, value] of Object.entries(more)) query.set(name, value);
    // Square brackets are legal in a query; written out they keep a shared link readable.
    return query.toString().replaceAll('%5B', '[').replaceAll('%5D', ']');
}

/** The narrower of two sets of filters: what stands in both, and nothing at all where they exclude each other. */
export function narrow(filters: Filters, more: Filters): Filters {
    const out: Filters = { ...filters };
    for (const [name, values] of Object.entries(more)) {
        const both = out[name]?.filter((value) => values.includes(value)) ?? values;
        out[name] = both.length > 0 ? both : ['—'];
    }
    return out;
}
