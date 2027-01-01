// Doc 02 FR-14/FR-15 (your own password) and FR-08 (an admin clears a colleague's two-factor),
// pressed on the real screens, with the banners of Doc 01 §8 and FS-03. The rules are proven in
// tests/Feature and tests/Security; this file proves that a person can reach them, read the
// answers, and get on with their work.
import { execFileSync } from 'node:child_process';

import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

const PASSWORD = 'browser-fixture-password';
const ADMIN = 'staffsec-admin@fixture.example';
const MANAGER = 'staffsec-manager@fixture.example';
const LOST_PHONE = 'staffsec-twofactor@fixture.example';
const EXPIRED = 'staffsec-expired@fixture.example';

function artisan(...args: string[]): void {
    execFileSync(
        'docker',
        ['compose', '-f', 'docker/compose.yaml', 'exec', '-T', 'app', 'php', 'artisan', ...args],
        { stdio: 'pipe' },
    );
}

async function signIn(page: Page, email: string, password = PASSWORD): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(password);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !['/login', '/'].includes(url.pathname));
}

async function expectAxeClean(page: Page): Promise<void> {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
        .analyze();
    expect(results.violations, JSON.stringify(results.violations, null, 2)).toEqual([]);
}

test.describe.configure({ mode: 'serial' });

test.beforeEach(() => {
    artisan('db:seed', '--class=Database\\Seeders\\StaffSecurityBrowserSeeder', '--force');
    artisan('auth:session-inspect', 'clear-throttle');
});

test('an expired password leads to the card, and the card leads back to work', async ({ page }) => {
    await signIn(page, EXPIRED);
    expect(new URL(page.url()).pathname).toBe('/security');
    await expect(page.getByTestId('password-expired')).toBeVisible();
    // Nothing else on the page answers yet, so nothing else is shown.
    await expect(page.getByTestId('two-factor-card')).toHaveCount(0);
    await expect(page.getByTestId('devices-load-failed')).toHaveCount(0);
    await expect(page.getByTestId('password-needs').getByRole('listitem').first()).toBeVisible();
    await expectAxeClean(page);

    const fresh = `A-Card-Chosen-${Date.now().toString(36)}`;

    // The page itself notices two different passwords; the server names a short one and a wrong one.
    await page.locator('#current-password').fill(PASSWORD);
    await page.locator('#change-password').fill(fresh);
    await page.locator('#repeat-password').fill(`${fresh}x`);
    await page.getByTestId('password-submit').click();
    await expect(page.getByTestId('repeat-password-error')).not.toBeEmpty();

    await page.locator('#change-password').fill('short');
    await page.locator('#repeat-password').fill('short');
    await page.getByTestId('password-submit').click();
    await expect(page.getByTestId('new-password-error')).not.toBeEmpty();
    await expect(page.getByTestId('repeat-password-error')).toBeEmpty();

    await page.locator('#current-password').fill('not-my-password');
    await page.locator('#change-password').fill(fresh);
    await page.locator('#repeat-password').fill(fresh);
    await page.getByTestId('password-submit').click();
    await expect(page.getByTestId('current-password-error')).not.toBeEmpty();

    await page.locator('#current-password').fill(PASSWORD);
    await page.getByTestId('password-submit').click();
    await expect(page.getByTestId('password-changed')).not.toBeEmpty();
    await expect(page.getByTestId('password-expired')).toHaveCount(0);
    await expect(page.getByTestId('devices-table')).toBeVisible();
    await expect(page.getByTestId('two-factor-card')).toBeVisible();
    await expect(page.locator('#current-password')).toHaveValue('');

    await page.getByTestId('password-changed').getByRole('link').click();
    await page.waitForURL('**/admin/staff');
});

