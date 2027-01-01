// Doc 17 section 14: "3 hours ago" for a day, then the date and time; always with the UTC time
// at hand, because the seals and exports speak UTC.
const DAY = 24 * 60 * 60 * 1000;

const lang = (): string => document.documentElement.lang || 'en';

export function utc(at: string): string {
    return at.replace('T', ' ').replace(/(\.\d+)?Z$/, '');
}

export function absolute(at: string, timezone?: string): string {
    return new Intl.DateTimeFormat(lang(), {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: timezone,
    }).format(new Date(at));
}

export function when(at: string, timezone?: string, now: number = Date.now()): string {
    const age = now - new Date(at).getTime();
    if (age >= DAY || age < -60_000) return absolute(at, timezone);
    const say = new Intl.RelativeTimeFormat(lang(), { numeric: 'auto' });
    const minutes = Math.floor(Math.max(0, age) / 60_000);
    return minutes < 60
        ? say.format(-minutes, 'minute')
        : say.format(-Math.floor(minutes / 60), 'hour');
}

/** A UTC day ("2026-11-18") in words. */
export function day(value: string): string {
    return new Intl.DateTimeFormat(lang(), { dateStyle: 'medium', timeZone: 'UTC' }).format(
        new Date(value + 'T00:00:00Z'),
    );
}

export function shiftDay(value: string, days: number): string {
    return new Date(new Date(value + 'T00:00:00Z').getTime() + days * DAY)
        .toISOString()
        .slice(0, 10);
}
