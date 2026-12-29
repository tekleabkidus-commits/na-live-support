import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 07 FR-09/FR-26 (ruling 2026-12-29): a staff reply that did not go out is visible OUTSIDE the
 * conversation — a mark on the ticket's row, and a line in the bell of the person who wrote it.
 * Which row is marked and whose bell rings is proven in FailedReplyTest; this is what the eye sees.
 */

function artisan(...args: string[]): void {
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
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

test.beforeEach(async ({ page }) => {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
});

test('FR-09: the row of a ticket whose reply failed says so in words, a row without a failure does not', async ({
    page,
}) => {
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    // #4832's seeded reply failed (the customer blocked the business); #4801 has no reply at all.
    const row = (ticket: number) => page.locator('[data-ticket]', { hasText: `#${ticket}` });
    await expect(row(4832).locator('[data-role="reply-failed"]')).toHaveText('! Reply failed');
    await expect(row(4801)).toBeVisible();
    await expect(row(4801).locator('[data-role="reply-failed"]')).toHaveCount(0);

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);
});

test('FR-26: the bell names the ticket whose reply failed, and opens it in place', async ({
    page,
}) => {
    // The server's own answer, reduced to the seeded #4801 row with its category changed. The specs that ran
    // before may have left REAL bells of this kind, for other tickets.
    await page.route('**/inbox/notifications', async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as {
            notifications: { category: string; ticket_number: number | string | null }[];
        };
        body.notifications = body.notifications
            .filter((line) => line.category === 'notify.inbox.assignment' && Number(line.ticket_number) === 4801)
            .map((line) => ({ ...line, category: 'notify.inbox.reply_failed' }));
        await route.fulfill({ response, json: body });
    });
    await page.goto('/inbox');
    await dismissCoachMarks(page);

    await page.getByTestId('notification-bell').click();
    const line = page.locator('[data-bell-row="notify.inbox.reply_failed"]').first();
    await expect(line).toContainText('Your reply on #4801 failed — open it to see why');
    await line.click();
    await expect(page.getByTestId('thread-pane')).toBeVisible();
});
