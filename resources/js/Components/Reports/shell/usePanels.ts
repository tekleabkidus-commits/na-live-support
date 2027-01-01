// The numbers of a report page. The page stands before them: the key figures come together, every other panel by itself,
// so a slow or broken one keeps nobody waiting (FS-05). A changed question drops the answers of the old one at once:
// a figure under the wrong filters is worse than an empty place.
import { computed, onBeforeUnmount, ref, type Ref } from 'vue';
import type { Grain, Panel, PanelType, Range } from '../types';
import { askBody, askQuery, type Ask } from './ask';
import { DoorError, knock, wasStopped } from './doors';
import type { Health } from './health';

export interface Spec {
    role?: 'primary' | 'breakdown' | 'extra' | 'triad';
    type: PanelType;
    metrics: string[];
    by?: string[];
    options?: Record<string, unknown>;
    /** The names of its numbers, so that a card that could not be read says which one it is. */
    named?: string[];
}
export type Clock = 'business' | 'calendar';

interface Answer {
    panels: Record<string, Panel | undefined>;
    ask: Range;
    grain: Grain;
    before: Range | null;
    health: Health;
}

export function usePanels(options: {
    family: string;
    kpis: Record<string, Spec>;
    panels: Record<string, Spec>;
    ask: Ref<Ask>;
    clock: Ref<Clock>;
    health: Health;
}): {
    panels: Ref<Record<string, Panel | null>>;
    failed: Ref<Record<string, boolean>>;
    range: Ref<Range>;
    before: Ref<Range | null>;
    grain: Ref<Grain | null>;
    health: Ref<Health>;
    refused: Ref<string>;
    signedOut: Ref<boolean>;
    twoClocks: Ref<boolean>;
    load: () => void;
    retry: (name: string) => void;
} {
    const { family, ask, clock } = options;
    const names = [...Object.keys(options.kpis), ...Object.keys(options.panels)];
    const none = <T>(value: T): Record<string, T> =>
        Object.fromEntries(names.map((name) => [name, value]));

    const panels = ref<Record<string, Panel | null>>(none(null)) as Ref<
        Record<string, Panel | null>
    >;
    const failed = ref<Record<string, boolean>>(none(false));
    const range = ref<Range>({ preset: ask.value.preset, from: ask.value.from, to: ask.value.to });
    const before = ref<Range | null>(null);
    const grain = ref<Grain | null>(null);
    const health = ref(options.health);
    const refused = ref('');
    const signedOut = ref(false);

    /** A number and its twin on the other clock, learned from the answers (Formula.other_clock). */
    const twins = ref<Record<string, string>>({});
    const mayHaveTwo = [...Object.values(options.kpis), ...Object.values(options.panels)].some(
        (one) => one.metrics.some((metric) => metric.includes('_bh.')),
    ); // known before the first answer, so the filter bar does not grow when it comes
    const twoClocks = computed(() => mayHaveTwo || Object.keys(twins.value).length > 0);

    let stop: AbortController | null = null;

    function learn(panel: Panel): void {
        for (const head of panel.metrics ?? []) {
            const other = head.formula.other_clock?.key;
            if (!other || !head.clock) continue;
            const [business, calendar] =
                head.clock === 'business' ? [head.key, other] : [other, head.key];
            twins.value[business] = calendar;
        }
    }

    /** The same panel on the 24-hour clock: another number with its own name, never another value under the old one (F07). */
    async function onOtherClock(name: string, signal: AbortSignal): Promise<Panel | null> {
        const spec = options.kpis[name] ?? options.panels[name];
        if (!spec?.metrics.some((metric) => twins.value[metric])) return null;
        const answer = await knock<{ panel: Panel }>('/reports/data/panel', {
            method: 'POST',
            body: {
                spec: {
                    ...spec,
                    metrics: spec.metrics.map((metric) => twins.value[metric] ?? metric),
                    compare: ask.value.compare,
                },
                ask: askBody(ask.value),
            },
            signal,
        });
        return answer.panel;
    }

    async function read(some: string[], signal: AbortSignal): Promise<void> {
        for (const name of some) {
            panels.value[name] = null;
            failed.value[name] = false;
        }
        try {
            const answer = await knock<Answer>(
                `/reports/${family}/panels?panels=${encodeURIComponent(some.join(','))}&${askQuery(ask.value)}`,
                { signal },
            );
            range.value = { preset: answer.ask.preset, from: answer.ask.from, to: answer.ask.to };
            before.value = answer.before;
            grain.value = answer.grain;
            health.value = answer.health;
            await Promise.all(
                some.map(async (name) => {
                    const panel = answer.panels[name];
                    if (!panel) {
                        failed.value[name] = true;
                        return;
                    }
                    learn(panel);
                    panels.value[name] =
                        (clock.value === 'calendar' ? await onOtherClock(name, signal) : null) ??
                        panel;
                }),
            );
        } catch (error) {
            if (wasStopped(error) || signal.aborted) return;
            if (error instanceof DoorError) {
                if (error.signedOut) signedOut.value = true;
                if (error.status === 422) refused.value = error.message;
            }
            for (const name of some) if (panels.value[name] === null) failed.value[name] = true;
        }
    }

    function load(): void {
        stop?.abort();
        stop = new AbortController();
        refused.value = '';
        void read(Object.keys(options.kpis), stop.signal);
        for (const name of Object.keys(options.panels)) void read([name], stop.signal);
    }

    function retry(name: string): void {
        stop ??= new AbortController();
        void read([name], stop.signal);
    }

    onBeforeUnmount(() => stop?.abort());

    return {
        panels,
        failed,
        range,
        before,
        grain,
        health,
        refused,
        signedOut,
        twoClocks,
        load,
        retry,
    };
}
