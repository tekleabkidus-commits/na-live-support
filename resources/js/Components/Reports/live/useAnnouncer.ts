// Doc 15 §13 (B5-B09): what a screen reader hears of a floor that never stands still.
//
//   new alerts     politely, together, once every five seconds: "3 new alerts. Most urgent: …"
//   missed targets at once
//   a time running out (a temporary helper, a reply window)  at 60, 10 and 1 minutes and at the end
//   numbers        never: they change all the time
//   the connection once when it goes and once when it is back
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { AlertRow, Floor } from './types';

const BATCH_MS = 5_000;
const MARKS = [60, 10, 1, 0];

export type Deadline = { id: string; until: number; words: (left: number | null) => string };

export function useAnnouncer(options: {
    batch: (count: number, first: string) => string;
    deadlines: () => Deadline[];
    now: () => number;
}) {
    const polite = ref('');
    const urgent = ref('');
    const known = new Set<string>();
    const passed = new Map<string, number>();
    let waiting: AlertRow[] = [];
    let batch: ReturnType<typeof setTimeout> | null = null;
    let clock: ReturnType<typeof setInterval> | null = null;

    // The same sentence twice is spoken once unless the text changes: a no-break space makes it another one.
    const put = (box: typeof polite, text: string): void => {
        box.value = box.value === text ? `${text}\u00a0` : text;
    };
    const words = (alert: AlertRow): string => `${alert.title}. ${alert.text}`;

    function flush(): void {
        batch = null;
        const first = [...waiting].sort((a, b) => a.urgency - b.urgency)[0];
        if (first) put(polite, options.batch(waiting.length, words(first)));
        waiting = [];
    }

    function hear(floor: Floor, before: Floor | null): void {
        for (const alert of floor.alerts ?? []) {
            if (known.has(alert.id)) continue;
            known.add(alert.id);
            // The first picture is read by the person, not told by us; what is over needs no voice.
            if (before === null || alert.over) continue;
            if (alert.kind === 'sla_breached') put(urgent, words(alert));
            else waiting.push(alert);
        }
        if (waiting.length > 0) batch ??= setTimeout(flush, BATCH_MS);
    }

    function count(): void {
        const now = options.now();
        for (const one of options.deadlines()) {
            const left = Math.ceil((one.until - now) / 60_000);
            const mark = [...MARKS].reverse().find((minutes) => left <= minutes);
            const last = passed.get(one.id);
            if (mark === undefined) {
                passed.set(one.id, Infinity);
                continue;
            }
            // Seen for the first time in the middle of a stretch: nothing was crossed yet.
            if (last !== undefined && mark < last) put(polite, one.words(mark === 0 ? null : mark));
            passed.set(one.id, mark);
        }
    }

    onMounted(() => (clock = setInterval(count, 1_000)));
    onBeforeUnmount(() => {
        if (batch !== null) clearTimeout(batch);
        if (clock !== null) clearInterval(clock);
    });

    return { polite, urgent, hear, say: (text: string): void => put(polite, text) };
}
