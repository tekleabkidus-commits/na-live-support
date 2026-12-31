import type { Unit } from '../types';

// Where things stand on an axis. Positions only: no number that is shown comes out of this file (BR-01).

const SECONDS = [
    1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, 14_400, 21_600, 43_200, 86_400,
    172_800, 432_000, 864_000, 2_592_000, 7_776_000,
];

function step(rough: number, unit: Unit): number {
    if (unit === 'seconds' && rough >= 1) {
        return SECONDS.find((one) => one >= rough) ?? Math.ceil(rough / 2_592_000) * 2_592_000;
    }
    const power = 10 ** Math.floor(Math.log10(rough));
    const nice = [1, 2, 5, 10].find((one) => one * power >= rough * 0.999) ?? 10;
    const out = nice * power;
    return unit === 'count' || unit === 'tokens' ? Math.max(1, Math.round(out)) : out;
}

export interface Scale {
    min: number;
    max: number;
    ticks: number[];
}

/**
 * A round axis for these values. It starts at zero, unless they all lie far above it: then the shape would be a flat line
 * at the top, and the axis says where it starts.
 */
export function scaleFor(values: (number | null)[], unit: Unit, lines = 4): Scale {
    const known = values.filter((value): value is number => value !== null);
    let high = known.length ? Math.max(...known) : 1;
    let low = known.length ? Math.min(...known, high) : 0;
    if (unit === 'score') return { min: 1, max: 5, ticks: [1, 2, 3, 4, 5] };
    if (low > 0 && low < high * 0.6) low = 0;
    if (low > 0 && known.length < 3) low = 0;
    if (low < 0) high = Math.max(0, high);
    if (high === low) {
        low = Math.min(0, low);
        if (high === low) high = unit === 'percent' ? 100 : 1;
    }
    const by = step((high - low) / lines, unit);
    const min = Math.floor(low / by) * by;
    let max = Math.ceil(high / by) * by;
    if (unit === 'percent' && max > 100 && high <= 100) max = 100;
    const ticks: number[] = [];
    for (let at = min; at <= max + by / 1000; at += by) ticks.push(Number(at.toFixed(6)));
    return { min, max, ticks };
}

/** Which of `count` places get a label when only `room` of them fit; first and last are always among them. */
export function spread(count: number, room: number): number[] {
    if (count <= 0) return [];
    if (count <= room) return Array.from({ length: count }, (_, index) => index);
    const wanted = Math.max(2, room);
    const every = (count - 1) / (wanted - 1);
    return [...new Set(Array.from({ length: wanted }, (_, index) => Math.round(index * every)))];
}

/** Moves labels apart that would lie on each other, and keeps them inside top…bottom. Returns the new places in order. */
export function apart(places: number[], height: number, top: number, bottom: number): number[] {
    const order = places.map((at, index) => ({ at, index })).sort((a, b) => a.at - b.at);
    let last = top - height;
    for (const one of order) {
        one.at = Math.max(one.at, last + height);
        last = one.at;
    }
    let next = bottom + height;
    for (const one of [...order].reverse()) {
        one.at = Math.min(one.at, next - height);
        next = one.at;
    }
    const out: number[] = [];
    for (const one of order) out[one.index] = one.at;
    return out;
}
