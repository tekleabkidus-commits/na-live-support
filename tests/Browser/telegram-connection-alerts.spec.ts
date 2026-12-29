import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 05 FR-09/SEC-04 — a support account that does not work is loud: the red
 * banner in the inbox and on the Bots page, and the bell. The accounts are
 * TelegramBrowserSeeder's: 'Fixture VIP Account' is paused and was never
 * confirmed, 'Pending Fixture Account' waits for confirmation. The bell half
 * is the real way: scheduled command → outbox → relay → inbox consumer.
 */

const PASSWORD = 'browser-fixture-password';
const ADMIN_EMAIL = 'agent@fixture.example';

function artisan(...args: string[]): string {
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
        { encoding: 'utf8' },
    );
}

/** The database stamps the start of a wait; the platform role moves it for the test. */
function waitingSince(connection: string, minutes: number): void {
    artisan(
        'tinker',
        '--execute',
        `DB::connection('pgsql_platform')->update("UPDATE telegram_business_connections SET last_state_changed_at = clock_timestamp() - make_interval(mins => ?) WHERE connection_id = ?", [${minutes}, '${connection}']);`,
    );
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\TelegramBrowserSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
    waitingSince('fixture-conn-pending', 0);
});

// The other browser files know this account as one that has only just been connected.
test.afterAll(() => waitingSince('fixture-conn-pending', 0));

async function login(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(ADMIN_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

for (const theme of ['light', 'dark'] as const) {
    for (const [name, path] of [
        ['the Bots page', '/admin/telegram/bots'],
        ['the inbox', '/inbox'],
    ] as const) {
        test(`${name} shows the red banner, readable, in ${theme}`, async ({ page }) => {
            await login(page);
            await page.goto(path);
            await page.evaluate(
                (t) => document.documentElement.setAttribute('data-theme', t),
                theme,
            );

            const banner = page.locator('[data-connection-alert="paused_unconfirmed"]', {
                hasText: 'Fixture VIP Account',
            });
            await expect(banner).toBeVisible();
            await expect(banner.getByRole('link')).toHaveAttribute(
                'href',
                '/admin/telegram/connections',
            );
            // Really red — not a colour name nobody defined.
            const [r, g, b] = await banner.evaluate((el) =>
                (getComputedStyle(el).backgroundColor.match(/\d+/g) ?? []).map(Number),
            );
            expect(r).toBeGreaterThan((g ?? 0) + 15);
            expect(r).toBeGreaterThan((b ?? 0) + 15);

            // An account that was connected a moment ago is normal.
            await expect(page.locator('[data-connection-alert="pending"]')).toHaveCount(0);

            const axe = await new AxeBuilder({ page })
                .include('[data-testid="connection-alerts"]')
                .withTags(['wcag2a', 'wcag2aa'])
                .analyze();
            expect(axe.violations.map((v) => v.id)).toEqual([]);
        });
    }
}

test('an open inbox turns red by itself after ten minutes, and the bell says which account waits', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    // The half-minute signal only runs for somebody who is online.
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.locator('[data-connection-alert="pending"]')).toHaveCount(0);

    waitingSince('fixture-conn-pending', 11);
    artisan('telegram:connection-watch');

    await expect(page.locator('[data-connection-alert="pending"]')).toContainText(
        'Pending Fixture Account',
        { timeout: 45_000 },
    );

    const row = page.locator('[data-bell-row="notify.telegram.connection_pending"]').first();
    await expect(async () => {
        await page.getByTestId('notification-bell').click();
        try {
            await expect(row).toContainText('Pending Fixture Account', { timeout: 2_000 });
        } catch (e) {
            await page.getByTestId('notification-bell').click(); // close it, look again
            throw e;
        }
    }).toPass({ timeout: 30_000 });

    await row.click();
    await page.waitForURL('**/admin/telegram/bots');
});

test('somebody who is not online sees it too — but an empty chair asks nothing, so it is still signed out', async ({
    page,
}) => {
    await login(page);
    await page.clock.install();
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="offline"]').click();
    await page.clock.runFor(31_000); // the check that follows this click
    waitingSince('fixture-conn-pending', 11);

    const asked: string[] = [];
    page.on('request', (request) => {
        if (request.url().includes('/inbox/status')) asked.push(request.url());
    });
    await page.clock.runFor(95_000);
    expect(asked, 'every request keeps the session alive (Doc 02 FR-11)').toEqual([]);

    await page.mouse.move(200, 200);
    await page.mouse.move(260, 260);
    await page.clock.runFor(31_000);
    await expect(page.locator('[data-connection-alert="pending"]')).toBeVisible();
    expect(asked).toHaveLength(1);
});
