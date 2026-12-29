import { execFileSync } from 'node:child_process';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Repair job "sign-in" (Doc 02 FR-13, Doc 07 SEC-03, Doc 07 FR-29):
 *  item 5 — "Sign out" and "Security" in the inbox top bar and on the admin
 *           screens; sign-out empties the device's offline store and works
 *           for a person who ticked "Remember me";
 *  item 7 — an inbox whose session has ended says so in one clear bar and
 *           keeps the text the agent typed.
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

test('item 5: sign-out works for a person who ticked "Remember me", and the remember cookie no longer signs in', async ({
    page,
    context,
}) => {
    await openInbox(page, true);
    const before = (await context.cookies()).find((c) => c.name.startsWith('remember_'));
    expect(before, 'the remember cookie was issued at sign-in').toBeTruthy();

    await page.getByTestId('profile-menu').click();
    await page.getByTestId('account-sign-out').click();
    await page.waitForURL((url) => url.pathname.startsWith('/login'));

    // Put the OLD remember cookie back, as a thief holding a copy would.
    if (before) {
        await context.addCookies([before]);
    }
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
