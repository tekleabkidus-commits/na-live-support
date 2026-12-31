import { execFileSync } from 'node:child_process';
import { expect, Page, test, type Route, type WebSocketRoute } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * S07 step 13 — FR-29/FR-30/EC-07/EC-08 + AC-07's OFFLINE GOLDEN.
 *
 * The golden compresses AC-07's "2-min network cut" — the mechanics under
 * proof (state flip ≤ 2 s, read-only posture, visible queueing, in-order
 * idempotent flush, drafts intact, store convergence) are duration-
 * independent; the cut's LENGTH changes nothing the client does. SS-03's
 * 90-s shape rides the same golden (its 40-agent scale is the Doc 19
 * bucket, stated in the plan).
 *
 * The machine is driven through window.__inboxOffline — the SAME signal
 * seam Reverb's connection callbacks will call in production, plus
 * Playwright's real network-level offline emulation for the browser-offline
 * posture.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const V1440 = { width: 1440, height: 900 };
const RUN = Date.now().toString(36);

type OfflineHook = {
    drop: () => void;
    up: () => void;
    state: () => {
        state: string;
        queued: number;
        flushed: number;
        failures: string[];
        lost: number;
        skew: boolean;
        rebuilt: boolean;
        clockOffsetMs: number;
    };
    flush: () => void;
    refreshMirror: () => void;
    setJitterMax: (ms: number) => void;
    recover: () => void;
};

declare global {
    interface Window {
        __inboxOffline: OfflineHook;
    }
}

