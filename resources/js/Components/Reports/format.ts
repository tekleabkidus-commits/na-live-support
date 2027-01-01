import type { Bucket, ChartCopy, Delta, Grain, Range, Unit } from './types';

// B5-A10: one way to write a number, a time and a difference on every surface. Nothing here changes a value; it only
// decides how many digits a reader sees, and `exact` gives the rest.

const DAY = 86_400;

// The narrow form of the browser writes an Amharic hour and an Amharic second with the same letter, so these are ours.
const LETTERS: Record<string, { d: string; h: string; m: string; s: string; glue: string }> = {
    en: { d: 'd', h: 'h', m: 'm', s: 's', glue: '' },
    am: { d: 'ቀን', h: 'ሰዓ', m: 'ደቂ', s: 'ሰከ', glue: ' ' },
};

export interface FormatOptions {
    currency?: string;
    /** Everything the number holds, for a tooltip: "161.4 seconds", "4,812". */
    exact?: boolean;
    locale?: string;
    /** The short form of an axis: "2m", "18K". */
    axis?: boolean;
}

/** The language of the page: the document says it, and it can be said for a single call. */
export function localeOf(given?: string): string {
    const lang =
        given ?? (typeof document === 'undefined' ? 'en' : document.documentElement.lang) ?? 'en';

    return lang.toLowerCase().startsWith('am') ? 'am' : 'en';
}

const numbers = new Map<string, Intl.NumberFormat>();
function number(locale: string, options: Intl.NumberFormatOptions = {}): Intl.NumberFormat {
    const id = locale + JSON.stringify(options);
    let made = numbers.get(id);
    if (!made) {
        made = new Intl.NumberFormat(locale, { numberingSystem: 'latn', ...options });
        numbers.set(id, made);
    }
    return made;
}

export function formatNumber(value: number, locale?: string, digits = 0): string {
    return number(localeOf(locale), { maximumFractionDigits: digits }).format(value);
}

/** "41s", "2m 41s", "1h 04m", "3d 4h": the two largest parts, the second one with two digits where it would jump. */
export function formatDuration(seconds: number, locale?: string, exact = false): string {
    const lang = localeOf(locale);
    const u = LETTERS[lang] ?? LETTERS.en!;
    const sign = seconds < 0 ? '−' : '';
    const abs = Math.abs(seconds);
    const part = (value: number, letter: string, pad = false): string =>
        `${pad ? String(value).padStart(2, '0') : formatNumber(value, lang)}${u.glue}${letter}`;

    if (exact) {
        return (
            sign +
            number(lang, {
                style: 'unit',
                unit: 'second',
                unitDisplay: 'long',
                maximumFractionDigits: 2,
            }).format(abs)
        );
    }
    if (abs < 10 && !Number.isInteger(abs)) {
        return `${sign}${number(lang, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(abs)}${u.glue}${u.s}`;
    }
    const whole = Math.round(abs);
    if (whole < 60) return sign + part(whole, u.s);
    if (whole < 3600) {
        const rest = whole % 60;
        return sign + part(Math.floor(whole / 60), u.m) + (rest ? ` ${part(rest, u.s, true)}` : '');
    }
    if (whole < DAY) {
        const minutes = Math.floor((whole % 3600) / 60);
        return (
            sign +
            part(Math.floor(whole / 3600), u.h) +
            (minutes ? ` ${part(minutes, u.m, true)}` : '')
        );
    }
    const hours = Math.floor((whole % DAY) / 3600);
    return sign + part(Math.floor(whole / DAY), u.d) + (hours ? ` ${part(hours, u.h)}` : '');
}

/** One decimal, and never "100.0%" for a rate that is only close to it. */
function percent(value: number, lang: string, exact: boolean): string {
    if (exact) return `${number(lang, { maximumFractionDigits: 3 }).format(value)}%`;
    if (value === 0 || value === 100) return `${value}%`;
    const shown = value > 99.9 && value < 100 ? 99.9 : value;
    return `${number(lang, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(shown)}%`;
}

function money(value: number, lang: string, currency: string, exact: boolean): string {
    const abs = Math.abs(value);
    const digits: Intl.NumberFormatOptions = exact
        ? { maximumFractionDigits: 6 }
        : abs !== 0 && abs < 0.1
          ? { minimumSignificantDigits: 2, maximumSignificantDigits: 2 }
          : abs >= 1000
            ? { maximumFractionDigits: 0 }
            : { minimumFractionDigits: 2, maximumFractionDigits: 2 };
    return number(lang, { style: 'currency', currency, ...digits }).format(value);
}

