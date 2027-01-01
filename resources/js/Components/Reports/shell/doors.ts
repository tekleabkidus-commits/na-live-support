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

/** An ended session is answered with the way to the sign-in page, which a fetch follows by itself: that is a 401 to us. */
export function statusOf(response: Response): number {
    if (response.redirected && new URL(response.url).pathname === '/login') return 401;
    return response.status;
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
        const status = statusOf(response);
        throw new DoorError(status < 400 ? 502 : status, typeof detail === 'string' ? detail : '');
    }
    return json as T;
}

export function wasStopped(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'AbortError';
}
