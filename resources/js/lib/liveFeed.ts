/**
 * FR-04 / FR-29 / SEC-01 (ADR 0033) — the live connection of ONE PERSON in ONE BROWSER.
 *
 * However many tabs they have open, one tab holds the WebSocket and hands every message to
 * the others over BroadcastChannel; we pay per connection. A Web Lock chooses that tab: the
 * browser gives the lock to exactly one, and to the next one the moment that tab is gone —
 * closed, crashed or navigated away — so there is no guessing with heartbeats. (tabLeader.ts
 * answers another question, "who plays the sound", and may elect another tab.)
 *
 * Each tab says which channels it needs; the connected tab listens to all of them together.
 * A browser without Web Locks or BroadcastChannel gets one connection per tab.
 *
 * Nothing here touches storage (SEC-03), and nothing here decides about rights: the server
 * signs each channel, each time.
 */
import { LiveSocket, type Authorize, type SocketAddress } from './liveSocket';

/** `up` = every channel this tab asked for has been answered by the server. */
export type LiveStatus = 'connecting' | 'up' | 'down';
/** `access` = the server told this person to ask for their channels again. */
export type DownReason = 'lost' | 'access';

export type LiveFeedOptions = {
    address: SocketAddress;
    tenantId: string;
    userId: string;
    xsrf: () => string;
    onEvent: (channel: string, event: string, data: unknown) => void;
    onUp: () => void;
    /** The server said no to a channel this tab asked for. */
    onRefused: (channel: string) => void;
    onDown: (why: DownReason) => void;
};

type Wire =
    | { t: 'want'; tab: string; channels: string[] }
    | { t: 'connect' }
    | { t: 'hello' }
    | { t: 'status'; up: boolean; accepted: string[]; refused: string[] }
    | { t: 'event'; channel: string; event: string; data: unknown }
    | { t: 'down'; why: DownReason };

const ACCESS_CHANGED = 'access.changed';
const HANDOVER_MS = 2_000; // FR-29: silence longer than this is shown
const CONNECT_WAIT_MS = 10_000;
const RETRY_FIRST_MS = 15_000;
const RETRY_MAX_MS = 60_000;

export class LiveFeed {
    private readonly name: string;
    private readonly tab = crypto.randomUUID();
    private readonly closing = new AbortController();
    private bus: BroadcastChannel | null = null;
    private mine = new Set<string>();
    private readonly toldRefused = new Set<string>();
    private status: LiveStatus = 'connecting';
    private waiting: ((up: boolean) => void)[] = [];
    private grace: ReturnType<typeof setTimeout> | null = null;
    // What the connected tab reported last.
    private seen: { up: boolean; accepted: Set<string>; refused: Set<string> } = {
        up: false,
        accepted: new Set(),
        refused: new Set(),
    };

    // Only the connected tab uses these.
    private leading = false;
    private socket: LiveSocket | null = null;
    private readonly wants = new Map<string, string[]>();
    private retry: ReturnType<typeof setTimeout> | null = null;
    private retries = 0;

    constructor(private readonly options: LiveFeedOptions) {
        // Per person: after a logout, the next user of this browser shares nothing with them.
        this.name = `inbox-live:${options.tenantId}:${options.userId}`;
        window.addEventListener('offline', this.onOffline);
        void this.join();
    }

    /** The channels this tab needs from now on. */
    listen(channels: string[]): void {
        this.mine = new Set(channels);
        this.want();
        this.evaluate();
    }

    /** Resolves when this tab is listening, or `false` when that did not work in time. */
    connect(): Promise<boolean> {
        if (this.status === 'up') return Promise.resolve(true);
        return new Promise((resolve) => {
            const timer = setTimeout(() => this.settle(false), CONNECT_WAIT_MS);
            this.waiting.push((up) => {
                clearTimeout(timer);
                resolve(up);
            });
            this.want();
            if (this.leading) this.open();
            else this.post({ t: 'connect' });
        });
    }

