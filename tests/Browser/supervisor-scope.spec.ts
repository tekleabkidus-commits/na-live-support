import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/*
 * Doc 03 FR-03 / Doc 09 FR-20 — the supervisor page follows the viewer's customers scope. The fixture
 * company has ONE flagged customer, who has no ticket. Scope All sees that customer and no extra line.
 * Scope Own sees one line that says whose numbers these are, and a zero that is not told as "nothing".
 */
const PASSWORD = 'browser-fixture-password';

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

async function open(page: Page, email: string): Promise<void> {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/admin/ai/supervisor');
    await expect(page.getByTestId('sv-rg')).toBeVisible();
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\SupervisorScopeBrowserSeeder', '--force');
});

test('scope All: the flagged customer without a ticket is on the list, and there is no line about a scope', async ({
    page,
}) => {
    await open(page, 'supervisor-all@fixture.example');

    await expect(page.getByTestId('sv-rg-pending')).toHaveCount(1);
    await expect(page.getByTestId('sv-nav-rg')).toContainText('1 pending');
    await expect(page.getByTestId('sv-rg-scoped')).toHaveCount(0);
    await expect(page.locator('.ai-shell')).not.toContainText('in your scope');
});

test('scope All in a company with no flagged customer: the plain sentence, not the one about a scope', async ({
    page,
}) => {
    await open(page, 'supervisor-empty@fixture.example');

    await expect(page.getByTestId('sv-rg-empty')).toHaveText('No AI fires this month.');
    await expect(page.getByTestId('sv-rg-scoped')).toHaveCount(0);
});

test('scope Own: the line says whose numbers these are, and the empty list does not say "No AI fires this month"', async ({
    page,
}) => {
    await open(page, 'supervisor-own@fixture.example');

    await expect(page.getByTestId('sv-rg-pending')).toHaveCount(0);
    await expect(page.getByTestId('sv-rg-scoped')).toHaveText(
        'Only customers in your scope are listed and counted here.',
    );
    await expect(page.getByTestId('sv-nav-rg')).toContainText('0 pending in your scope');
    await expect(page.getByTestId('sv-rg-empty')).toHaveText(
        'No AI fires among the customers in your scope. This does not speak for the whole company.',
    );
    await expect(page.locator('.ai-shell')).not.toContainText('No AI fires this month');
    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.map((v) => v.id)).toEqual([]);
});

test('the decision log says whose decisions it lists: a line about the scope for scope Own, none for scope All', async ({
    page,
}) => {
    await open(page, 'supervisor-own@fixture.example');
    await page.goto('/admin/ai/decisions');
    await expect(page.getByTestId('dl-note')).toHaveText(
        'Only decisions in your scope are listed here.',
    );
    await expect(page.getByTestId('dl-empty')).toContainText(
        'Only decisions in your scope are listed here.',
    );
});

test('the decision log for scope All: the plain line under the list', async ({ page }) => {
    await open(page, 'supervisor-all@fixture.example');
    await page.goto('/admin/ai/decisions');
    await expect(page.getByTestId('dl-note')).toContainText('50 per page');
    await expect(page.locator('.ai-shell')).not.toContainText('in your scope');
});
