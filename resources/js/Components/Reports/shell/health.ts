import { formatDay, zoneName } from '../format';
import type { Say } from './words';

/** How far the numbers can be trusted right now (App\Domain\Reports\Store\ReportHealth). */
export interface Health {
    state: 'verified' | 'drift' | 'renewing' | 'unchecked';
    checked_at_us: number | null;
    clean_at_us: number | null;
    families: string[];
    lag_seconds: number;
    lagging: boolean;
    renewing: { since_us: number; percent: number } | null;
    as_of_us: number | null;
}

const dayIn = (at: Date, timezone: string): string =>
    new Intl.DateTimeFormat('en-CA', {
        timeZone: timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(at);

const clockIn = (at: Date, timezone: string): string =>
    new Intl.DateTimeFormat('en-GB', {
        timeZone: timezone,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(at);

/** "today, 04:00" · "yesterday, 04:00" · "28 Jul, 04:00" — on the company's clock. */
export function moment(us: number, timezone: string, say: Say): string {
    const at = new Date(us / 1000);
    const time = clockIn(at, timezone);
    const day = dayIn(at, timezone);
    const now = Date.now();
    if (day === dayIn(new Date(now), timezone)) return say('badge.today', { time });
    if (day === dayIn(new Date(now - 86_400_000), timezone))
        return say('badge.yesterday', { time });
    return `${formatDay(day)}, ${time}`;
}

/** "31 Dec 2026, 09:14 EAT", for the stamp of a printout. */
export function stamp(at: Date, timezone: string): string {
    return `${formatDay(dayIn(at, timezone), undefined, true)}, ${clockIn(at, timezone)} ${zoneName(timezone, at)}`;
}