    stop(): void {
        window.removeEventListener('offline', this.onOffline);
        this.closing.abort(); // releases both locks: another tab takes over
        this.settle(false);
        if (this.retry !== null) clearTimeout(this.retry);
        if (this.grace !== null) clearTimeout(this.grace);
        this.socket?.close();
        this.socket = null;
        this.bus?.close();
        this.bus = null;
    }

    /** For the browser tests: what this tab believes. */
    inspect(): { status: LiveStatus; connected: boolean; channels: string[]; refused: string[] } {
        return {
            status: this.status,
            connected: this.socket !== null,
            channels: [...this.mine].filter((channel) => this.seen.accepted.has(channel)),
            refused: this.refused(),
        };
    }

    // ── every tab ──────────────────────────────────────────────────────────

    private async join(): Promise<void> {
        const locks = typeof navigator === 'undefined' ? undefined : navigator.locks;
        if (!locks || typeof BroadcastChannel === 'undefined') {
            this.lead();
            return;
        }
        this.bus = new BroadcastChannel(this.name);
        this.bus.onmessage = (message: MessageEvent<Wire>) => this.hear(message.data);

        // This tab's own lock comes first: it is how the connected tab sees that we are alive.
        await new Promise<void>((held) => this.hold(locks, this.tabLock(this.tab), held));
        if (this.closing.signal.aborted) return;
        this.want();
        this.hold(locks, this.name, () => this.lead());
    }

    private hold(locks: LockManager, name: string, granted: () => void): void {
        locks
            .request(name, { signal: this.closing.signal }, () => {
                if (this.closing.signal.aborted) return;
                granted();
                return new Promise<void>((release) =>
                    this.closing.signal.addEventListener('abort', () => release(), { once: true }),
                );
            })
            .catch(() => undefined); // aborted while still waiting
    }

    private tabLock(tab: string): string {
        return `${this.name}:tab:${tab}`;
    }

    private want(): void {
        const channels = [...this.mine];
        if (this.leading) this.relisten(this.tab, channels);
        else this.post({ t: 'want', tab: this.tab, channels });
    }

    private hear(message: Wire): void {
        if (this.closing.signal.aborted) return;
        switch (message.t) {
            case 'want':
                if (this.leading) this.adopt(message.tab, message.channels);
                return;
            case 'connect':
                if (this.leading) this.open();
                return;
            case 'hello':
                // Another tab holds the connection now; until it has our channels, we hear nothing.
                this.seen = { up: false, accepted: new Set(), refused: new Set() };
                this.interrupted();
                this.want();
                return;
            case 'status':
                this.see(message.up, message.accepted, message.refused);
                return;
            case 'event':
                this.deliver(message.channel, message.event, message.data);
                return;
            case 'down':
                this.down(message.why);
        }
    }

    private deliver(channel: string, event: string, data: unknown): void {
        if (this.mine.has(channel)) this.options.onEvent(channel, event, data);
    }

    private see(up: boolean, accepted: string[], refused: string[]): void {
        this.seen = { up, accepted: new Set(accepted), refused: new Set(refused) };
        this.evaluate();
    }

    private evaluate(): void {
        const answered = [...this.mine].every(
            (channel) => this.seen.accepted.has(channel) || this.seen.refused.has(channel),
        );
        if (!this.seen.up || !answered || this.mine.size === 0) return;
        if (this.grace !== null) clearTimeout(this.grace);
        this.grace = null;
        const before = this.status;
        this.status = 'up';
        this.settle(true);
        if (before !== 'up') this.options.onUp();
        for (const channel of this.refused()) {
            if (this.toldRefused.has(channel)) continue;
            this.toldRefused.add(channel);
            this.options.onRefused(channel);
        }
    }

    private refused(): string[] {
        return [...this.mine].filter((channel) => this.seen.refused.has(channel));
    }

    private interrupted(): void {
        if (this.status !== 'up') return;
        this.status = 'connecting';
        this.grace ??= setTimeout(() => this.down('lost'), HANDOVER_MS);
    }

    private down(why: DownReason): void {
        if (this.grace !== null) clearTimeout(this.grace);
        this.grace = null;
        this.seen = { up: false, accepted: new Set(), refused: new Set() };
        this.settle(false);
        const before = this.status;
        this.status = 'down';
        if (before !== 'down' || why === 'access') this.options.onDown(why);
    }

