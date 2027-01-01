// What the page about configuration files works with (B6-S15).
export interface Counts {
    ticked: number;
    applied: number;
    failed: number;
    waiting: number;
    unticked: number;
    ready: number;
    look: number;
    same: number;
    blocked: number;
}
export interface Transfer {
    id: string;
    kind: 'export' | 'import';
    state: 'downloaded' | 'reviewing' | 'running' | 'stopped' | 'finished' | 'discarded';
    file: string;
    source: string;
    /** The file was made in another workspace. */
    other: boolean;
    by: string;
    at: string;
    /** The change that waits for a second person, if there is one. */
    waits: string | null;
    counts: Counts;
}
export interface Line {
    id: string;
    key: string;
    label: string;
    now: string;
    incoming: string;
    verdict: 'ready' | 'look' | 'same' | 'blocked';
    why: string | null;
    ticked: boolean;
    outcome: 'applied' | 'failed' | null;
    error: string | null;
    audit: string | null;
}
export interface Group {
    group: string;
    label: string;
    rows: Line[];
}
export interface List {
    transfer: Transfer;
    groups: Group[];
}
export const canTick = (row: Line): boolean => row.verdict === 'ready' || row.verdict === 'look';
