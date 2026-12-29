import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 05 FR-09/SEC-04 — a support account that does not work is loud: the red
 * banner in the inbox and on the Bots page, and the bell. But an account that
 * nobody ever accepted may be a stranger's: the staff never see it, and the
 * people who manage bots get a neutral line and a way to reject it. The
 * accounts are TelegramBrowserSeeder's; `accepted` says who was confirmed once.
 * The bell half is the real way: scheduled command → outbox → relay → consumer.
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

/** What the app role may not touch, the platform role sets up for the test. */
function platform(sql: string): void {
    artisan('tinker', '--execute', `DB::connection('pgsql_platform')->statement("${sql}");`);
}

function waitingSince(connection: string, minutes: number): void {
    platform(
        `UPDATE telegram_business_connections SET last_state_changed_at = clock_timestamp() - make_interval(mins => ${minutes}) WHERE connection_id = '${connection}'`,
    );
}

/** Whether an admin has confirmed this account at some time. */
function accepted(connection: string, yes: boolean): void {
    platform(
        `UPDATE telegram_business_connections SET confirmed_at = ${yes ? 'clock_timestamp()' : 'NULL'} WHERE connection_id = '${connection}'`,
    );
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\TelegramBrowserSeeder', '--force');
    accepted('fixture-conn-paused', true);
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
    waitingSince('fixture-conn-pending', 0);
    accepted('fixture-conn-pending', false);
});

// The other browser files know this account as one that has only just been connected.
test.afterAll(() => {
    waitingSince('fixture-conn-pending', 0);
    accepted('fixture-conn-pending', false);
    accepted('fixture-conn-paused', false);
});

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

            const banner = page.locator('[data-connection-alert="paused"]', {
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
            await expect(page.getByTestId('connection-alerts')).not.toContainText(
                'Pending Fixture Account',
            );

            const axe = await new AxeBuilder({ page })
                .include('[data-testid="connection-alerts"]')
                .withTags(['wcag2a', 'wcag2aa'])
                .analyze();
            expect(axe.violations.map((v) => v.id)).toEqual([]);
        });
    }
}

test('an open inbox turns red by itself when our own account comes back unconfirmed, and the bell says which one', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    // The half-minute signal only runs for somebody who is online.
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.locator('[data-connection-alert="reconnected"]')).toHaveCount(0);

    accepted('fixture-conn-pending', true); // no ten minutes for an account that is ours
    artisan('telegram:connection-watch');

    await expect(page.locator('[data-connection-alert="reconnected"]')).toContainText(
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
    accepted('fixture-conn-pending', true);

    const asked: string[] = [];
    page.on('request', (request) => {
        if (request.url().includes('/inbox/status')) asked.push(request.url());
    });
    await page.clock.runFor(95_000);
    expect(asked, 'every request keeps the session alive (Doc 02 FR-11)').toEqual([]);

    await page.mouse.move(200, 200);
    await page.mouse.move(260, 260);
    await page.clock.runFor(31_000);
    await expect(page.locator('[data-connection-alert="reconnected"]')).toBeVisible();
    expect(asked).toHaveLength(1);
});

test("a stranger's account is a neutral line on the Bots page only, and can be rejected", async ({
    page,
}) => {
    const stranger = `Fixture Stranger ${Date.now()}`;
    platform(
        `INSERT INTO telegram_business_connections (id, tenant_id, bot_id, connection_id, account_user_id, account_name, user_chat_id, state, can_reply, last_state_changed_at) SELECT gen_random_uuid(), tenant_id, bot_id, 'fixture-stranger-${Date.now()}', 900000099, '${stranger}', 900000099, 'paused', false, clock_timestamp() - interval '11 minutes' FROM telegram_business_connections WHERE connection_id = 'fixture-conn-pending'`,
    );
    await login(page);
    await page.goto('/inbox');
    await expect(page.locator('[data-connection-alert="paused"]').first()).toBeVisible();
    await expect(page.getByTestId('connection-alerts')).not.toContainText(stranger);

    for (const theme of ['light', 'dark']) {
        await page.goto('/admin/telegram/bots');
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), theme);
        const line = page.locator('[data-connection-alert="unaccepted"]', { hasText: stranger });
        await expect(line).toBeVisible();
        const [r, g] = await line.evaluate((el) =>
            (getComputedStyle(el).backgroundColor.match(/\d+/g) ?? []).map(Number),
        );
        expect(r, 'not red').toBeLessThanOrEqual((g ?? 0) + 15);
        const axe = await new AxeBuilder({ page })
            .include('[data-testid="connection-alerts"]')
            .withTags(['wcag2a', 'wcag2aa'])
            .analyze();
        expect(axe.violations.map((v) => v.id)).toEqual([]);
    }

    await page
        .locator('[data-connection-alert="unaccepted"]', { hasText: stranger })
        .getByRole('link')
        .click();
    const row = page.locator('tr[data-connection]', { hasText: stranger });
    await row.locator('[data-action="reject-paused"]').click();
    await expect(row).toHaveCount(0);
    await page.goto('/admin/telegram/bots');
    await expect(page.getByTestId('connection-alerts')).not.toContainText(stranger);
});

test('a parked message whose account is not connected says so, and stays on the page', async ({
    page,
}) => {
    const text = `parked ${Date.now()}`;
    artisan(
        'tinker',
        '--execute',
        `$c = DB::connection('pgsql_platform')->table('telegram_business_connections')->where('connection_id', 'fixture-conn-pending')->first(); $job = new App\\Jobs\\Telegram\\RouteTelegramUpdate($c->bot_id, ['update_id' => 1, 'business_message' => ['message_id' => 1, 'date' => 1754700000, 'business_connection_id' => 'fixture-gone', 'chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'Fixture'], 'text' => '${text}']]); $job->tenantId = $c->tenant_id; $job->failed(new RuntimeException('${text}'));`,
    );
    await login(page);
    await page.goto('/conversations/dead-letters');
    const row = page.locator('[data-testid^="dead-letter-row-"]', { hasText: text });
    const id = (await row.getAttribute('data-testid'))!.replace('dead-letter-row-', '');
    await page.getByTestId(`dead-letter-redrive-${id}`).click();
    await page.getByTestId(`dead-letter-confirm-yes-${id}`).click();

    await expect(page.getByTestId(`dead-letter-conflict-${id}`)).toContainText(
        'is not connected and confirmed',
    );
    await expect(row).toBeVisible();
});
