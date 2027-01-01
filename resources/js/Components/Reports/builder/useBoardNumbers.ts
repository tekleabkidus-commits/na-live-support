// The numbers of a dashboard's widgets. A stored board is read by its id; one that is being built, or looked at as
// another role, sends its widgets along. Every answer is for the person who looks (FR-15). A widget that fails stays
// alone with its failure (FS-05); live ones are read again every few seconds while the page is in front.
import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';
import type { Panel } from '../types';
import { askBody, askQuery, type Ask } from '../shell/ask';
import type { Health } from '../shell/health';
import { call, type Refusal } from './api';
import type { Widget } from './types';

const TOGETHER = 4;
const LIVE_EVERY = 10_000;

export function useBoardNumbers(options: {
    /** null = there is nothing stored to read, or it is not what stands on the screen. */
    stored: () => string | null;
    widgets: () => Widget[];
    ask: () => Ask;
    /** a role's id, 'wall', or '' for oneself */
    as: () => string;
}): {
    panels: Ref<Record<string, Panel | null>>;
    health: Ref<Health | null>;
    range: Ref<{ preset: string; from: string; to: string } | null>;
    refusal: Ref<Refusal | null>;
    load: (ids?: string[]) => void;
} {
    const panels = ref<Record<string, Panel | null>>({}) as Ref<Record<string, Panel | null>>;
    const health = ref<Health | null>(null);
    const range = ref<{ preset: string; from: string; to: string } | null>(null);
    const refusal = ref<Refusal | null>(null);
    const asked = new Map<string, number>();
    /** Live widgets stay on the beat when one reading fails: the next one may put the number back. */
    const beating = new Set<string>();
    let turn = 0;

    const shows = (widget: Widget): boolean =>
        widget.spec.metrics.length > 0 || widget.spec.type === 'activity_feed';

    async function read(some: Widget[], quiet: boolean): Promise<void> {
        const mine = ++turn;
        for (const widget of some) {
            asked.set(widget.id, mine);
            if (!quiet) panels.value[widget.id] = null;
        }
        const stored = options.stored();
        const answer =
            stored !== null && options.as() === ''
                ? await call<Answer>(
                      'GET',
                      `/reports/dashboards/${stored}/panels?widgets=${some.map((one) => encodeURIComponent(one.id)).join(',')}&${askQuery(options.ask())}`,
                  )
                : await call<Answer>('POST', '/reports/dashboards/preview', {
                      widgets: some,
                      ask: askBody(options.ask()),
                      ...(options.as() === '' ? {} : { as: options.as() }),
                  });
        for (const widget of some) {
            if (asked.get(widget.id) !== mine) continue; // a newer question took its place
            const panel = answer.ok ? answer.data.panels[widget.id] : undefined;
            if (panel) {
                panels.value[widget.id] = panel;
                if (panel.state === 'live') beating.add(widget.id);
                else if (panel.state !== 'error') beating.delete(widget.id);
            } else if (!quiet || (!answer.ok && answer.refusal.status !== 0))
                panels.value[widget.id] = {
                    type: widget.spec.type,
                    by: [],
                    options: {},
                    state: 'error',
                };
        }
        if (answer.ok) {
            health.value = answer.data.health;
            range.value = answer.data.ask;
            refusal.value = null;
        } else if (!quiet) refusal.value = answer.refusal;
    }

    function load(ids?: string[]): void {
        const wanted = options
            .widgets()
            .filter((widget) => shows(widget) && (ids === undefined || ids.includes(widget.id)));
        for (let at = 0; at < wanted.length; at += TOGETHER)
            void read(wanted.slice(at, at + TOGETHER), false);
    }

    let timer: ReturnType<typeof setInterval> | undefined;
    onMounted(() => {
        timer = setInterval(() => {
            if (document.hidden) return;
            const live = options.widgets().filter((one) => beating.has(one.id));
            if (live.length) void read(live, true);
        }, LIVE_EVERY);
    });
    onBeforeUnmount(() => clearInterval(timer));

    return { panels, health, range, refusal, load };
}

interface Answer {
    panels: Record<string, Panel | undefined>;
    ask: { preset: string; from: string; to: string };
    health: Health;
}
