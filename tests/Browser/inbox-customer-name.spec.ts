import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 08 FR-01 where agents read it (Doc 07 FR-09): the inbox row and the open
 * ticket name a Telegram customer — staff-set name, then first + last name,
 * then username, then "Customer #short-id". A name is never a verification (N-06).
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'customer-names@fixture.example';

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

test.beforeEach(async ({ page }) => {
    artisan('db:seed', '--class=Database\\Seeders\\CustomerNameBrowserSeeder', '--force');
    artisan('auth:session-inspect', 'clear-throttle');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/inbox');
    await dismissCoachMarks(page);
});

const rowName = (page: Page, ticket: number) =>
    page.locator('[data-ticket]', { hasText: `#${ticket}` }).locator('[data-role="customer-name"]');

async function openTicket(page: Page, ticket: number): Promise<void> {
    await page
        .locator('[data-ticket]', { hasText: `#${ticket}` })
        .locator('[data-role="row-open"]')
        .click();
}

test('FR-01: the list and the open ticket show the Telegram name, else the username, else "Customer #short-id" — and never "verified"', async ({
    page,
}) => {
    const expected: [number, string | RegExp][] = [
        [15001, 'Abel Tesfaye'],
        [15002, '@fixture_nameless'],
        [15003, /^Customer #[0-9a-f]{4}$/],
    ];
    for (const [ticket, name] of expected) {
        await expect(rowName(page, ticket)).toHaveText(name);
        await openTicket(page, ticket);
        await expect(page.getByTestId('thread-customer-name')).toHaveText(name);
    }
    await expect(page.locator('body')).not.toContainText(/verified/i);

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);
});

test('FR-01: a name staff type comes first — in the open ticket at once, and in the list', async ({
    page,
}) => {
    await openTicket(page, 15001);
    await page.getByTestId('tab-customer').click();
    // The box edits the STAFF name, still empty (A13): the Telegram name is not copied into it.
    await expect(page.getByTestId('shell-head')).toContainText('No name yet');
    await page.getByTestId('shell-head').click();
    await expect(page.getByTestId('edit-display_name')).toHaveValue('');
    // Enter with nothing typed changes nothing.
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('thread-customer-name')).toHaveText('Abel Tesfaye');
    await page.getByTestId('shell-head').click();
    await page.getByTestId('edit-display_name').fill('Ato Abel');
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('thread-customer-name')).toHaveText('Ato Abel');
    await expect(async () => {
        await page.reload();
        await expect(rowName(page, 15001)).toHaveText('Ato Abel', { timeout: 2000 });
    }).toPass({ timeout: 20_000 });
});
