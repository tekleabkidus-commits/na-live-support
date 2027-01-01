// The builder's one way to the server. A refusal comes back as problem details (C-04) and is shown where the person is.
import { statusOf } from '../shell/doors';

export interface Refusal {
    status: number;
    text: string;
    reason?: string;
    version?: number;
    widgets?: Record<string, { code: string; text: string }[]>;
}

export type Answer<T> = { ok: true; data: T } | { ok: false; refusal: Refusal };

function xsrf(): string {
    const match = /(?:^|; )XSRF-TOKEN=([^;]*)/.exec(document.cookie);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

export async function call<T>(
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
    signal?: AbortSignal,
): Promise<Answer<T>> {
    let response: Response;
    try {
        response = await fetch(url, {
            method,
            signal,
            headers: {
                Accept: 'application/json',
                ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
                ...(method === 'GET' ? {} : { 'X-XSRF-TOKEN': xsrf() }),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') throw error;
        return { ok: false, refusal: { status: 0, text: '' } };
    }
    const json: unknown = await response.json().catch(() => null);
    if (response.ok && json !== null) return { ok: true, data: json as T };
    const problem = (typeof json === 'object' && json !== null ? json : {}) as Partial<Refusal> & {
        detail?: string;
    };
    return {
        ok: false,
        refusal: {
            status: statusOf(response),
            text: problem.detail ?? '',
            reason: problem.reason,
            version: problem.version,
            widgets: problem.widgets,
        },
    };
}

/** The sentence for a refusal: the server's own words, or ours where it could not be reached or the session ended. */
export function sentence(refusal: Refusal, failed: string, signedOut: string): string {
    if (refusal.status === 401 || refusal.status === 419) return signedOut;
    return refusal.status === 0 || refusal.status >= 500 || refusal.text === ''
        ? failed
        : refusal.text;
}

/** A range as an address carries it: only a chosen one names its days. */
export function askQuery(ask: {
    preset: string;
    from?: string;
    to?: string;
    compare: string;
}): string {
    const query = new URLSearchParams({ preset: ask.preset, compare: ask.compare });
    if (ask.preset === 'custom') {
        query.set('from', ask.from ?? '');
        query.set('to', ask.to ?? '');
    }
    return query.toString();
}
