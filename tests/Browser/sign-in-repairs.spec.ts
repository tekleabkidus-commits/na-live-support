import { execFileSync } from 'node:child_process';
import { BrowserContext, expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Repair job "sign-in" (Doc 02 FR-13, Doc 07 SEC-03, Doc 07 FR-29):
 *  item 5 — "Sign out" and "Security" in the inbox top bar and on the admin
 *           screens; sign-out empties the device's offline store and works
 *           for a person who ticked "Remember me";
 *  item 7 — an inbox whose session has ended says so in one clear bar and
 *           keeps the text the agent typed;
 *  finding B (Doc 02 FR-12, Doc 07 SEC-01) — a page that has learned it is
 *           signed out hangs up its live connection at once;
 *  FR-11 ruling 2026-12-29 — an inbox left open, asking only by itself, is
 *           signed out at the idle limit and says so.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const V1440 = { width: 1440, height: 900 };

function artisan(...args: string[]): string {
    try {
        return execFileSync(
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
        ).toString();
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

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function signIn(page: Page, remember = false): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    if (remember) {
        await page.locator('input[type="checkbox"]').check();
    }
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize(V1440);
}

async function openInbox(page: Page, remember = false): Promise<void> {
    await signIn(page, remember);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect(page.getByTestId('views-rail')).toBeVisible();
}

test('item 5: the inbox top bar offers Security and Sign out; sign-out ends the session and empties the offline store', async ({
    page,
}) => {
    await openInbox(page);
    // The offline store exists on this device before sign-out (SEC-03's subject).
    await page.evaluate(
        () =>
            new Promise<void>((resolve, reject) => {
                const open = indexedDB.open('inbox-send-queue');
                open.onsuccess = () => {
                    open.result.close();
                    resolve();
                };
                open.onerror = () => reject(new Error('could not open the store'));
            }),
    );

    await page.getByTestId('profile-menu').click();
    await expect(page.getByTestId('account-security')).toHaveAttribute('href', '/security');
    await page.getByTestId('account-sign-out').click();
    await page.waitForURL((url) => url.pathname.startsWith('/login'));

    const stores = await page.evaluate(async () =>
        (await indexedDB.databases()).map((d) => d.name),
    );
    expect(stores).not.toContain('inbox-send-queue');

    await page.goto('/inbox');
    await expect(page).toHaveURL(/\/login/);
});

/** One reply typed and sent while the network is cut: it waits on this device. */
async function queueOneReply(page: Page, context: BrowserContext): Promise<void> {
    await openInbox(page);
    // Any ticket will do: the first view that has one (other tests move tickets about).
    const open = page.locator('[data-ticket] [data-role="row-open"]').first();
    const views = page.locator('[data-view]');
    for (let i = 0; i < (await views.count()) && !(await open.isVisible()); i++) {
        await views.nth(i).click();
        await open.waitFor({ state: 'visible', timeout: 3_000 }).catch(() => undefined);
    }
    await open.click();
    await expect(page.getByTestId('composer')).toBeVisible();
    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible();
    await page.getByTestId('composer-input').fill('a reply that waits for the network');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
}

const waitingOnDevice = (page: Page): Promise<number> =>
    page.evaluate(
        () =>
            new Promise<number>((resolve) => {
                const open = indexedDB.open('inbox-send-queue');
                open.onerror = () => resolve(-1);
                open.onsuccess = () => {
                    const db = open.result;
                    const name = db.objectStoreNames[0];
                    if (name === undefined) {
                        db.close();
                        resolve(0);
                        return;
                    }
                    const count = db.transaction(name).objectStore(name).count();
                    count.onsuccess = () => {
                        db.close();
                        resolve(count.result);
                    };
                };
            }),
    );

test('review C: a sign-out that does not reach the server deletes nothing — the waiting reply is still there', async ({
    page,
    context,
}) => {
    await queueOneReply(page, context);

    await page.getByTestId('profile-menu').click();
    await page.getByTestId('account-sign-out').click();
    // The warning (next test) stands in the way; the person insists.
    await page
        .getByTestId('account-sign-out-anyway')
        .click({ timeout: 3_000 })
        .catch(() => undefined);

    await expect(page.getByTestId('account-sign-out-failed')).toBeVisible();
    await expect(page).toHaveURL(/\/inbox/);
    expect(await waitingOnDevice(page)).toBe(1);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
});

test('review C: with replies waiting, Sign out first says so; "Stay" keeps everything, "Sign out and delete them" signs out', async ({
    page,
    context,
}) => {
    await queueOneReply(page, context);
    // Online again for the sign-out itself; the reply is held back so it still waits.
    await page.route('**/inbox/thread/*/reply', (route) =>
        route.request().method() === 'POST' ? route.abort() : route.continue(),
    );
    await context.setOffline(false);

    await page.getByTestId('profile-menu').click();
    await page.getByTestId('account-sign-out').click();
    await expect(page.getByTestId('account-unsent-warning')).toContainText('1');
    await expect(page).toHaveURL(/\/inbox/);

    await page.getByTestId('account-stay').click();
    await expect(page.getByTestId('account-unsent-warning')).toHaveCount(0);
    expect(await waitingOnDevice(page)).toBe(1);

    await page.getByTestId('account-sign-out').click();
    await page.getByTestId('account-sign-out-anyway').click();
    await page.waitForURL((url) => url.pathname.startsWith('/login'));
    const stores = await page.evaluate(async () =>
        (await indexedDB.databases()).map((d) => d.name),
    );
    expect(stores).not.toContain('inbox-send-queue');
});

test('item 5: sign-out works for a person who ticked "Remember me", and the remember cookie no longer signs in', async ({
    page,
    context,
}) => {
    await openInbox(page, true);
    // Both cookies of "Remember me": the remember cookie and the sign-in-time cookie.
    const held = (await context.cookies()).filter(
        (c) => c.name.startsWith('remember_') || c.name === 'na_remember_since',
    );
    expect(held, 'both remember cookies were issued at sign-in').toHaveLength(2);

    await page.getByTestId('profile-menu').click();
    await page.getByTestId('account-sign-out').click();
    await page.waitForURL((url) => url.pathname.startsWith('/login'));

    // Put the OLD remember cookie back, as a thief holding a copy would.
    await context.addCookies(held);
    await page.goto('/inbox');
    await expect(page).toHaveURL(/\/login/);
});

test('item 5: an admin screen offers Security and Sign out too', async ({ page }) => {
    await signIn(page);
    for (const path of ['/admin/staff', '/admin/organization', '/admin/kb']) {
        await page.goto(path);
        await expect(page.getByTestId('account-security'), path).toBeVisible();
        await expect(page.getByTestId('account-sign-out'), path).toBeVisible();
    }
    await page.getByTestId('account-sign-out').click();
    await page.waitForURL((url) => url.pathname.startsWith('/login'));
    await page.goto('/admin/staff');
    await expect(page).toHaveURL(/\/login/);
});

test('item 7: when the session has ended the inbox shows one clear bar and keeps the typed text', async ({
    page,
    context,
}) => {
    await openInbox(page);
    await page.locator('[data-view="unassigned"]').first().click();
    await page.locator('[data-ticket] [data-role="row-open"]').first().click();
    await expect(page.getByTestId('thread-pane')).toBeVisible();
    const composer = page.getByTestId('composer-input');
    await expect(composer).toBeVisible();
    // The draft autosave answers with a fresh session cookie; let it land first,
    // or it would put the cookie back after the session "ends" below.
    const draftSaved = page.waitForResponse(
        (r) => r.url().includes('/draft') && r.request().method() === 'PATCH',
    );
    await composer.fill('my half-written answer');
    await draftSaved;
    await expect(page.getByTestId('signed-out-bar')).toHaveCount(0);

    // The session ends (idle limit, forced sign-out…): the cookies no longer open
    // the door. Any other answer still on its way can re-set the cookie, so the
    // step repeats until the server has really refused a list request.
    const views = ['[data-view]:not([data-view="unassigned"])', '[data-view="unassigned"]'];
    let turn = 0;
    await expect(async () => {
        await context.clearCookies();
        await page
            .locator(views[turn++ % 2] ?? '')
            .first()
            .click();
        await expect(page.getByTestId('signed-out-bar')).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });

    const bar = page.getByTestId('signed-out-bar');
    await expect(bar).toBeVisible();
    await expect(bar).toContainText('You are signed out.');
    await expect(bar.getByRole('link')).toHaveAttribute('href', '/login');
    await expect(page.getByTestId('signed-out-bar')).toHaveCount(1);
    await expect(composer).toHaveValue('my half-written answer');
});

type LiveView = { channels: string[] } | null;
const liveView = (page: Page): Promise<LiveView> =>
    page.evaluate(() => (window as unknown as { __inboxLive: () => LiveView }).__inboxLive());

test('finding B: a page that learns it is signed out hangs up its live connection at once — nothing more arrives on it', async ({
    page,
    context,
}) => {
    // Sign in on one tab and close it: its own connection is not this test's
    // subject. The inbox is opened in a fresh tab whose sockets are all watched.
    const first = await context.newPage();
    await signIn(first);
    await first.close();
    await page.setViewportSize(V1440);
    const sockets: { closed: boolean }[] = [];
    page.on('websocket', (socket) => {
        const entry = { closed: false };
        sockets.push(entry);
        socket.on('close', () => (entry.closed = true));
    });
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect(page.getByTestId('views-rail')).toBeVisible();
    await expect
        .poll(() => liveView(page).then((live) => live?.channels.length ?? 0), {
            message: 'the page never got its live connection',
            timeout: 15_000,
        })
        .toBeGreaterThan(0);
    expect(sockets.length, 'the inbox opened no socket').toBeGreaterThan(0);
    expect(sockets.some((socket) => !socket.closed)).toBe(true);

    const views = ['[data-view="unassigned"]', '[data-view]:not([data-view="unassigned"])'];
    let turn = 0;
    await expect(async () => {
        await context.clearCookies();
        await page
            .locator(views[turn++ % 2] ?? '')
            .first()
            .click();
        await expect(page.getByTestId('signed-out-bar')).toBeVisible({ timeout: 2_000 });
    }).toPass({ timeout: 20_000 });

    // Signed out is known: the socket is closed and the page listens to nothing.
    await expect.poll(() => sockets.every((socket) => socket.closed)).toBe(true);
    expect(await liveView(page)).toBeNull();
});

/** Moves the idle clock of every session of the fixture agent back by nine hours. */
function ageSessions(): void {
    artisan(
        'tinker',
        '--execute',
        `
        $tenant = \\Illuminate\\Support\\Facades\\DB::connection('pgsql_platform')->table('tenants')->where('name','Fixture Operator A')->first();
        app(\\App\\Support\\Tenancy\\TenantContext::class)->bind($tenant->id, \\App\\Support\\Tenancy\\ResolutionSource::Console);
        app(\\App\\Support\\Tenancy\\RlsSession::class)->set($tenant->id);
        $agent = \\App\\Models\\User::query()->where('email','agent@fixture.example')->firstOrFail();
        $redis = \\Illuminate\\Support\\Facades\\Redis::connection(config('session.connection'));
        foreach (app(\\App\\Support\\Auth\\Sessions\\SessionRegistry::class)->liveSessionsFor($tenant->id, $agent->identifier()) as $id) {
            $key = \\App\\Support\\Auth\\Sessions\\TenantPrefixedSessionHandler::keyFor($tenant->id, $id);
            $data = json_decode((string) $redis->get($key), true);
            if (! is_array($data)) { continue; }
            $data['auth.last_activity_at'] = now()->subHours(9)->toIso8601String();
            $redis->setex($key, 3600, json_encode($data));
        }
        `,
    );
}

test("FR-11 ruling: an inbox left open — only the page's own requests, nobody working — is signed out at the idle limit and says so", async ({
    page,
}) => {
    await openInbox(page);
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');

    // Nobody touches the page for "nine hours" (the clock of the stored session
    // is moved back; an answer on its way can write the old clock again, so the
    // step repeats). The page's own heartbeat is the only thing that asks.
    await expect(async () => {
        ageSessions();
        await page.evaluate(async () => {
            const xsrf = decodeURIComponent(/XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '');
            await fetch('/inbox/status/heartbeat', {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
            });
        });
        // The page learns it from its own next question (the bar), or from the
        // cut live connection (it goes to the sign-in page). Both say "signed out".
        await expect(
            page.getByTestId('signed-out-bar').or(page.locator('#login-email')),
        ).toBeVisible({ timeout: 6_000 });
    }).toPass({ timeout: 40_000 });

    await page.goto('/inbox');
    await expect(page).toHaveURL(/\/login/);
});

test('second review 4: while a sign-out is on its way the page does not reload itself — the waiting replies are deleted and the person lands on the sign-in page', async ({
    page,
    context,
}) => {
    await queueOneReply(page, context);
    await page.route('**/inbox/thread/*/reply', (route) =>
        route.request().method() === 'POST' ? route.abort() : route.continue(),
    );
    await context.setOffline(false);

    // The sign-out answer is slow; meanwhile the page hears that its session ended.
    await page.route('**/logout', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 3_000));
        await route.continue();
    });
    await page.getByTestId('profile-menu').click();
    await page.getByTestId('account-sign-out').click();
    await page.getByTestId('account-sign-out-anyway').click();
    await page.route('**/inbox/sync**', (route) => route.fulfill({ status: 401, body: '{}' }));
    await page.evaluate(() => {
        window.__inboxOffline.setJitterMax(0);
        window.__inboxOffline.drop();
    });

    await page.waitForURL((url) => url.pathname.startsWith('/login'), { timeout: 15_000 });
    const stores = await page.evaluate(async () =>
        (await indexedDB.databases()).map((d) => d.name),
    );
    expect(stores).not.toContain('inbox-send-queue');
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.goto('/inbox');
    await expect(page).toHaveURL(/\/login/);
});

test("second review 5: a button pressed without mouse or key (a screen reader, voice control) is the person's action — its request is not marked as the page's own", async ({
    page,
}) => {
    await openInbox(page);
    // Longer than the time a request can still follow the last touch.
    await page.waitForTimeout(11_000);

    const listRequest = page.waitForRequest((request) =>
        new URL(request.url()).pathname.startsWith('/inbox/list'),
    );
    // A click EVENT only: no pointer, no key — what assistive software sends.
    await page.evaluate(() =>
        document.querySelector<HTMLElement>('[data-view="unassigned"]')?.click(),
    );
    expect((await listRequest).headers()['x-background-request']).toBeUndefined();
});
