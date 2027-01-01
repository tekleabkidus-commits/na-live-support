// What GET /reports/live/data answers (App\Domain\Reports\Live\FloorView) and what stands behind a row (FloorDetails).

export type TileKey =
    'waiting' | 'oldest_wait' | 'active_chats' | 'agents_online' | 'sla_at_risk' | 'breaches_today';

export type Tile = {
    key: string;
    state: 'ok' | 'error';
    value?: number | null;
    cap_minutes?: number;
    past_cap?: boolean;
    of?: number;
    away?: number;
    lost?: number;
    stages?: Record<string, number>;
    yesterday?: number;
};

export type Temporary = { user_id: string; name: string; until: string };

export type QueueRow = {
    queue_id: string;
    name: string;
    department_id: string;
    department: string;
    strategy: 'round_robin' | 'load_based' | 'skill_based';
    is_rg: boolean;
    is_active: boolean;
    depth: number;
    oldest_wait_seconds: number | null;
    starved: number;
    eligible: number;
    online: number;
    members: number;
    throughput_30m: number | null;
    spark: number[];
    temporary: Temporary[];
    no_match: { language: string | null; name: string | null } | null;
};

export type AgentRow = {
    id: string;
    name: string;
    status: 'online' | 'away' | 'offline';
    origin: 'self' | 'idle' | 'forced' | 'lost';
    set_by: string | null;
    since: string | null;
    load: number;
    capacity: number;
    own_capacity: boolean;
    flagged: number;
    languages: string[];
    queues: { queue_id: string; name: string; until: string | null }[];
    /** Absent, not empty, for a reader without the individual-metrics right (BR-04). */
    today?: { handled: number; resolved: number; csat: number | null; csat_n: number };
};

export type AlertRow = {
    id: string;
    kind: string;
    tone: 'bad' | 'warning' | 'good' | 'ai';
    urgency: number;
    at: string;
    title: string;
    text: string;
    note?: string;
    hidden: boolean;
    over: boolean;
    until?: string | null;
    since?: string | null;
    link: { href?: string; queue?: string; label: string } | null;
};

export type Floor = {
    version: number;
    behind: boolean;
    degraded: boolean;
    as_of: string;
    age_ms: number;
    scope: 'All' | 'Dept' | 'Team' | 'Own' | 'None';
    people: boolean;
    department: string | null;
    departments: { id: string; name: string }[];
    no_queues: { id: string; name: string }[];
    tiles: Record<TileKey, Tile>;
    queues: QueueRow[];
    agents: AgentRow[];
    alerts: AlertRow[] | null;
    failed: string[];
};

export type TicketRow = {
    id: string;
    number: number;
    conversation_id: string;
    subject: string | null;
    status: string;
    priority: string;
    customer: string | null;
    channel: string | null;
    since: string;
    assignee_id: string | null;
    queue_id: string | null;
    queue: string | null;
    record_id: string | null;
    starved?: boolean;
};

export type QueuePage = {
    queue_id: string;
    depth: number;
    promise: { band: string; degraded: boolean } | null;
    tickets: TicketRow[];
    next_cursor: string | null;
};

/** What a supervisor is about to do; one at a time stands over the board. */
export type Step =
    | { kind: 'reassign'; ticket: TicketRow; to?: string }
    | { kind: 'return'; ticket: TicketRow; agent: string }
    | { kind: 'pull'; queue: QueueRow | null }
    | { kind: 'end_pull'; queueId: string; queue: string; agent: { id: string; name: string } }
    | { kind: 'status'; agent: AgentRow }
    | { kind: 'broadcast'; queue: QueueRow };

/** A step that is done, and how to take it back (B5-C14). */
export type Done = {
    text: string;
    /** null: this step cannot be taken back at all, and the message says nothing about it. */
    undo: null | {
        /** Asks whether the opposite step is still possible; a string is the reason why not. */
        check: () => Promise<string | null>;
        run: () => Promise<void>;
    };
};