test('changing the password signs the other browser out and the list shows it', async ({
    page,
    browser,
}) => {
    await signIn(page, MANAGER);
    const elsewhere = await browser.newContext({ ignoreHTTPSErrors: true });
    const other = await elsewhere.newPage();
    await signIn(other, MANAGER);

    await page.goto('/security');
    await expect(page.getByTestId('device-row')).not.toHaveCount(0);

    const fresh = `A-Shared-Desk-${Date.now().toString(36)}`;
    await page.locator('#current-password').fill(PASSWORD);
    await page.locator('#change-password').fill(fresh);
    await page.locator('#repeat-password').fill(fresh);
    await page.getByTestId('password-submit').click();
    await expect(page.getByTestId('password-changed')).not.toBeEmpty();
    await expect(page.getByTestId('device-row')).toHaveCount(0);

    await other.goto('/security');
    expect(new URL(other.url()).pathname).toBe('/login');
    await elsewhere.close();
    // The other journeys sign this person in with the fixture password.
    artisan('auth:session-inspect', 'restore-password', `--email=${MANAGER}`);
});

test('an admin clears two-factor for a colleague who lost their phone, only with the name typed', async ({
    page,
}) => {
    await signIn(page, ADMIN);
    await page.goto('/admin/staff');

    const colleague = page.locator(`[data-staff-row="${LOST_PHONE}"]`);
    await expect(
        page.locator(`[data-staff-row="${MANAGER}"] [data-action="clear-2fa"]`),
    ).toHaveCount(0);
    await colleague.locator('[data-action="clear-2fa"]').click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(page.locator('#staff-confirm-name')).toBeFocused();
    await expectAxeClean(page);
    const confirm = page.getByTestId('staff-submit');
    await expect(confirm).toBeDisabled();
    await page.locator('#staff-confirm-name').fill('Fixture Lost');
    await expect(confirm).toBeDisabled();
    await page.locator('#staff-confirm-name').fill('Fixture Lost Phone');
    await confirm.click();

    await expect(page.getByTestId('staff-notice')).toContainText('Fixture Lost Phone');
    await expect(colleague.locator('[data-action="clear-2fa"]')).toHaveCount(0);
});

test('a manager without the key is not offered it', async ({ page }) => {
    await signIn(page, MANAGER);
    await page.goto('/admin/staff');
    await expect(page.locator(`[data-staff-row="${LOST_PHONE}"]`)).toBeVisible();
    await expect(page.locator('[data-action="clear-2fa"]')).toHaveCount(0);
});

test.describe('emergency read-only mode (Doc 01 FS-03)', () => {
    const company = 'fixture-staff-security';
    test.afterEach(() => artisan('tenant:read-only', 'off', company, '--reason=browser test ends'));

    test('a page that is already open says so after the first refused change, and a fresh page from the start', async ({
        page,
    }) => {
        await signIn(page, ADMIN);
        await page.goto('/admin/staff');
        await expect(page.getByTestId('standing-banner')).toHaveCount(0);

        artisan('tenant:read-only', 'on', company, '--reason=browser test');
        await page.locator(`[data-staff-row="${LOST_PHONE}"] [data-action="clear-2fa"]`).click();
        await page.locator('#staff-confirm-name').fill('Fixture Lost Phone');
        await page.getByTestId('staff-submit').click();
        await expect(page.getByRole('dialog').getByRole('alert')).not.toBeEmpty();
        await expect(page.getByTestId('standing-banner')).toBeVisible();

        await page.goto('/security');
        await expect(page.getByTestId('standing-banner')).toBeVisible();
        await expect(page.getByTestId('devices-table')).toBeVisible(); // reading works
        await expectAxeClean(page);

        artisan('tenant:read-only', 'off', company, '--reason=browser test');
        await page.reload();
        await expect(page.getByTestId('standing-banner')).toHaveCount(0);
    });
});

test('a company that is suspended while its page is open: the sign-in card says why', async ({
    page,
}) => {
    const company = 'fixture-staff-security';
    await signIn(page, ADMIN);
    try {
        artisan(
            'tenant:suspend',
            company,
            '--reason=browser test',
            '--confirm-name=Fixture Staff Security',
        );
        await page.goto('/admin/staff');
        expect(new URL(page.url()).pathname).toBe('/login');
        await expect(page.getByTestId('standing-banner')).toBeVisible();
        await expectAxeClean(page);
    } finally {
        artisan('tenant:reactivate', company, '--reason=browser test ends');
    }
});
