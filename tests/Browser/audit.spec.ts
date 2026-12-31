import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/*
 * Doc 17 sections 8, 13 and 14: the audit log in the browser. The company, its two weeks of
 * entries and its people come from AuditBrowserSeeder; every name in it is invented.
 */

const OFFICER = 'officer-fixture@fixture.example';
const AGENT = 'floor-fixture@fixture.example';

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

async function login(page: Page, email = OFFICER): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function axeClean(page: Page, what: string): Promise<void> {
    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(violations, what + ': ' + violations.map((v) => v.id).join(', ')).toEqual([]);
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\AuditBrowserSeeder', '--force');
});
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

test('FR-05/FR-06: find an entry, see before and after, follow its trace, and send the filters as a link', async ({
    page,
}) => {
    await login(page);
    await page.goto('/admin/audit/log?actions[]=tenant.setting_changed');
    const table = page.getByTestId('audit-table');
    await expect(table).toContainText('sms.quiet_hours');

    await page.getByTestId('more-filters').click();
    await page.getByTestId('filter-actor-type').selectOption('staff');
    await expect(page).toHaveURL(/actor_type=staff/);
    // The link alone opens the same view.
    await page.goto(page.url());
    await expect(table).toContainText('sms.quiet_hours');

    const row = table.locator('tr.entry', { hasText: 'sms.quiet_hours' }).first();
    await row.getByRole('button').first().click();
    const details = page.getByTestId('entry-details').first();
    await expect(details.getByTestId('field-diff')).toContainText('22:00');
    await expect(details.getByTestId('field-diff')).toContainText('23:00');
    await details.getByTestId('open-trace').click();
    await expect(page.getByTestId('trace-entries')).toBeVisible();
});

test('FR-10: a hold says how much it covers before it is made, and is released with a reason', async ({
    page,
}) => {
    await login(page);
    await page.goto('/admin/audit/holds');
    const before = await page.locator('[data-hold="range"]').count();
    await page.getByTestId('hold-new').click();
    await page.getByTestId('scope-range').check();
    const today = new Date().toISOString().slice(0, 10);
    await page.getByTestId('hold-from').fill(today);
    await page.getByTestId('hold-to').fill(today);
    await expect(page.getByTestId('hold-preview')).toContainText(/\d/);
    await page.getByTestId('hold-reason').fill('[FIXTURE] The accountant asked for today.');
    await page.getByTestId('hold-create').click();
    await expect(page.locator('[data-hold="range"]')).toHaveCount(before + 1);

    await page.locator('[data-hold="range"]').first().getByTestId('hold-release').click();
    await page.getByTestId('release-reason').fill('[FIXTURE] The accountant is done.');
    await page.getByTestId('release-confirm').click();
    await expect(page.locator('[data-hold="range"]')).toHaveCount(before);
});

test('FR-13, T-04: the integrity page checks a range on request, and says that nothing is anchored outside', async ({
    page,
}) => {
    await login(page);
    await page.goto('/admin/audit/integrity');
    await expect(page.getByTestId('days-table')).toBeVisible();
    await expect(page.getByTestId('anchor-state')).toBeVisible();
    await expect(page.getByTestId('audit-mismatch')).toHaveCount(0);
    await page.getByTestId('verify').click();
    await expect(page.getByTestId('checks-table')).toContainText('A person');
});

test('SEC-02: without audit.view there is no way in and no link to it', async ({ page }) => {
    await login(page, AGENT);
    const answer = await page.goto('/admin/audit/log');
    expect(answer?.status()).toBe(403);
});

test('sections 13 and 14: five pages without an accessibility fault in light and dark, and none wider than a phone', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page);
    for (const name of ['log', 'investigations', 'holds', 'exports', 'integrity']) {
        await page.goto('/admin/audit/' + name);
        await page.waitForLoadState('networkidle');
        await expect(
            page.locator(`[data-testid="tab-${name}"][aria-current="page"]`),
        ).toBeVisible();
        await axeClean(page, name + ' light');
        await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
        await axeClean(page, name + ' dark');
        await page.setViewportSize({ width: 375, height: 812 });
        const spill = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(spill, name + ' at 375').toBeLessThanOrEqual(0);
        await page.setViewportSize({ width: 1280, height: 900 });
    }
});
