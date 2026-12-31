import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/*
 * Doc 17 FR-14 to FR-16, sections 8, 13 and 14: data packages and erasure with two people. The
 * customers come from PrivacyBrowserSeeder and are invented; "Marta" is the one erased here.
 */

const ASKS = 'officer-fixture@fixture.example';
const DECIDES = 'second-fixture@fixture.example';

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

async function login(page: Page, email: string): Promise<void> {
    await page.context().clearCookies();
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function choose(page: Page, name: string): Promise<void> {
    await page.getByTestId('find-customer').fill(name);
    await page.getByTestId('found-customers').getByRole('button').first().click();
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\AuditBrowserSeeder', '--force');
});
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

test('FR-15, SEC-04, AC-05: one person asks, another approves by typing the reference, and the report shows nothing left', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page, ASKS);
    await page.goto('/admin/privacy/erasures');
    await page.getByTestId('erasure-new').click();
    await choose(page, 'Marta');
    await expect(page.getByTestId('erasure-form')).toContainText('Marta Fixture');
    await page.getByTestId('erasure-notes').fill('[FIXTURE] Asked in the chat, checked by a call.');
    await page.getByTestId('erasure-send').click();
    const notice = page.getByTestId('erasure-notice');
    await expect(notice).toContainText('ERA-');
    const reference = /ERA-[0-9a-f]+/.exec((await notice.textContent()) ?? '')?.[0] ?? '';

    // Whoever asked is offered no approval.
    await page.getByRole('link', { name: reference }).click();
    await expect(page.getByTestId('erasure-cancel')).toBeVisible();
    await expect(page.getByTestId('erasure-approve')).toHaveCount(0);
    const address = page.url();

    await login(page, DECIDES);
    await page.goto(address);
    await expect(page.getByTestId('erasure-goes')).toContainText('Messages');
    await expect(page.getByTestId('erasure-stays')).toContainText('Audit entries');
    await page.getByTestId('erasure-approve').click();
    await page.getByTestId('approve-reference').fill('ERA-wrong');
    await expect(page.getByTestId('decision-go')).toBeDisabled();
    await page.getByTestId('approve-reference').fill(reference);
    await page.getByTestId('decision-go').click();

    // The queue does the work; the page follows it by itself.
    await expect(page.getByTestId('erasure-report')).toBeVisible({ timeout: 60_000 });
    await expect(page.getByTestId('erasure-status')).toHaveText('Erased and checked');
    await expect(page.getByTestId('erasure-head')).not.toContainText('Marta');
    const report = await page.request.get(
        (await page.getByTestId('report-pdf').getAttribute('href')) ?? '',
    );
    expect(report.headers()['content-type']).toBe('application/pdf');
});

test('EC-05, FR-16: an open ticket and a legal hold are named, and stop the approval', async ({
    page,
}) => {
    await login(page, ASKS);
    await page.goto('/admin/privacy/erasures');
    await page
        .getByTestId('erasures-table')
        .locator('tr', { hasText: 'Biruk Fixture' })
        .getByRole('link')
        .click();
    const blockers = page.getByTestId('erasure-blockers');
    await expect(blockers).toContainText('Ticket #');
    await expect(blockers).toContainText('A court asked for this chat');
    await expect(page.getByTestId('erasure-approve')).toBeDisabled();
});

test('FR-14: a package is built in the background, and only whoever asked can download it', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await login(page, ASKS);
    await page.goto('/admin/privacy/exports');
    const rows = page.getByTestId('packages-table').locator('tbody tr');
    await expect(rows.first()).toBeVisible();
    const before = await rows.count();
    await page.getByTestId('package-new').click();
    await choose(page, 'Selam');
    await page.getByTestId('package-start').click();
    await expect(rows).toHaveCount(before + 1);
    await expect(rows.first()).toHaveAttribute('data-status', 'ready', { timeout: 45_000 });
    await expect(rows.first().getByTestId('package-download')).toBeVisible();

    await login(page, DECIDES);
    await page.goto('/admin/privacy/exports');
    await expect(rows.first()).toContainText('Only Hana Fixture can download it');
    await expect(rows.first().getByTestId('package-download')).toHaveCount(0);
});

test('sections 13 and 14: the pages have no accessibility fault in light and dark, and fit a phone', async ({
    page,
}) => {
    test.setTimeout(120_000);
    await login(page, ASKS);
    await page.goto('/admin/privacy/erasures');
    const open =
        (await page
            .getByTestId('erasures-table')
            .locator('tr', { hasText: 'Biruk Fixture' })
            .getByRole('link')
            .getAttribute('href')) ?? '';
    await page.getByTestId('erasures-closed').click();
    const closed =
        (await page
            .getByTestId('erasures-table')
            .locator('tr[data-status="completed"] a')
            .first()
            .getAttribute('href')) ?? '';
    for (const url of ['/admin/privacy/erasures', open, closed, '/admin/privacy/exports']) {
        await page.goto(url);
        await page.waitForLoadState('networkidle');
        for (const theme of ['light', 'dark']) {
            await page.evaluate(
                (t) => document.documentElement.setAttribute('data-theme', t),
                theme,
            );
            const { violations } = await new AxeBuilder({ page })
                .withTags(['wcag2a', 'wcag2aa'])
                .analyze();
            expect(violations, `${url} ${theme}: ${violations.map((v) => v.id).join()}`).toEqual(
                [],
            );
        }
        await page.setViewportSize({ width: 375, height: 812 });
        const spill = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(spill, url + ' at 375').toBeLessThanOrEqual(0);
        await page.setViewportSize({ width: 1280, height: 900 });
    }
});
