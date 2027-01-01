// What the export and schedule doors answer (App\Domain\Reports\Exports\ExportList, Schedules\ScheduleList), and the one
// watcher that asks how far a file is. All words and times come finished from the server.
import './exports.css';
import { onBeforeUnmount, ref, type Ref } from 'vue';
import { knock, wasStopped } from '../shell/doors';
import type { Chosen } from '../shell/ask';
import type { Say } from '../shell/words';

export type Format = 'pdf' | 'xlsx' | 'csv';
export const FORMATS: Format[] = ['pdf', 'xlsx', 'csv'];

export type Target =
    | { kind: 'report' | 'dashboard'; key: string }
    | { kind: 'list'; key: string; side?: 'value' | 'of' | 'per' };

export interface ExportItem {
    id: string;
    title: string;
    name: string;
    format: Format;
    state: 'queued' | 'running' | 'done' | 'failed' | 'refused' | 'canceled';
    chips: string[];
    mine: boolean;
    schedule: string | null;
    progress: number;
    step: string | null;
    left: string | null;
    asked: string;
    until: string | null;
    there: boolean;
    size: string | null;
    rows: number | null;
    skipped: { title: string; text: string }[];
    reference: string;
    why: string | null;
    without_people: boolean;
    may_retry: boolean;
    /** Made when its reader was allowed to see more than today. */
    narrowed: boolean;
}

export interface Preview {
    title: string;
    chips: string[];
    business_hours: boolean;
    scope: string;
    left_out: { title: string; reason: 'live' | 'restricted' | 'needs_update' }[];
    pdf_rows: number | null;
}

export interface Recipient {
    kind: 'user' | 'role';
    id: string;
    name: string;
    people?: number;
    may?: boolean;
    /** What this person normally sees, where it differs from the owner's view. */
    sees?: string | null;
}

export interface Schedule {
    id: string;
    name: string;
    target: { kind: string; key: string } | null;
    title: string;
    what: string;
    ask: { preset: string; from?: string; to?: string; compare: string; filters?: unknown };
    chosen: Omit<Chosen, 'deleted'>[];
    format: Format;
    cadence: 'daily' | 'weekly' | 'monthly';
    time: string;
    day: number | null;
    when: string;
    next: string | null;
    /** The same moment, written with the company's offset. */
    next_at: string | null;
    recipients: Recipient[];
    recipients_text: string;
    owner: string;
    mine: boolean;
    scope: string;
    state: 'active' | 'paused';
    paused: {
        reason: string;
        text: string;
        fixes: string[];
        instead: string | null;
        dashboard: string | null;
    } | null;
    last: 'delivered' | 'failed' | 'missed' | null;
}

export interface Run {
    id: string;
    day: string;
    time: string;
    outcome: 'running' | 'delivered' | 'failed' | 'missed';
    why: string | null;
    recipients: string | null;
    names?: string[];
    left_out: string[];
    may_send: boolean;
}

/**
 * §14: a schedule keeps the company's clock. Somebody who reads it elsewhere is told what that is on their own: "06:00",
 * with the weekday where it is another day there. Null where both clocks say the same.
 */
export function yourTime(at: string | null, say: Say): string | null {
    const wall = /T(\d\d:\d\d)/.exec(at ?? '')?.[1];
    const mine = new Date(at ?? '');
    if (at === null || wall === undefined || Number.isNaN(mine.getTime())) return null;
    const two = (n: number): string => String(n).padStart(2, '0');
    const time = `${two(mine.getHours())}:${two(mine.getMinutes())}`;
    const otherDay = two(mine.getDate()) !== at.slice(8, 10);
    if (time === wall && !otherDay) return null;
    const day = say(`weekday.${mine.getDay() === 0 ? 7 : mine.getDay()}`);
    return say('schedules.your_time', { time: otherDay ? `${day} ${time}` : time });
}

export const unfinished = (one: ExportItem): boolean =>
    one.state === 'queued' || one.state === 'running';

export const fileOf = (one: ExportItem): string => `/reports/exports/${one.id}/file`;

/**
 * Asks for the list as long as something in it is not finished: every second and a half at first, more slowly later.
 * A tab that nobody looks at does not ask.
 */
export function useExports(start: ExportItem[] = []): {
    list: Ref<ExportItem[]>;
    lost: Ref<boolean>;
    put: (one: ExportItem) => void;
    refresh: () => Promise<void>;
} {
    const list = ref<ExportItem[]>(start) as Ref<ExportItem[]>;
    const lost = ref(false);
    let timer: ReturnType<typeof setTimeout> | undefined;
    let stop: AbortController | null = null;
    let asked = 0;

    function plan(): void {
        clearTimeout(timer);
        if (list.value.some(unfinished))
            timer = setTimeout(() => void refresh(), asked < 40 ? 1500 : 5000);
    }
    async function refresh(): Promise<void> {
        if (document.hidden) return; // comes back with the tab
        stop?.abort();
        stop = new AbortController();
        asked++;
        try {
            list.value = (
                await knock<{ exports: ExportItem[] }>('/reports/exports/list', {
                    signal: stop.signal,
                })
            ).exports;
            lost.value = false;
        } catch (error) {
            if (wasStopped(error)) return;
            lost.value = true;
        }
        plan();
    }
    function put(one: ExportItem): void {
        const at = list.value.findIndex((other) => other.id === one.id);
        if (at === -1) list.value = [one, ...list.value];
        else list.value = list.value.map((other) => (other.id === one.id ? one : other));
        asked = 0;
        plan();
    }
    const onShow = (): void => {
        if (!document.hidden && list.value.some(unfinished)) void refresh();
    };
    document.addEventListener('visibilitychange', onShow);
    onBeforeUnmount(() => {
        document.removeEventListener('visibilitychange', onShow);
        clearTimeout(timer);
        stop?.abort();
    });
    plan();

    return { list, lost, put, refresh };
}
