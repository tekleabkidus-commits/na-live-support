/**
 * ADR 0033 — one WebSocket connection, in the subset of the Pusher protocol (v7) that
 * Reverb speaks and the inbox needs: connect, ping, subscribe with the server's
 * signature, receive. Written by hand like the widget's (ADR 0020), so the inbox gains
 * no dependency.
 *
 * It never reconnects by itself and never decides what to listen to: liveFeed.ts does.
 * PRIVATE CHANNELS ONLY — a channel without a server signature cannot be named here.
 */
export type SocketAddress = { key: string; host: string; port: number; scheme: 'http' | 'https' };

/** What the server said when asked for one channel. */
type Signature = { auth: string; channel_data?: string };
export type Authorize = (
    socketId: string,
    channel: string,
) => Promise<Signature | 'refused' | 'unavailable'>;

type Handlers = {
    authorize: Authorize;
    onEvent: (channel: string, event: string, data: unknown) => void;
    /** A channel was accepted or refused — read `accepted` / `refused`. */
    onChannels: () => void;
    onClosed: () => void;
};

const CONNECT_TIMEOUT_MS = 8_000;
// A dead network often closes nothing: silence is only noticed by asking.
const PING_AFTER_MS = 10_000;
const PONG_WITHIN_MS = 4_000;
// An ended session must not go on hearing because the question about it hangs.
const ANSWER_WITHIN_MS = 5_000;

export class LiveSocket {
    readonly accepted = new Set<string>();
    readonly refused = new Set<string>();
    private wanted = new Set<string>();
    private readonly asked = new Set<string>();
    private readonly ws: WebSocket;
    private socketId: string | null = null;
    private timer: ReturnType<typeof setTimeout> | null = null;
    private over = false;

    constructor(
        address: SocketAddress,
        private readonly handlers: Handlers,
    ) {
        const scheme = address.scheme === 'https' ? 'wss' : 'ws';
        this.ws = new WebSocket(
            `${scheme}://${address.host}:${address.port}/app/${encodeURIComponent(address.key)}?protocol=7&client=nli&version=1&flash=false`,
        );
        this.ws.onmessage = (message) => this.receive(String(message.data));
        this.ws.onclose = () => this.end();
        this.timer = setTimeout(() => this.end(), CONNECT_TIMEOUT_MS);
    }

    connected(): boolean {
        return this.socketId !== null && !this.over;
    }

    /** The channels to listen to from now on; anything else is left at once. */
    listen(channels: Set<string>): void {
        for (const channel of this.wanted) {
            if (!channels.has(channel)) {
                this.asked.delete(channel);
                this.refused.delete(channel);
                if (this.accepted.delete(channel)) {
                    this.send('pusher:unsubscribe', { channel });
                }
            }
        }
        this.wanted = new Set(channels);
        this.subscribe();
    }

    /** Ask the server again about a channel we are on. Only its signature, in time, is a yes. */
    async mayStillHear(channel: string): Promise<boolean> {
        if (this.socketId === null) return false;
        const answer = await Promise.race([
            this.handlers.authorize(this.socketId, channel),
            new Promise<'unavailable'>((resolve) =>
                setTimeout(() => resolve('unavailable'), ANSWER_WITHIN_MS),
            ),
        ]);
        return typeof answer === 'object';
    }

    /** Silent by design: whoever closes it knows already. */
    close(): void {
        this.over = true;
        if (this.timer !== null) clearTimeout(this.timer);
        this.ws.onmessage = this.ws.onclose = null;
        this.ws.close();
    }

    private end(): void {
        if (this.over) return;
        this.close();
        this.handlers.onClosed();
    }

    private subscribe(): void {
        const socketId = this.socketId;
        if (socketId === null || this.over) return;
        for (const channel of this.wanted) {
            if (this.asked.has(channel)) continue;
            this.asked.add(channel);
            void this.handlers.authorize(socketId, channel).then((answer) => {
                if (this.over || !this.wanted.has(channel)) return;
                if (answer === 'unavailable') {
                    // Not a "no": the server could not answer. Start over from the top.
                    this.end();
                } else if (answer === 'refused') {
                    this.refused.add(channel);
                    this.handlers.onChannels();
                } else {
                    this.send('pusher:subscribe', { channel, ...answer });
                }
            });
        }
    }

    private receive(raw: string): void {
        if (this.over) return;
        this.keepAlive();
        let frame: { event?: string; channel?: string; data?: unknown };
        let data: unknown;
        try {
            frame = JSON.parse(raw) as typeof frame;
            data = typeof frame.data === 'string' ? JSON.parse(frame.data) : frame.data;
        } catch {
            return;
        }
        const channel = frame.channel ?? '';
        switch (frame.event) {
            case 'pusher:connection_established':
                this.socketId = (data as { socket_id: string }).socket_id;
                this.subscribe();
                this.handlers.onChannels();
                return;
            case 'pusher:ping':
                this.send('pusher:pong', {});
                return;
            case 'pusher_internal:subscription_succeeded':
                if (this.wanted.has(channel)) {
                    this.accepted.add(channel);
                    this.handlers.onChannels();
                } else {
                    this.send('pusher:unsubscribe', { channel });
                }
                return;
            case 'pusher:error':
                this.end();
                return;
        }
        // The last gate: nothing from a channel this person left is ever passed on.
        if (frame.event && !frame.event.startsWith('pusher') && this.accepted.has(channel)) {
            this.handlers.onEvent(channel, frame.event, data);
        }
    }

    private keepAlive(): void {
        if (this.timer !== null) clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            this.send('pusher:ping', {});
            this.timer = setTimeout(() => this.end(), PONG_WITHIN_MS);
        }, PING_AFTER_MS);
    }

    private send(event: string, data: unknown): void {
        if (this.ws.readyState === WebSocket.OPEN) {
            this.ws.send(JSON.stringify({ event, data }));
        }
    }
}
