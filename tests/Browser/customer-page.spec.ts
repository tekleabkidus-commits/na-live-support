import { expect, test } from '@playwright/test';
import { artisan, axeClean, login, seedSmsScreens, V375, V1440 } from './support/sms-screens';

/*
 * ADR 0086 (Doc 10 FR-16, Doc 14 SEC-05) — the page a customer opens from a link we sent. Nobody is signed in here.
 * The reader of B3-S04 and the tombstones of B9-S03 §C at phone and desktop width: axe-clean, no sideways scroll,
 * no cookie, no script.
 */
const A1 = '018f6b2e-0000-7000-8000-00000000ed11'; // public, published
const VER1 = '018f6b2e-0000-7000-8000-00000000ed31';
const A4 = '018f6b2e-0000-7000-8000-00000000ed14'; // public once, taken back
const VER3 = '018f6b2e-0000-7000-8000-00000000ed33';

test.beforeAll(() => {
    seedSmsScreens();
    artisan('db:seed', '--class=Database\\Seeders\\KbBrowserSeeder', '--force');
});

for (const viewport of [V375, V1440] as const) {
    test(`a cited article, a retired one and an unknown address — ${viewport.width}, axe-clean, nothing stored`, async ({
        page,
        context,
    }) => {
        await page.setViewportSize(viewport);

        await page.goto('/kb/cite/' + A1 + '/' + VER1);
        await expect(page.getByRole('heading', { level: 1 })).toContainText('Deposit help');
        await expect(page.getByText('settle within 30 minutes')).toBeVisible();
        await axeClean(page, `customer article ${viewport.width}`);
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
            ),
        ).toBe(true);
        expect(await page.locator('script').count()).toBe(0);

        await page.goto('/kb/cite/' + A4 + '/' + VER3);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'This article was updated or removed.',
        );
        await axeClean(page, `customer tombstone ${viewport.width}`);

        const unknown = await page.goto('/s/nothing');
        expect(unknown?.status()).toBe(404);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'This article is no longer available.',
        );
        await axeClean(page, `customer unknown ${viewport.width}`);

        expect(await context.cookies()).toEqual([]);
    });
}

test('the template editor asks which article {{link}} opens, and says why a link cannot be published yet', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/sms/templates');
    await page.getByTestId('open-ticket_resolved-en').click();
    await expect(page.getByTestId('editor-link-article')).toHaveCount(0);

    await page.getByTestId('editor-body').fill('Resolved. {{link}}');
    await page
        .getByTestId('editor-link-article')
        .selectOption({ label: '[S10-BROWSER] Deposit help' });
    await axeClean(page, 'templates editor with a link');
    await page.getByTestId('editor-publish').click();
    await expect(page.getByTestId('sms-templates-error')).toContainText('short-link domain');

    await page.goto('/admin/sms/settings');
    await expect(page.getByTestId('link-domain-select')).toBeVisible();
    await axeClean(page, 'settings with the link domain');
});