/** Doc 15 §9: a number as a person reads it. No data is a dash, never a zero. */
/** A time that is still running: minutes are enough, and seconds only below one minute. */
export function wholeMinutes(seconds: number): number {
    const whole = Math.max(0, Math.floor(seconds));
    return whole < 60 ? whole : whole - (whole % 60);
}

export function formatValue(
    value: number | null | undefined,
    unit: Unit,
    options: FormatOptions = {},
): string {
    if (value === null || value === undefined || Number.isNaN(value)) return '—';
    const lang = localeOf(options.locale);
    const exact = options.exact === true;
    if (options.axis) return axis(value, unit, lang, options.currency);

    switch (unit) {
        case 'seconds':
            return formatDuration(value, lang, exact);
        case 'percent':
            return percent(value, lang, exact);
        case 'money':
            return money(value, lang, options.currency ?? 'ETB', exact);
        case 'score':
            return number(lang, {
                minimumFractionDigits: 1,
                maximumFractionDigits: exact ? 3 : 1,
            }).format(value);
        case 'ratio':
        case 'times':
            return number(lang, {
                minimumFractionDigits: 1,
                maximumFractionDigits: exact ? 4 : 1,
            }).format(value);
        default:
            return number(lang, { maximumFractionDigits: exact ? 3 : 1 }).format(value);
    }
}

function axis(value: number, unit: Unit, lang: string, currency?: string): string {
    if (unit === 'seconds') return formatDuration(value, lang);
    if (unit === 'percent') return `${number(lang, { maximumFractionDigits: 1 }).format(value)}%`;
    const short: Intl.NumberFormatOptions =
        Math.abs(value) >= 10_000
            ? { notation: 'compact', maximumFractionDigits: 1 }
            : { maximumFractionDigits: Math.abs(value) < 1 ? 3 : 1 };
    if (unit === 'money') {
        return number(lang, {
            style: 'currency',
            currency: currency ?? 'ETB',
            minimumFractionDigits: 0,
            ...short,
        }).format(value);
    }
    return number(lang, short).format(value);
}

/** Fills ":name" in a string of the copy. */
export function say(
    text: string | undefined,
    values: Record<string, string | number> = {},
): string {
    return (text ?? '').replace(/:([a-z_]+)/g, (all: string, name: string) =>
        name in values ? String(values[name]) : all,
    );
}

export const ARROWS = { up: '▲', down: '▼', flat: '—' } as const;

/** What stands in a delta chip: "▼ −12%", "▲ +1.4pt", "— 0%". "New" where the earlier period had nothing. */
export function formatDelta(delta: Delta | null | undefined, copy: ChartCopy): string {
    if (!delta || delta.kind === 'none') return '';
    if (delta.kind === 'new' || delta.value === null) return copy.delta_new ?? '';
    return `${ARROWS[delta.direction]} ${formatChange(delta, copy, true)}`;
}

/** The size of a change without its arrow: "12%", "1.4pt"; with `signed` also + or −. */
export function formatChange(delta: Delta, copy: ChartCopy, signed = false): string {
    if (delta.value === null) return '';
    const abs = number(localeOf(copy.locale), { maximumFractionDigits: 1 }).format(
        Math.abs(delta.value),
    );
    const sign = !signed || delta.value === 0 ? '' : delta.value > 0 ? '+' : '−';
    return `${sign}${abs}${delta.kind === 'points' ? copy.points_short : '%'}`;
}

/** The same in words, for a reader who sees neither arrow nor colour (B5-A09). */
export function deltaWords(delta: Delta | null | undefined, copy: ChartCopy): string {
    if (!delta || delta.kind === 'none') return '';
    if (delta.kind === 'new' || delta.value === null) return copy.delta_new_words ?? '';
    if (delta.direction === 'flat') return copy.delta_flat_words ?? '';
    const by =
        delta.kind === 'points'
            ? say(copy.points, {
                  value: formatChange({ ...delta, kind: 'percent' }, copy).slice(0, -1),
              })
            : formatChange(delta, copy);
    return say(copy[`delta_${delta.direction}_${delta.tone}`], { change: by });
}

// ── time: always the company's clock, never the browser's ──

const dates = new Map<string, Intl.DateTimeFormat>();
function date(locale: string, options: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
    const id = locale + JSON.stringify(options);
    let made = dates.get(id);
    if (!made) {
        made = new Intl.DateTimeFormat(locale === 'am' ? 'am' : 'en-GB', {
            calendar: 'gregory',
            numberingSystem: 'latn',
            ...options,
        });
        dates.set(id, made);
    }
    return made;
}

