import { AxeBuilder } from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/*
 * Doc 16 §4.1 end to end (AC-01, AC-02, AC-03): a company changes its look, is stopped by a color nobody
 * can read, repairs it with one press, publishes, sees it on the sign-in page, and goes back. The last
 * step puts the look of the fixture company back, so the other specs find it as it was.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT = 'agent@fixture.example';
const BASE = '/admin/settings/branding';
const LOGO =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 100"><script>alert(1)</script><rect width="400" height="100" rx="20" fill="#0a7a5a"/></svg>';

async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}
async function api(page: Page, method: string, path: string, data?: unknown): Promise<number> {
    const cookies = await page.context().cookies();
    const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const r = await page.request.fetch(BASE + path, {
        method,
        data,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    });
    return r.status();
}
const saved = (page: Page): Promise<unknown> =>
    page.waitForResponse(
        (r) => r.url().endsWith('/branding/draft') && r.request().method() === 'PUT' && r.ok(),
    );

test.describe.configure({ mode: 'serial' });

test.beforeEach(async ({ page }) => {
    await signIn(page);
    // A draft that an earlier run left behind belongs to nobody any more.
    await page.goto(BASE);
    await api(page, 'POST', '/draft/take-over');
    await api(page, 'DELETE', '/draft');
});

test('a color nobody can read stops the publish, is repaired with one press, and goes live', async ({
    page,
    browser,
}) => {
    await page.goto(BASE + '/colors');
    await expect(page.getByTestId('matrix-sum')).toContainText('14');

    let stored = saved(page);
    await page.getByTestId('hex-primary').fill('#E3B341');
    await stored;
    const card = page.getByTestId('finding-colors.primary');
    await expect(card).toHaveAttribute('role', 'alert');
    await expect(card).toContainText('1.9:1');
    await page.getByTestId('publish').click();
    await expect(page.getByTestId('publish-blocked')).toBeVisible();
    await expect(page.getByTestId('publish-name')).toHaveCount(0);
    await expect(page.getByTestId('publish-yes')).toHaveCount(0);
    await page.getByTestId('publish-close').click();

    stored = saved(page);
    await card.getByTestId('apply-fix').click();
    await stored;
    await expect(card).toHaveCount(0);

    // A logo: the script in it is taken out, and that is said.
    await page.goto(BASE);
    stored = saved(page);
    await page.getByTestId('file-logo_light').setInputFiles({
        name: 'mark.svg',
        mimeType: 'image/svg+xml',
        buffer: Buffer.from(LOGO),
    });
    await stored;
    await expect(page.getByTestId('picture-logo_light')).toContainText('<script>');
    await expect(page.getByTestId('picture-facts').first()).toContainText('mark.svg');
    stored = saved(page);
    await page.getByTestId('product_name').fill('Selam Support');
    await stored;

    await page.getByTestId('publish').click();
    const dialog = page.getByTestId('publish-ready');
    await expect(dialog.getByTestId('reach')).toContainText(/\d/);
    await expect(dialog.getByTestId('publish-yes')).toBeDisabled();
    await dialog.getByTestId('publish-name').fill('Selam Support');
    await dialog.getByTestId('publish-yes').click();
    await expect(page.getByTestId('publish-live')).toBeVisible();
    await expect(page.getByTestId('restore-point')).toBeVisible();

    // The sign-in page of a browser that knows the company, with nobody signed in.
    const cookies = (await page.context().cookies()).filter((c) => c.name === 'na_brand');
    expect(cookies).toHaveLength(1);
    const guest = await browser.newContext({ ignoreHTTPSErrors: true });
    await guest.addCookies(cookies);
    const door = await guest.newPage();
    await door.goto('/login');
    await expect(door).toHaveTitle('Selam Support');
    await expect(door.getByTestId('brand-mark').locator('img').first()).toHaveAttribute(
        'alt',
        'Selam Support',
    );
    const button = await door
        .getByTestId('login-submit')
        .evaluate((el) => getComputedStyle(el).backgroundColor);
    expect(button).not.toBe('rgb(34, 33, 29)');
    const axe = await new AxeBuilder({ page: door }).analyze();
    expect(axe.violations).toEqual([]);
    await guest.close();
});

test('the draft is seen by its session alone, under a sign that says so', async ({ page }) => {
    await page.goto(BASE + '/colors');
    const stored = saved(page);
    await page.getByTestId('hex-primary').fill('#7A1FA2');
    await stored;
    await page.getByTestId('preview').click();
    await expect(page.getByTestId('preview-banner')).toBeVisible();
    const strip = await page
        .getByTestId('preview-banner')
        .evaluate((el) => getComputedStyle(el).backgroundColor);
    expect(strip).toBe('rgb(34, 33, 29)');
    const accent = (): Promise<string> =>
        page.evaluate(() =>
            getComputedStyle(document.documentElement).getPropertyValue('--ds-accent').trim(),
        );
    expect(await accent()).toBe('#7a1fa2');
    await page.getByTestId('preview-exit').click();
    await expect(page.getByTestId('preview-banner')).toHaveCount(0);
    await page.goto('/');
    expect(await accent()).not.toBe('#7a1fa2');
});

test('an open page takes the new colors and keeps what is being written', async ({ page }) => {
    await page.goto('/admin/settings/general');
    await page.getByTestId('settings-search').fill('timezone');
    await page.evaluate(() => {
        (window as unknown as { stays: boolean }).stays = true;
    });
    await page.route('**/brand/now*', (route) =>
        route.fulfill({
            json: {
                version: 9999,
                css: ':root{--ds-accent:#123456;}',
                text: 'The new look is live.',
            },
        }),
    );
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(page.getByTestId('look-swapped')).toContainText('The new look is live.');
    expect(
        await page.evaluate(() =>
            getComputedStyle(document.documentElement).getPropertyValue('--ds-accent').trim(),
        ),
    ).toBe('#123456');
    expect(await page.evaluate(() => (window as unknown as { stays: boolean }).stays)).toBe(true);
    await expect(page.getByTestId('settings-search')).toHaveValue('timezone');
});

