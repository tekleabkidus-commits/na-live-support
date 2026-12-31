// The doors of the report area as the pages knock on them: JSON in, JSON out, and a refusal that keeps its words.
export class DoorError extends Error {
    constructor(
        readonly status: number,
        message: string,
    ) {
        super(message);
    }

    /** The session is gone: trying again cannot help, signing in can. */
    get signedOut(): boolean {
        return this.status === 401 || this.status === 419;
    }
}

function xsrf(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match?.[1] ? decodeURIComponent(match[1]) : '';
}

export async function knock<T>(
    url: string,
    options: { method?: string; body?: unknown; signal?: AbortSignal; keepalive?: boolean } = {},
): Promise<T> {
    const response = await fetch(url, {
        method: options.method ?? 'GET',
        headers: {
            Accept: 'application/json',
            ...(options.body === undefined ? {} : { 'Content-Type': 'application/json' }),
            'X-XSRF-TOKEN': xsrf(),
        },
        body: options.body === undefined ? undefined : JSON.stringify(options.body),
        signal: options.signal,
        keepalive: options.keepalive,
    });
    const json: unknown = await response.json().catch(() => null);
    if (!response.ok || json === null) {
        const detail = (json as { detail?: unknown } | null)?.detail;
        throw new DoorError(
            response.ok ? 502 : response.status,
            typeof detail === 'string' ? detail : '',
        );
    }
    return json as T;
}

export function wasStopped(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'AbortError';
}