/** The moment a bucket stands for: "14 Jul, 14:00", "14 Jul", "14–20 Jul", "Jul 2026". */
export function formatInstant(
    iso: string,
    grain: Grain,
    timezone: string,
    locale?: string,
): string {
    const lang = localeOf(locale);
    const at = new Date(iso);
    if (Number.isNaN(at.getTime())) return iso;
    if (grain === 'month') {
        return date(lang, { timeZone: timezone, month: 'short', year: 'numeric' }).format(at);
    }
    const day = date(lang, { timeZone: timezone, day: 'numeric', month: 'short' });
    if (grain === 'hour') return `${day.format(at)}, ${clock(at, timezone)}`;
    if (grain === 'week') return range(day, at, new Date(at.getTime() + 6 * DAY * 1000));
    return day.format(at);
}

/** Under an axis there is room for one thing only: the hour, the day or the month. */
export function formatTick(
    bucket: Bucket,
    grain: Grain,
    timezone: string,
    locale?: string,
): string {
    const lang = localeOf(locale);
    const at = new Date(bucket.at);
    if (grain === 'hour') return bucket.twice ? twice(bucket, timezone) : clock(at, timezone);
    if (grain === 'month') return date(lang, { timeZone: timezone, month: 'short' }).format(at);
    return date(lang, { timeZone: timezone, day: 'numeric', month: 'short' }).format(at);
}

/** A bucket in full; the hour that comes twice keeps its letter (EC-01). */
export function formatBucket(
    bucket: Bucket,
    grain: Grain,
    timezone: string,
    locale?: string,
): string {
    if (grain !== 'hour' || !bucket.twice) return formatInstant(bucket.at, grain, timezone, locale);
    return `${formatInstant(bucket.at, 'day', timezone, locale)}, ${twice(bucket, timezone)}`;
}

function clock(at: Date, timezone: string): string {
    return date('en', {
        timeZone: timezone,
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).format(at);
}

function twice(bucket: Bucket, timezone: string): string {
    return clock(new Date(bucket.at), timezone).slice(0, 2) + (bucket.twice ?? '');
}

function range(format: Intl.DateTimeFormat, from: Date, to: Date): string {
    return format.formatRange(from, to).replace(/\s*–\s*/, '–');
}

/** "1–31 Jul 2026". Days without a time are read as days, whatever zone the browser is in. */
export function formatRange(given: Range, locale?: string, withYear = false): string {
    const from = new Date(`${given.from}T12:00:00Z`);
    const to = new Date(`${given.to}T12:00:00Z`);
    if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime()))
        return `${given.from}–${given.to}`;
    const options: Intl.DateTimeFormatOptions = { timeZone: 'UTC', day: 'numeric', month: 'short' };
    if (withYear) options.year = 'numeric';
    const format = date(localeOf(locale), options);
    if (given.from === given.to) return format.format(from);
    // Over New Year the browser would add the years by itself; where they were not asked for, the days are enough.
    if (!withYear && given.from.slice(0, 4) !== given.to.slice(0, 4))
        return `${format.format(from)}–${format.format(to)}`;
    return range(format, from, to);
}

/** A plain day: "2026-07-14" → "14 Jul". */
export function formatDay(day: string, locale?: string, withYear = false): string {
    return formatRange({ preset: '', from: day, to: day }, locale, withYear);
}

/** 1 = Monday, as the server counts. */
export function formatWeekday(
    weekday: number,
    locale?: string,
    width: 'short' | 'long' = 'short',
): string {
    // 5 January 2026 was a Monday.
    return date(localeOf(locale), { timeZone: 'UTC', weekday: width }).format(
        new Date(Date.UTC(2026, 0, 4 + weekday, 12)),
    );
}

/** "EAT": some locales only know the offset, so the first one that has a name is asked. */
export function zoneName(timezone: string, at: string | Date = new Date()): string {
    const when = typeof at === 'string' ? new Date(at) : at;
    let found = timezone;
    for (const locale of ['en-KE', 'en-GB', 'en-US', 'en-AU']) {
        try {
            const name = new Intl.DateTimeFormat(locale, {
                timeZone: timezone,
                timeZoneName: 'short',
            })
                .formatToParts(Number.isNaN(when.getTime()) ? new Date() : when)
                .find((part) => part.type === 'timeZoneName')?.value;
            if (!name) continue;
            found = name;
            if (!/^(GMT|UTC)[+-]/.test(name)) return name;
        } catch {
            return timezone;
        }
    }
    return found;
}