test('an earlier look is seen beside the live one and comes back through the same gate', async ({
    page,
}) => {
    await page.goto(BASE + '/history');
    await page.getByTestId('version-1').click();
    await expect(page.getByTestId('differ-login')).toBeVisible();
    await page.getByTestId('put-back').click();
    const dialog = page.getByTestId('publish-ready');
    await dialog.getByTestId('publish-name').fill('Selam Support');
    await dialog.getByTestId('publish-yes').click();
    await expect(page.getByTestId('publish-live')).toBeVisible();
    await page.getByTestId('publish-close').click();
    await expect(page.getByTestId('history-list').locator('li').first()).toContainText('1');
    await page.goto('/admin/settings/general');
    await expect(page).toHaveTitle('Fixture Operator A');
});

test('where the look shows: every place can be looked at closer, and every email in every language', async ({
    page,
}) => {
    await page.goto(BASE + '/inventory');
    const tiles = page.locator('[data-testid^="tile-"]');
    expect(await tiles.count()).toBeGreaterThanOrEqual(10);
    await expect(page.locator('[data-testid^="tile-"] .br-thumb')).toHaveCount(await tiles.count());
    await page.getByTestId('closer-login').click();
    await expect(page.getByTestId('closer-login')).toHaveAttribute('aria-expanded', 'true');

    // One email that cannot be drawn says so in its own tile; the others stand.
    await page.route('**/branding/emails/reset?language=am', (route) => route.abort());
    const began = Date.now();
    await page.getByTestId('closer-emails').click();
    const wall = page.getByTestId('email-wall');
    await expect(wall.locator('[aria-busy="true"]')).toHaveCount(0);
    expect(Date.now() - began).toBeLessThan(2000); // B7-S17: the whole wall within two seconds
    const mails = await wall.locator('li').count();
    expect(mails).toBeGreaterThan(10);
    await expect(wall.locator('iframe')).toHaveCount(mails - 1);
    await expect(wall.locator('.br-count')).toHaveCount(1);
});

for (const scheme of ['light', 'dark'] as const) {
    test(`every part reads on a phone, edits on a computer, and passes the accessibility check, ${scheme}`, async ({
        page,
    }) => {
        await page.emulateMedia({ colorScheme: scheme });
        for (const tab of [
            '',
            '/colors',
            '/login',
            '/emails',
            '/links',
            '/senders',
            '/inventory',
            '/history',
        ]) {
            await page.setViewportSize({ width: 1440, height: 900 });
            await page.goto(BASE + tab);
            await page.getByTestId('tab-identity').waitFor();
            const axe = await new AxeBuilder({ page }).analyze();
            expect(axe.violations, tab).toEqual([]);
            await page.setViewportSize({ width: 375, height: 812 });
            await expect(page.getByTestId('settings-narrow')).toBeVisible();
            const over = await page.evaluate(
                () => document.documentElement.scrollWidth - window.innerWidth,
            );
            expect(over, tab).toBeLessThanOrEqual(0);
        }
    });
}
