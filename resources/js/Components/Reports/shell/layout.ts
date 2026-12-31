// Where each panel of the nine pages stands (B5-S05, B5-S06): the order of FR-07 at every width, and beside each other
// what the design draws beside each other. A panel that is not named here stands at the end, half the width.
type Width = 'full' | 'wide' | 'narrow' | 'half';

export interface PageLayout {
    /** The number that leads the page; its card has the darker edge. */
    lead: string | null;
    order: [name: string, width: Width][];
    /** Footnotes of `note.*` that belong to this page. */
    notes: string[];
}

export const LAYOUTS: Record<string, PageLayout> = {
    agent: {
        lead: 'tickets.frt_bh.median',
        order: [
            ['frt', 'full'],
            ['by_agent', 'full'],
            ['by_team', 'full'],
            ['resolution', 'half'],
            ['assist', 'half'],
            ['macros', 'full'],
        ],
        notes: ['active_time', 'event_team', 'merged', 'spam'],
    },
    team: {
        lead: 'tickets.backlog',
        order: [
            ['flow', 'wide'],
            ['age', 'narrow'],
            ['by_queue', 'full'],
            ['backlog', 'wide'],
            ['stages', 'narrow'],
            ['busy_hours', 'full'],
            ['utilisation', 'half'],
            ['balance', 'half'],
            ['rescues', 'half'],
            ['rules', 'half'],
            ['other', 'full'],
        ],
        notes: ['event_team', 'merged', 'spam'],
    },
    customer: {
        lead: 'customers.repeat_rate',
        order: [
            ['repeat', 'full'],
            ['satisfaction', 'half'],
            ['intents', 'half'],
            ['created', 'wide'],
            ['sources', 'narrow'],
            ['articles', 'full'],
            ['answers', 'full'],
        ],
        notes: ['merged', 'spam'],
    },
    ai: {
        lead: null,
        order: [
            ['over_time', 'full'],
            ['handoffs', 'half'],
            ['calibration', 'half'],
            ['intents', 'full'],
            ['unanswered', 'half'],
            ['incidents', 'half'],
            ['cost', 'half'],
            ['cost_by_task', 'half'],
        ],
        notes: ['cost', 'spam'],
    },
    telegram: {
        lead: 'telegram.delivery_rate',
        order: [
            ['traffic', 'full'],
            ['by_connection', 'full'],
            ['health', 'half'],
            ['failures', 'half'],
            ['bots', 'half'],
            ['media', 'half'],
            ['active', 'wide'],
            ['blocked', 'narrow'],
        ],
        notes: ['spam'],
    },
    livechat: {
        // The promised wait leads (B5-S06): its panel stands first, so no key figure carries the edge.
        lead: null,
        order: [
            ['promise', 'full'],
            ['by_widget', 'full'],
            ['chats', 'half'],
            ['wait', 'half'],
            ['handoffs', 'full'],
        ],
        notes: ['spam'],
    },
    sms: {
        lead: 'sms.delivery_rate',
        order: [
            ['delivery', 'full'],
            ['by_gateway', 'full'],
            ['by_template', 'full'],
            ['skipped', 'half'],
            ['failed', 'half'],
            ['receipts', 'half'],
            ['spend', 'half'],
        ],
        notes: ['cost', 'spam'],
    },
    sla: {
        lead: 'sla.attainment',
        order: [
            ['attainment', 'full'],
            ['by_policy', 'full'],
            ['pauses', 'half'],
            ['by_priority', 'half'],
            ['breaches', 'half'],
            ['time_to_breach', 'half'],
            ['when', 'full'],
        ],
        notes: ['merged', 'spam'],
    },
    platform: {
        lead: 'signin.failure_rate',
        order: [
            ['signins', 'wide'],
            ['reasons', 'narrow'],
            ['rights', 'half'],
            ['gateways', 'half'],
            ['upkeep', 'full'],
        ],
        notes: [],
    },
};

export function layoutOf(family: string, panels: string[]): PageLayout {
    const known = LAYOUTS[family] ?? { lead: null, order: [], notes: ['spam'] };
    const order = known.order.filter(([name]) => panels.includes(name));
    for (const name of panels) {
        if (name !== 'triad' && !order.some(([had]) => had === name)) order.push([name, 'half']);
    }
    return { ...known, order };
}
