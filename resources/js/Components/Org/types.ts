// Backoffice → Organization (Doc 11 §8, B5-S09): what the server sends, and what the page lends its parts.
import type { InjectionKey, Ref } from 'vue';

export type Dept = {
    id: string;
    name: Record<string, string>;
    label: string;
    slug: string;
    description: string | null;
    position: number;
    default_queue_id: string | null;
    default_queue_name: string | null;
    hours: { own: boolean; open: string; close: string };
    is_active: boolean;
    queue_count: number;
    updated_at: string | null;
    people: { id: string; name: string }[];
};
export type TeamMember = {
    user_id: string;
    name: string;
    is_lead: boolean;
    role: string | null;
    everywhere: boolean;
    also_in: string[];
    chips: { department_id: string; department: string }[];
    warnings: { department_id: string; department: string }[];
};
export type Team = {
    id: string;
    name: string;
    description: string | null;
    members: TeamMember[];
    served_departments: { id: string; name: string }[];
};
export type QueueMember = {
    user_id: string;
    name: string;
    via: 'direct' | 'team' | 'temporary';
    team_id: string | null;
    team_name: string | null;
    expires_at: string | null;
    config_error: boolean;
};
export type Line = {
    user_id: string;
    name: string;
    state: 'next' | 'full' | 'away';
    load: number;
    capacity: number;
};
export type Matcher = { attribute: string; requirement: string };
export type Queue = {
    id: string;
    department_id: string;
    name: string;
    position: number;
    strategy: string;
    capacity_per_agent: number | null;
    boosts: string[];
    skill_matchers: Matcher[];
    skill_fallback: string;
    routing_tags: string[];
    is_rg: boolean;
    is_active: boolean;
    updated_at: string | null;
    members: QueueMember[];
    team_ids: string[];
    open_tickets: number;
    lines: Line[];
    tie: { count: number; load: number; by: 'idle' | 'id' } | null;
    missing: { language: string; waiting: number }[];
    breakdown: {
        members: number;
        online: number;
        at_capacity: number;
        free: number;
        waiting: number;
    };
    opens_at: string | null;
    rules_targeting: { id: string; name: string }[];
};
export type Person = { id: string; name: string; email: string };
export type Kind = 'department' | 'team' | 'queue';

export type Org = {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    t: any;
    can: Record<string, boolean>;
    departments: Ref<Dept[]>;
    teams: Ref<Team[]>;
    queues: Ref<Queue[]>;
    staff: Ref<Person[]>;
    starvationMinutes: number;
    capacityDefault: number;
    busy: Ref<boolean>;
    /** Which control was refused, and why in words. */
    failed: Ref<{ at: string; text: string } | null>;
    tr: (text: string, fill: Record<string, string | number>) => string;
    /** Knock, show a refusal at `at`, bring the page up to date, say it aloud. */
    send: (
        at: string,
        url: string,
        body: Record<string, unknown>,
        said?: string,
    ) => Promise<boolean>;
    saveDepartment: (dept: Dept, changes: Record<string, unknown>, at?: string) => Promise<boolean>;
    saveQueue: (
        queue: Queue,
        changes: Record<string, unknown>,
        at?: string,
        said?: string,
    ) => Promise<boolean>;
    addPerson: (kind: Kind, id: string, userId: string) => Promise<boolean>;
    removeQueueMember: (queue: Queue, member: QueueMember) => Promise<boolean>;
    linkTeam: (queue: Queue, teamId: string, on: boolean) => Promise<boolean>;
    removeTeamMember: (teamId: string, userId: string) => Promise<void>;
    saveTeam: (team: Team, name: string) => Promise<boolean>;
    deleteTeam: (team: Team) => Promise<boolean>;
    deactivateQueue: (queue: Queue) => Promise<boolean>;
    make: (kind: Kind, body: Record<string, unknown>) => Promise<boolean>;
    moveDepartment: (dept: Dept, to: number) => Promise<void>;
    moveQueue: (queue: Queue, to: number) => Promise<void>;
    startNew: (kind: Kind, departmentId?: string) => void;
    refresh: () => Promise<void>;
    announce: (text: string) => void;
};
export const ORG: InjectionKey<Org> = Symbol('organization');

export function initials(name: string): string {
    return name
        .split(/\s+/)
        .map((part) => part.slice(0, 1))
        .slice(0, 2)
        .join('');
}
export function strategyGlyph(strategy: string): string {
    return strategy === 'round_robin' ? '↻' : strategy === 'load_based' ? '⚖' : '◎';
}
export const BOOSTS = ['urgent_priority', 'vip', 'window_closing', 'sla_at_risk', 'reopened'];