    private settle(up: boolean): void {
        const waiting = this.waiting;
        this.waiting = [];
        for (const done of waiting) done(up);
    }

    private post(message: Wire): void {
        this.bus?.postMessage(message);
    }

    // ── the connected tab ──────────────────────────────────────────────────

    private lead(): void {
        this.leading = true;
        this.post({ t: 'hello' }); // every other tab answers with its channels
        this.interrupted();
        this.wants.set(this.tab, [...this.mine]);
        this.open();
    }

    /** Another tab's channels — remembered for exactly as long as that tab lives. */
    private adopt(tab: string, channels: string[]): void {
        if (!this.wants.has(tab)) {
            navigator.locks
                .request(this.tabLock(tab), { signal: this.closing.signal }, () => {
                    this.wants.delete(tab);
                    this.apply();
                })
                .catch(() => undefined);
        }
        this.relisten(tab, channels);
    }

    private relisten(tab: string, channels: string[]): void {
        this.wants.set(tab, channels);
        this.apply();
        this.report();
    }

    private apply(): void {
        this.socket?.listen(new Set([...this.wants.values()].flat()));
    }

    private open(): void {
        if (this.socket !== null || this.closing.signal.aborted) return;
        if (this.retry !== null) clearTimeout(this.retry);
        this.retry = null;
        this.socket = new LiveSocket(this.options.address, {
            authorize: this.authorize,
            onEvent: (channel, event, data) => {
                if (
                    event === ACCESS_CHANGED &&
                    (data as { reason?: string } | null)?.reason === 'session_ended'
                ) {
                    void this.stillSignedIn(channel);
                    return;
                }
                if (event === ACCESS_CHANGED) {
                    // SEC-01, the second protection: stop hearing anything NOW, whether or not
                    // the server also manages to close us. Every tab asks again, from zero.
                    this.hangUp('access');
                    return;
                }
                this.post({ t: 'event', channel, event, data });
                this.deliver(channel, event, data);
            },
            onChannels: () => {
                this.retries = 0;
                this.report();
            },
            onClosed: () => this.hangUp('lost'),
        });
        this.apply();
    }

    /**
     * SEC-01: one of this person's sessions ended — ours, or another one. The server signs our
     * own channel once more or it does not; anything but a clear yes ends the connection.
     */
    private async stillSignedIn(channel: string): Promise<void> {
        const socket = this.socket;
        if (socket === null || (await socket.mayStillHear(channel))) return;
        if (this.socket === socket) this.hangUp('access');
    }

    private report(): void {
        const up = this.socket?.connected() ?? false;
        const accepted = [...(this.socket?.accepted ?? [])];
        const refused = [...(this.socket?.refused ?? [])];
        this.post({ t: 'status', up, accepted, refused });
        this.see(up, accepted, refused);
    }

    private hangUp(why: DownReason): void {
        this.socket?.close();
        this.socket = null;
        if (why === 'access') {
            this.wants.clear(); // channels named under the old rights are worth nothing now
        } else {
            // The tabs ask for a new connection after their random delay (EC-08). This is for
            // when that fails too: keep trying, slower and slower.
            const wait = Math.min(RETRY_MAX_MS, RETRY_FIRST_MS * 2 ** this.retries++);
            this.retry ??= setTimeout(() => this.open(), wait + Math.random() * 5_000);
        }
        this.post({ t: 'down', why });
        this.down(why);
    }

    private readonly onOffline = (): void => {
        // The browser lost its network: this connection is dead, even if nobody closed it.
        if (this.socket !== null) this.hangUp('lost');
    };

    private readonly authorize: Authorize = async (socketId, channel) => {
        try {
            const response = await fetch('/broadcasting/auth', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': this.options.xsrf(),
                },
                body: JSON.stringify({ socket_id: socketId, channel_name: channel }),
            });
            if (response.status === 403) return 'refused';
            if (!response.ok) return 'unavailable';
            return (await response.json()) as { auth: string; channel_data?: string };
        } catch {
            return 'unavailable';
        }
    };
}
