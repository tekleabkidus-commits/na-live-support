// Doc 17: what the audit and privacy pages share. Strings come from lang/*/audit.php as props.
import { door as widgetDoor, tr } from '../Widgets/shared';

export { tr };

export type Copy = Record<string, unknown>;
export type Answer = { ok: boolean; status: number; json: Record<string, unknown> };

export interface Actor {
    type: string;
    id: string | null;
    label: string | null;
}
export interface Change {
    field: string;
    old: string | null;
    new: string | null;
    had_old: boolean;
    has_new: boolean;
    kept: number | null;
    masked: boolean;
}
export interface RelatedObject {
    type: string;
    id: string | null;
    label: string | null;
    name?: string | null;
    href: string | null;
}
export interface Entry {
    id: string;
    at: string;
    action: string;
    phrase: string;
    module: string;
    high: boolean;
    actor: Actor;
    behalf: Actor | null;
    object: RelatedObject;
    related: RelatedObject[];
    changes: Change[];
    details: { field: string; value: string }[];
    reason: string | null;
    ip: string | null;
    user_agent: string | null;
    trace: string | null;
    corrects: string | null;
    flawed: boolean;
    elided?: undefined;
}
export interface ElidedEntry {
    elided: true;
    at: string;
}
export interface DayState {
    day: string;
    state: 'sealed' | 'pending' | 'mismatch';
    entries: number | null;
    sealed_at: string | null;
    retroactive: boolean;
    removed: number;
    anchored: boolean | null;
    position: number | null;
    kind: string | null;
}
export interface Break {
    day: string;
    position: number | null;
    kind: string;
    found_at: string;
}
export type Filters = Partial<{
    from: string;
    to: string;
    actor: string;
    actor_type: string;
    module: string;
    actions: string[];
    object_type: string;
    object: string;
    visibility: string;
    ip: string;
    has_reason: boolean;
    trace: string;
}>;
/** What every audit page gets (AuditScreensController::page). */
export interface PageProps {
    t: Copy;
    can: Record<string, boolean>;
    breaks: Break[];
    today: string;
    timezone: string;
}

/** `copy(t, 'log')('empty')`: one group of strings as a function; a dot goes one level deeper. */
const group = (t: unknown, path: string): unknown =>
    path.split('.').reduce<unknown>((at, part) => (at as Copy | undefined)?.[part], t);
export function copy(t: Copy, name?: string): (key: string, vars?: Vars) => string {
    const root = name === undefined ? t : group(t, name);
    return (key, vars = {}) => {
        const at = group(root, key);
        return tr(typeof at === 'string' ? at : undefined, vars);
    };
}
export type Vars = Record<string, string | number>;

export function door(
    method: 'GET' | 'POST' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<Answer> {
    // A network that is away is an answer like any other: the page says so and offers to try again.
    return widgetDoor(method, url, body).catch(() => ({ ok: false, status: 0, json: {} }));
}

/** Filters as a query, in PHP's way for lists. */
export function query(filters: Filters, more: Record<string, string> = {}): string {
    const q = new URLSearchParams();
    for (const [key, value] of Object.entries({ ...filters, ...more })) {
        if (Array.isArray(value)) value.forEach((v) => q.append(`${key}[]`, v));
        else if (value !== undefined && value !== '')
            q.append(key, value === true ? '1' : value === false ? '0' : String(value));
    }
    return q.toString();
}

export function objectName(object: RelatedObject): string {
    return object.name ?? object.label ?? object.id ?? '';
}

export function number(value: number): string {
    return value.toLocaleString(document.documentElement.lang || 'en');
}

/** The field errors of a refused form: { reason: 'The reason must be …' } */
export function fieldErrors(answer: Answer): Record<string, string> {
    const errors = answer.json.errors as Record<string, string[]> | undefined;
    return Object.fromEntries(Object.entries(errors ?? {}).map(([k, v]) => [k, v[0] ?? '']));
}
