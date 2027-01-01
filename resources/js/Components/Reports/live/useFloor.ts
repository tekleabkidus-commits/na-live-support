// Doc 15 FR-05, NFR-02, FS-03: how one screen keeps up with the floor.
//
// The channel only says "version 41". The screen then asks its own door, because only the server knows what this person
// may see (SEC-05). When nothing was said for eight seconds it asks anyway, so a lost message costs eight seconds. When
// the socket is gone it asks every 30 seconds and says so. A hidden tab asks nothing; it catches up when looked at.
import { computed, onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';
import { LiveFeed } from '../../../lib/liveFeed';
import type { SocketAddress } from '../../../lib/liveSocket';
import { DoorError, knock, wasStopped } from '../shell/doors';
import type { Floor } from './types';

const QUIET_MS = 8_000;
const POLL_MS = 30_000;
const STALE_MS = 10_000; // B5-B15
// Fifty screens hear of one change in the same moment (NFR-02): they do not all ask in the same millisecond.
const SPREAD_MS = 250;

type Trouble = 'socket' | 'store' | 'door' | null;

export function useFloor(options: {
    address: SocketAddress | null;
    tenantId: string;
    userId: string;
    department: Ref<string>;
    onFloor: (floor: Floor, before: Floor | null) => void;
}) {
    const floor = ref<Floor | null>(null);
    const loading = ref(false);
    const gone = ref<'signed_out' | 'refused' | null>(null);
    const doorFailed = ref(false);
    const socketUp = ref(options.address === null ? false : true); // until told otherwise, so nothing flashes at the start
    const now = ref(Date.now());
    let takenAt = 0; // the browser's own clock at the moment the picture was true
    let feed: LiveFeed | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let clock: ReturnType<typeof setInterval> | null = null;
    let asking: AbortController | null = null;
    let missed = false;

    const channel = `private-tenant.${options.tenantId}.supervisor`;

    const trouble = computed<Trouble>(() =>
        doorFailed.value
            ? 'door'
            : floor.value?.degraded
              ? 'store'
              : socketUp.value
                ? null
                : 'socket',
    );
    const ageSeconds = computed(() =>
        floor.value === null ? 0 : Math.max(0, Math.floor((now.value - takenAt) / 1000)),
    );
    // While the screen polls, a picture is only old when a round was missed: the banner has already said the rest.
    const stale = computed(
        () =>
            floor.value !== null &&
            now.value - takenAt >
                (trouble.value === null || trouble.value === 'door'
                    ? STALE_MS
                    : POLL_MS + STALE_MS),
    );

    function next(ms: number): void {
        if (timer !== null) clearTimeout(timer);
        timer = setTimeout(() => void ask(), ms);
    }

    async function ask(fresh = false): Promise<void> {
        if (gone.value !== null) return;
        if (document.hidden && !fresh) {
            missed = true;
            return;
        }
        asking?.abort();
        const mine = (asking = new AbortController());
        loading.value = true;
        try {
            const query = new URLSearchParams();
            if (options.department.value !== '') query.set('department', options.department.value);
            if (fresh) query.set('fresh', '1');
            const got = await knock<Floor>(`/reports/live/data?${query}`, { signal: mine.signal });
            if (mine !== asking) return;
            const before = floor.value;
            takenAt = Date.now() - got.age_ms;
            now.value = Date.now();
            doorFailed.value = false;
            floor.value = got;
            options.onFloor(got, before);
            // "behind": the second was not over yet; the newer picture is there when it is.
            next(got.behind ? 1_050 : trouble.value === null ? QUIET_MS : POLL_MS);
        } catch (error) {
            if (wasStopped(error) || mine !== asking) return;
            if (error instanceof DoorError && error.signedOut) gone.value = 'signed_out';
            else if (error instanceof DoorError && error.status === 403) gone.value = 'refused';
            else {
                doorFailed.value = true;
                next(floor.value === null ? 5_000 : 10_000);
            }
        } finally {
            if (mine === asking) loading.value = false;
        }
    }

    function onEvent(_channel: string, event: string, data: unknown): void {
        if (event !== 'floor.changed') return;
        if ((data as { version?: number }).version === floor.value?.version) return;
        next(Math.random() * SPREAD_MS);
    }

    function onVisible(): void {
        if (document.hidden) return;
        now.value = Date.now();
        if (missed || stale.value) {
            missed = false;
            void ask();
        }
    }

    async function reconnect(): Promise<void> {
        if (feed !== null) socketUp.value = await feed.connect();
        await ask();
    }

    onMounted(() => {
        void ask();
        clock = setInterval(() => (now.value = Date.now()), 1_000);
        document.addEventListener('visibilitychange', onVisible);
        if (options.address === null) return;
        feed = new LiveFeed({
            address: options.address,
            tenantId: options.tenantId,
            userId: options.userId,
            xsrf: () => decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]*)/)?.[1] ?? ''),
            onEvent,
            onUp: () => {
                const was = socketUp.value;
                socketUp.value = true;
                if (!was) void ask(); // whatever was said meanwhile was not heard
            },
            onRefused: () => {
                socketUp.value = false;
                void ask(); // the door says whether the right is gone, or only the channel
            },
            onDown: (why) => {
                socketUp.value = false;
                if (why === 'access') void reconnect();
            },
        });
        feed.listen([channel]);
    });
    onBeforeUnmount(() => {
        asking?.abort();
        if (timer !== null) clearTimeout(timer);
        if (clock !== null) clearInterval(clock);
        document.removeEventListener('visibilitychange', onVisible);
        feed?.stop();
    });
    watch(options.department, () => void ask());

    return {
        floor,
        loading,
        gone,
        trouble,
        stale,
        ageSeconds,
        /** The company's clock as this screen knows it: the browser's own may be wrong. */
        now: computed(() => {
            void now.value;
            return floor.value === null
                ? Date.now()
                : new Date(floor.value.as_of).getTime() + (now.value - takenAt);
        }),
        reconnect,
        refresh: () => ask(true),
    };
}