function artisan(...args: string[]): void {
    try {
        execFileSync(
            'docker',
            [
                'compose',
                '-f',
                'docker/compose.yaml',
                '-f',
                'docker/compose.dev.yaml',
                'exec',
                '-T',
                'app',
                'php',
                'artisan',
                ...args,
            ],
            { stdio: 'pipe' },
        );
    } catch (e) {
        const err = e as { message: string; stdout?: unknown; stderr?: unknown };
        throw new Error(
            `${err.message}\n--- stdout ---\n${String(err.stdout ?? '')}\n--- stderr ---\n${String(err.stderr ?? '')}`,
        );
    }
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function login(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function openThread(page: Page, rowText: string): Promise<void> {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page
        .locator('[data-ticket]', { hasText: rowText })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
}

test('AC-07 THE OFFLINE GOLDEN: a network cut during composition — banner ≤2 s, sends queue as visible chips, reconnect flushes IN ORDER with idempotency keys (zero dupes), the draft in progress survives, stores converge', async ({
    page,
    context,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    // Composition in progress when the network dies.
    await page.getByTestId('composer-input').fill('draft in progress before the cut');

    const cutAt = Date.now();
    await context.setOffline(true);
    // The browser's own offline event drives the machine — FR-29's ≤2 s.
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    expect(Date.now() - cutAt).toBeLessThan(2_000);

    // Two sends while offline: both QUEUE, visibly, in order. (The queue
    // clears the box asynchronously — wait for each chip before typing on.)
    await page.getByTestId('composer-input').fill(`offline golden first ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await page.getByTestId('composer-input').fill(`offline golden second ${RUN}`);
    await page.getByTestId('composer-send').click();

    await expect(page.getByTestId('queued-send-chip')).toHaveCount(2);
    await expect(page.getByTestId('offline-send-strip')).toContainText('2');

    // The third composition stays in the box — the draft AC-07 protects.
    await page.getByTestId('composer-input').fill('draft that must survive the flush');

    // Reconnect: the browser online event → jittered (0) sync → in-order flush.
    await context.setOffline(false);
    await expect(page.getByTestId('offline-banner')).toBeHidden({ timeout: 10_000 });
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxOffline.state())).queued, {
            timeout: 15_000,
        })
        .toBe(0);

    const state = await page.evaluate(() => window.__inboxOffline.state());
    expect(state.flushed).toBe(2);
    expect(state.failures).toEqual([]);
    expect(state.lost).toBe(0);

    // IN ORDER, exactly once each (the idempotency key is the guarantee; the
    // DOM is the proof): first above second, one bubble per body.
    await expect(page.locator(`text=offline golden first ${RUN}`)).toHaveCount(1, {
        timeout: 10_000,
    });
    await expect(page.locator(`text=offline golden second ${RUN}`)).toHaveCount(1);
    const bodies = await page
        .locator('[data-message]')
        .allTextContents()
        // Filter by THIS run's token — the thread accumulates prior local
        // runs' golden messages between `make fresh`es (found the second
        // run after a fresh: 2 old + 2 new read as 4).
        .then((all) => all.filter((t) => t.includes(`offline golden`) && t.includes(RUN)));
    expect(bodies.length).toBe(2);
    expect(bodies[0]).toContain('first');
    expect(bodies[1]).toContain('second');

    // Drafts intact — the composition survived the whole journey.
    await expect(page.getByTestId('composer-input')).toHaveValue(
        'draft that must survive the flush',
    );

    // Nothing is left behind for the tests after this one: the box is emptied and the saved
    // draft is cleared on the server. (A draft that stays is loaded into the reply box of the
    // next test a moment after the conversation opens — while that test is typing.)
    const cleared = page.waitForResponse(
        (response) =>
            response.request().method() === 'PATCH' &&
            new URL(response.url()).pathname.endsWith('/draft') &&
            (response.request().postDataJSON() as { body: string | null }).body === null &&
            response.ok(),
    );
    await page.getByTestId('composer-input').fill('');
    await cleared;
});

test('FR-29: a SOCKET drop with live network shows the amber reconnecting pill within 2 s and recovers by itself through the sync path', async ({
    page,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    await page.evaluate(() => window.__inboxOffline.drop());
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible({ timeout: 2_000 });

    // Network is fine — the machine's own reconnect (jitter 0) heals it.
    await expect(page.getByTestId('reconnecting-pill')).toBeHidden({ timeout: 10_000 });
    expect((await page.evaluate(() => window.__inboxOffline.state())).state).toBe('online');
});

test('EC-08: 429-on-connect is HONORED — the client backs off instead of hammering, and lands when the server stops shedding', async ({
    page,
}) => {
    test.setTimeout(60_000);
    await openThread(page, 'Yonas Tesfaye');
    // A freshly opened inbox asks once more by itself, 11 s after its live connection is up
    // (SETTLED_MS). That question is no retry: let it pass, then count the retries alone.
    await expect
        .poll(() => page.evaluate(() => window.__inboxLive()?.status), { timeout: 15_000 })
        .toBe('up');
    await page.waitForTimeout(12_000);
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    const syncTimes: number[] = [];
    let shed = 2; // two 429s, then pass through
    await page.route('**/inbox/sync**', async (route) => {
        syncTimes.push(Date.now());
        if (shed > 0) {
            shed -= 1;
            await route.fulfill({
                status: 429,
                headers: { 'Retry-After': '1' },
                contentType: 'application/json',
                body: JSON.stringify({ code: 'rate_limited' }),
            });
            return;
        }
        await route.continue();
    });

    await page.evaluate(() => window.__inboxOffline.drop());
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxOffline.state())).state, {
            timeout: 20_000,
        })
        .toBe('online');

    // Three attempts total; every retry waited at least the shed's ask
    // (Retry-After 1 s, jitter ≤1 s on top) — never a hammer.
    expect(syncTimes.length).toBe(3);
    expect((syncTimes[1] ?? 0) - (syncTimes[0] ?? 0)).toBeGreaterThanOrEqual(900);
    expect((syncTimes[2] ?? 0) - (syncTimes[1] ?? 0)).toBeGreaterThanOrEqual(900);
});

test('FR-30: a build-id mismatch on sync shows the PASSIVE refresh banner — composition is never interrupted, nothing reloads on its own', async ({
    page,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    await page.getByTestId('composer-input').fill('mid-composition text the toast must not touch');

    await page.route('**/inbox/sync**', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                v: 1,
                events: [],
                next_cursor: null,
                overflow: false,
                server_now: new Date().toISOString(),
                build_id: 'a-newer-build-than-loaded',
            }),
        });
    });

    await page.evaluate(() => window.__inboxOffline.drop());
    await expect(page.getByTestId('skew-banner')).toBeVisible({ timeout: 10_000 });

    // PASSIVE: same page, same typed text, a button — not a forced reload.
    await expect(page.getByTestId('skew-refresh')).toBeVisible();
    await expect(page.getByTestId('composer-input')).toHaveValue(
        'mid-composition text the toast must not touch',
    );
    expect(page.url()).toContain('/inbox');
});

for (const [who, choice] of [
    ['Online', 'online'],
    ['Away', 'away'],
] as const) {
    test(`FR-30: the connection never drops and new page files are live — the 30-second question of a person who is ${who} brings the refresh banner, typed text stays`, async ({
        page,
    }) => {
        await openThread(page, 'Yonas Tesfaye');
        await page.getByTestId('agent-status').click();
        await page.locator(`[data-status-option="${choice}"]`).click();
        await expect(page.getByTestId('agent-status')).toContainText(who);
        await expect
            .poll(async () => (await machine(page)).state, { timeout: 15_000 })
            .toBe('online');
        await page.getByTestId('composer-input').fill('typed before the new version');

        let asked = 0;
        const answer = async (route: Route): Promise<void> => {
            const response = await route.fetch();
            const body = (await response.json()) as { build_id?: string };
            asked += 1;
            await route.fulfill({ response, json: { ...body, build_id: 'a-newer-build' } });
        };
        await page.route('**/inbox/status', answer);
        await page.route('**/inbox/status/heartbeat', answer);
        await expect(page.getByTestId('skew-banner')).toHaveCount(0);

        // The function the page's own 30-second timer calls.
        await page.evaluate(async () =>
            (
                window as unknown as { __inboxStatus: { beat(): Promise<void> } }
            ).__inboxStatus.beat(),
        );
        expect(asked).toBeGreaterThan(0);
        await expect(page.getByTestId('skew-banner')).toBeVisible();
        await expect(page.getByTestId('skew-refresh')).toBeVisible();
        await expect(page.getByTestId('composer-input')).toHaveValue(
            'typed before the new version',
        );
        expect((await machine(page)).state).toBe('online');
    });
}

test('EC-07: relative times anchor to the SERVER clock — a sync answering 2 minutes ahead moves the client offset, not the client clock', async ({
    page,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    const ownBuild = await page.locator('[data-build-id]').getAttribute('data-build-id');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    await page.route('**/inbox/sync**', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                v: 1,
                events: [],
                next_cursor: null,
                overflow: false,
                server_now: new Date(Date.now() + 120_000).toISOString(),
                build_id: ownBuild,
            }),
        });
    });

    // A page that is already reconnecting would ignore the cut and wait up to 10 s (EC-08).
    await expect.poll(async () => (await machine(page)).state, { timeout: 15_000 }).toBe('online');
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect
        .poll(
            async () => (await page.evaluate(() => window.__inboxOffline.state())).clockOffsetMs,
            { timeout: 10_000 },
        )
        .toBeGreaterThan(110_000);
});

test('BR-01: a queued send the server REFUSES on flush is reported visibly and never blocks the sends behind it — rolled back in the open, not silently dropped', async ({
    page,
    context,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    await page.getByTestId('composer-input').fill(`refused send ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await page.getByTestId('composer-input').fill(`later send ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(2);

    // First reply POST is refused; everything after passes through.
    let refused = false;
    await page.route('**/inbox/thread/*/reply', async (route) => {
        if (!refused) {
            refused = true;
            await route.fulfill({
                status: 403,
                contentType: 'application/json',
                body: JSON.stringify({ code: 'forbidden', title: 'Forbidden', status: 403 }),
            });
            return;
        }
        await route.continue();
    });

    await context.setOffline(false);
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxOffline.state())).queued, {
            timeout: 15_000,
        })
        .toBe(0);

    // The refusal is VISIBLE with its stable code; the later send landed.
    await expect(page.getByTestId('flush-failure-banner')).toBeVisible();
    await expect(page.getByTestId('flush-failure-banner')).toContainText('forbidden');
    await expect(page.locator(`text=later send ${RUN}`)).toHaveCount(1, {
        timeout: 10_000,
    });
    await expect(page.locator(`text=refused send ${RUN}`)).toHaveCount(0);
});

test('FR-29: the network goes while the page is already reconnecting — it says OFFLINE within 2 s, and comes back by itself', async ({
    page,
    context,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await page.route('**/inbox/sync**', (route) => route.abort()); // keeps it reconnecting
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible({ timeout: 2_000 });

    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    await expect(page.getByTestId('reconnecting-pill')).toHaveCount(0);

    await page.unroute('**/inbox/sync**');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));
    await context.setOffline(false);
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxOffline.state())).state, {
            timeout: 10_000,
        })
        .toBe('online');
});

/** Page state as the machine sees it. */
const machine = (page: Page) => page.evaluate(() => window.__inboxOffline.state());

/** Every reply this page tries to post, with the key that makes it a single one. */
function repliesOf(page: Page): { body: string; key: string }[] {
    const posted: { body: string; key: string }[] = [];
    page.on('request', (request) => {
        if (request.method() !== 'POST' || !/\/inbox\/thread\/[^/]+\/reply$/.test(request.url())) {
            return;
        }
        const sent = request.postDataJSON() as { body: string; idempotency_key: string };
        posted.push({ body: sent.body, key: sent.idempotency_key });
    });
    return posted;
}

// So long that the page's own next attempt never comes during the test: it STAYS reconnecting.
const NOT_IN_THIS_TEST_MS = 1_000_000_000;

test('FR-29: the internet goes away while the page is ALREADY reconnecting — the offline banner within 2 s, the page comes back live by itself, and the waiting reply is sent once', async ({
    page,
    context,
}) => {
    // The real WebSocket, with a hand on the plug.
    const sockets: WebSocketRoute[] = [];
    await page.routeWebSocket(/\/app\//, (socket) => {
        socket.connectToServer();
        sockets.push(socket);
    });
    const posted = repliesOf(page);
    await openThread(page, 'Yonas Tesfaye');
    const listening = () => page.evaluate(() => window.__inboxLive()?.status);
    await expect.poll(listening, { timeout: 15_000 }).toBe('up');
    await expect.poll(async () => (await machine(page)).state, { timeout: 20_000 }).toBe('online');

    // Only the live connection is lost: amber pill, the page plans its next attempt.
    await page.evaluate((ms) => window.__inboxOffline.setJitterMax(ms), NOT_IN_THIS_TEST_MS);
    await sockets.at(-1)?.close();
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible({ timeout: 2_000 });
    expect((await machine(page)).state).toBe('reconnecting');

    // THEN the internet itself.
    const cutAt = Date.now();
    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    expect(Date.now() - cutAt).toBeLessThan(2_000);
    await expect(page.getByTestId('reconnecting-pill')).toHaveCount(0);

    const reply = `offline after reconnecting ${RUN}`;
    await page.getByTestId('composer-input').fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    expect(posted).toEqual([]);

    // The internet is back: at once, not at the moment that was planned before the cut.
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));
    await context.setOffline(false);
    await expect.poll(async () => (await machine(page)).state, { timeout: 15_000 }).toBe('online');
    await expect(page.getByTestId('offline-banner')).toHaveCount(0);
    await expect(page.getByTestId('reconnecting-pill')).toHaveCount(0);
    await expect.poll(listening, { timeout: 15_000 }).toBe('up');

    // Sent ONCE: one request, one bubble — and one after a reload, from the server's own list.
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    const bubble = page.locator('[data-message]', { hasText: reply });
    await expect(bubble).toHaveCount(1, { timeout: 10_000 });
    expect(posted.map((sent) => sent.body)).toEqual([reply]);
    const after = await machine(page);
    expect([after.flushed, after.queued, after.lost, after.failures]).toEqual([1, 0, 0, []]);
    await page.reload();
    await page
        .locator('[data-ticket]', { hasText: 'Yonas Tesfaye' })
        .locator('[data-role="row-open"]')
        .click();
    await expect(bubble).toHaveCount(1);
});

test('FR-29: the internet goes away in the MIDDLE of a reconnect attempt and returns — the old attempt decides nothing any more, one new attempt brings the page back, the reply is sent once', async ({
    page,
    context,
}) => {
    const posted = repliesOf(page);
    await openThread(page, 'Yonas Tesfaye');
    await expect.poll(async () => (await machine(page)).state, { timeout: 20_000 }).toBe('online');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    // Until the cut, a question gets its answer only when this test says so. There can be two:
    // the page asks once by itself when its live connection is first up (liveInbox.ts).
    let answerLate: () => void = () => undefined;
    const late = new Promise<void>((resolve) => (answerLate = resolve));
    let asked = 0;
    let cut = false;
    await page.route('**/inbox/sync**', async (route) => {
        asked += 1;
        if (!cut) {
            await late;
            await route.fulfill({ status: 500, body: '' });
            return;
        }
        await route.continue();
    });

    const askedBefore = asked;
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect.poll(() => asked).toBeGreaterThan(askedBefore);
    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    cut = true;
    const askedAtTheCut = asked;
    const reply = `offline mid attempt ${RUN}`;
    await page.getByTestId('composer-input').fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);

    // The late answer of the old attempt must not touch the offline page, nor plan another
    // attempt of its own (it would come after 4 s) next to the one that the return starts.
    answerLate();
    await page.waitForTimeout(5_000);
    await expect(page.getByTestId('offline-banner')).toBeVisible();
    expect(asked).toBe(askedAtTheCut);

    await context.setOffline(false);
    await expect.poll(async () => (await machine(page)).state, { timeout: 15_000 }).toBe('online');
    await expect(page.locator('[data-message]', { hasText: reply })).toHaveCount(1, {
        timeout: 10_000,
    });
    expect(posted.map((sent) => sent.body)).toEqual([reply]);
    expect((await machine(page)).queued).toBe(0);
});

test('EC-08: a server that said "not before 6 seconds" is not asked earlier because the internet went away and came back', async ({
    page,
    context,
}) => {
    await openThread(page, 'Yonas Tesfaye');
    await expect.poll(async () => (await machine(page)).state, { timeout: 20_000 }).toBe('online');
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    // Until the cut the server refuses every question. There can be two: the page asks once by
    // itself when its live connection is first up (liveInbox.ts).
    const heardNotBefore: number[] = [];
    const askedAgain: number[] = [];
    let cut = false;
    await page.route('**/inbox/sync**', async (route) => {
        if (cut) {
            askedAgain.push(Date.now());
            await route.continue();
            return;
        }
        await route.fulfill({
            status: 429,
            headers: { 'Retry-After': '6' },
            contentType: 'application/json',
            body: JSON.stringify({ code: 'rate_limited' }),
        });
    });
    page.on('response', (response) => {
        if (response.url().includes('/inbox/sync') && response.status() === 429) {
            heardNotBefore.push(Date.now());
        }
    });
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect.poll(() => heardNotBefore.length).toBeGreaterThan(0);

    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    cut = true;
    await context.setOffline(false);
    await expect.poll(async () => (await machine(page)).state, { timeout: 20_000 }).toBe('online');
    expect((askedAgain[0] ?? 0) - (heardNotBefore.at(-1) ?? 0)).toBeGreaterThanOrEqual(5_900);
});

test('EC-07 / T-07 / FR-30: an answer that is older than one already applied changes nothing — not the clock, the place in the news, the counts or the build notice', async ({
    page,
}) => {
    // The page's own first question is answered LAST; the question of the reconnect overtakes it.
    const cursors: (string | null)[] = [];
    let releaseOld = (): void => undefined;
    const released = new Promise<void>((resolve) => (releaseOld = resolve));
    let oldArrived = false;
    await page.route('**/inbox/sync**', async (route) => {
        cursors.push(new URL(route.request().url()).searchParams.get('cursor'));
        const first = cursors.length === 1;
        const response = await route.fetch();
        const body = (await response.json()) as {
            views: { key: string; count: number }[];
            [field: string]: unknown;
        };
        if (first) {
            await released;
            await route.fulfill({ response, json: { ...body, build_id: 'the-build-before' } });
            oldArrived = true;
            return;
        }
        await route.fulfill({
            response,
            json: {
                ...body,
                events: [],
                next_cursor: 'the-newer-place',
                server_now: new Date(Date.now() + 120_000).toISOString(),
                views: body.views.map((view) => ({ ...view, count: 777 })),
            },
        });
    });
    await openThread(page, 'Yonas Tesfaye');
    await expect.poll(() => cursors.length, { timeout: 15_000 }).toBe(1);
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));

    const reconnect = async (): Promise<void> => {
        await page.evaluate(() => window.__inboxOffline.drop());
        await expect
            .poll(async () => (await machine(page)).state, { timeout: 15_000 })
            .toBe('online');
    };
    const unassigned = page.locator('[data-view="unassigned"]').first();
    await reconnect();
    expect((await machine(page)).clockOffsetMs).toBeGreaterThan(110_000);
    await expect(unassigned).toContainText('777');

    releaseOld();
    await expect.poll(() => oldArrived).toBe(true);
    await page.waitForTimeout(500);
    expect
        .soft((await machine(page)).clockOffsetMs, 'the clock went back')
        .toBeGreaterThan(110_000);
    await expect.soft(unassigned, 'the counts went back').toContainText('777');
    await expect.soft(page.getByTestId('skew-banner'), 'an old build notice').toHaveCount(0);

    const before = cursors.length;
    await reconnect();
    expect.soft(cursors[before], 'the page asked for old news again').toBe('the-newer-place');
});
