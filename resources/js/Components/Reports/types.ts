// Doc 15: the shapes the report doors answer with (PanelReader, FormulaCard). Everything here is read, never calculated.

export type Unit =
    'count' | 'seconds' | 'percent' | 'score' | 'money' | 'ratio' | 'tokens' | 'times';
export type Grain = 'hour' | 'day' | 'week' | 'month';
export type Tone = 'good' | 'warning' | 'bad' | 'neutral';
export type Tier = 'historical' | 'realtime';
export type Side = 'value' | 'of' | 'per';

export type PanelType =
    'kpi_card' | 'line' | 'bar' | 'pie' | 'table' | 'heatmap' | 'leaderboard' | 'activity_feed';

export type PanelState =
    | 'ok'
    | 'empty'
    | 'restricted'
    | 'no_scope'
    | 'company_only'
    | 'unavailable'
    | 'needs_update'
    | 'live'
    | 'error';

/** One number: `n` says how many things it was counted from, `of` and `per` are the two halves of a rate. */
export interface Cell {
    value: number | null;
    n: number;
    of: number | null;
    per: number | null;
    /** What part of the whole this is, in per cent, where the server says so (pie). */
    share?: number | null;
}

export interface Delta {
    kind: 'percent' | 'points' | 'new' | 'none';
    value: number | null;
    direction: 'up' | 'down' | 'flat';
    tone: 'good' | 'bad' | 'neutral';
}

export interface Calendar {
    name: string;
    hours: string;
}

export interface Calendars {
    now: Calendar[];
    before: Calendar[];
    differ: boolean;
    /** Only where a recorded change lies between the two periods (EC-09, owner decision B5-S05). */
    changed: { name: string; at: string; from: string; to: string } | null;
}

export interface Formula {
    key: string;
    version: number;
    label: string;
    full_label: string;
    sentence: string;
    counts: string | null;
    aggregation: string | null;
    unit: Unit;
    clock: 'business' | 'calendar' | null;
    clock_text: string | null;
    calendars: Calendars | null;
    other_clock: { key: string; label: string | null } | null;
    excluded: string | null;
    notes: string[];
    tier: Tier;
    tier_text: string | null;
    per_agent: boolean;
    of: string | null;
    per: string | null;
    /** The one list behind a number whose second side is no list of things (room, the emptiest desk). */
    list?: string | null;
    sources: string[];
    dimensions: string[];
    companions: { key: string; label: string }[];
    replaced_by: string | null;
}

export interface SparkPoint {
    at: string | null;
    value: number | null;
}

/** A metric as a panel shows it. In a `live` panel the numbers are missing until the live floor fills them in. */
export interface Head {
    key: string;
    label: string;
    full_label: string;
    unit: Unit;
    better: 'up' | 'down' | 'none';
    tier: Tier;
    aggregation: string;
    clock: 'business' | 'calendar' | null;
    /** Money that was spent: marked, because not everybody may see a report (SEC-06). */
    spend?: boolean;
    /** How much there is at a moment (open work), not how much came in: a running day is then no smaller than a whole one. */
    level?: boolean;
    formula: Formula;
    currency?: string;
    other_currencies?: { currency: string; amount: number }[];
    total?: Cell;
    before?: Cell | null;
    delta?: Delta | null;
    spark?: SparkPoint[];
    /** A live number only: the line under it, and whether it is an alarm (LiveTier::note). */
    note?: string;
    alarm?: 'warning' | 'bad';
}

export interface Bucket {
    at: string;
    /** The hour that comes twice when the clock goes back (EC-01). */
    twice?: 'a' | 'b';
    /** It is not over yet: what stands here is what happened so far. */
    partial?: boolean;
}

export interface Series {
    id: string;
    label: string;
    metric: string;
    values: (number | null)[];
    counts: number[];
    earlier?: boolean;
    group?: string;
    deleted?: boolean;
}

export interface GroupValue {
    dimension: string;
    id: string | null;
    label: string;
    deleted: boolean;
}

export interface Row {
    group: GroupValue[];
    cells: Record<string, (Cell & { delta?: Delta | null }) | undefined>;
    /** A ranking only: the leading number over the range. */
    spark?: SparkPoint[];
}

export interface HeatCell {
    weekday: number;
    hour: number;
    value: number | null;
    n: number;
}

export interface Range {
    preset: string;
    /** First and last day, both included, in the company's time zone: "2026-07-01". */
    from: string;
    to: string;
}

export interface TargetBand {
    upto: number | null;
    tone: Tone;
    text: string;
}

export interface PanelOptions {
    targets?: TargetBand[];
    limit?: number;
    stacked?: boolean;
    sort?: string;
    draw?: 'strip' | 'steps';
}

export interface Fault {
    code: string;
    metric?: string;
    dimension?: string;
    needs?: string[];
    text: string;
}

/** One line of an activity feed. The words come from the live floor, ready to read. */
export interface FeedEntry {
    id: string;
    at: string;
    tone: Tone;
    title: string;
    text: string;
    href?: string | null;
    action?: string | null;
}

export interface Panel {
    type: PanelType;
    by: string[];
    title?: string | null;
    options: PanelOptions;
    state: PanelState;
    /** The numbers that a refused panel would have shown. */
    named?: string[];

    tier?: Tier;
    grain?: Grain;
    range?: Range;
    before?: Range | null;
    gone?: { dimension: string; label: string }[];
    metrics?: Head[];

    // line
    buckets?: Bucket[];
    series?: Series[];
    more?: number;
    // bar, pie, table, leaderboard
    rows?: Row[];
    count?: number;
    sorted_by?: string;
    /** pie: what the parts too small to draw come to together. */
    rest?: Cell;
    // heatmap
    cells?: HeatCell[];
    // activity feed, filled in by whoever holds the live door
    feed?: FeedEntry[];
    // the states that carry a detail
    dimension?: string;
    faults?: Fault[];
    keys?: string[];
}

/** A click on a number: which one, which half, and the slice it stood in (FR-08, BR-06). */
export interface Drill {
    metric: string;
    side: Side;
    group?: Record<string, string | null>;
    at?: string;
}

/** The strings of lang/{en,am}/reports_charts.php. */
export type ChartCopy = Record<string, string>;
