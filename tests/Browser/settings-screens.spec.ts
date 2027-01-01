import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';

/*
 * Doc 16 in a browser: the pages made from the registry (B6-S11), the switches (B6-S13), the texts
 * (B6-S14) and the stop page (B6-S16). What each test changes it puts back.
 */

const PASSWORD = 'browser-fixture-password';
const BASE = '/admin/settings';
const PAGES = [
    'general',
    'security',
    'files',
    'routing',
    'quotas',
    'flags',
    'stops',
    'texts',
    'languages',
    'notifications',
    'notifications/roles',
    'transfer',
];

/** Every Backoffice page that opens without an id, from the list the build keeps complete. */
const BACKOFFICE = Object.values(
    (
        JSON.parse(readFileSync('tests/Browser/support/surfaces.json', 'utf8')) as {
            pages: Record<string, { path: string }>;
        }
    ).pages,
)
    .map((surface) => surface.path)
    .filter((path) => path.startsWith('/admin') && !path.includes('{'));

test.describe.configure({ mode: 'default' });
test.beforeEach(async ({ page }) => {
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
});

test('a setting is found with the keyboard, warns before it is saved, and goes back to its default', async ({
    page,
}) => {
    await page.goto(BASE + '/general');
    await page.keyboard.press('Control+k');
    await expect(page.getByTestId('settings-search')).toBeFocused();
    await page.keyboard.type('close');
    const found = page.getByTestId('settings-found');
    await expect(found).toContainText('tickets.autoclose.hours');
    await found.locator('a', { hasText: 'tickets.autoclose.hours' }).click();

    const row = page.getByTestId('setting-tickets.autoclose.hours');
    await row.locator('input').first().fill('0');
    await page.getByTestId('save').click();
    await expect(row.getByTestId('problem')).toBeVisible();
    await row.locator('input').first().fill('97');
    await page.getByTestId('save').click();
    await expect(row.getByTestId('modified')).toBeVisible();
    await expect(row.getByTestId('provenance')).toContainText('Changed by');
    await row.getByTestId('reset').click();
    await expect(row.getByTestId('modified')).toHaveCount(0);

    await page.goto(BASE + '/general');
    const zone = page.getByTestId('setting-tenant.display_timezone');
    await zone.locator('select').selectOption('Africa/Nairobi');
    await expect(zone.getByTestId('consequence')).toBeVisible();
    await page.getByTestId('discard').click();
    await expect(zone.getByTestId('consequence')).toHaveCount(0);
});

test('a module says what goes with it, goes off, and comes back with what it took along', async ({
    page,
}) => {
    await page.goto(BASE + '/flags');
    await expect(page.locator('[data-testid^="flag-"][data-testid$=".enabled"]')).toHaveCount(13);
    await expect(page.getByTestId('dependencies')).toContainText('needs');

    await page.getByTestId('switch-kb.enabled').click();
    const dialog = page.getByTestId('flag-confirm');
    await expect(dialog).toContainText('AI Copilot');
    await dialog.getByTestId('ask-no').click();
    await expect(page.getByTestId('switch-kb.enabled')).toHaveAttribute('aria-checked', 'true');

    const voice = page.getByTestId('switch-voice.enabled');
    await voice.click();
    await dialog.getByTestId('ask-reason').fill('Checking the switch');
    await dialog.getByTestId('ask-yes').click();
    await expect(voice).toHaveAttribute('aria-checked', 'false');
    await expect(page.getByTestId('flag-voice.enabled')).toContainText('Checking the switch');
    await voice.click();
    if (await dialog.isVisible()) await dialog.getByTestId('ask-yes').click();
    await expect(voice).toHaveAttribute('aria-checked', 'true');
});

test('a text shows how it will read, is marked as changed, and goes back to the shipped one', async ({
    page,
}) => {
    await page.goto(BASE + '/texts?language=en&state=all&q=settings.shell.backoffice');
    const row = page
        .getByTestId('text-table')
        .locator('[data-testid^="text-settings.shell.backoffice"]')
        .first();
    await row.getByTestId('text-edit').click();
    await row.getByTestId('text-editor').fill('Our own backoffice');
    await expect(row.getByTestId('text-sample')).toContainText('Our own backoffice');
    await row.getByTestId('text-editor').fill('Our <b>own</b> backoffice');
    await row.getByTestId('text-save').click();
    await expect(row.getByTestId('text-problem')).toBeVisible();
    await row.getByTestId('text-editor').fill('Our own backoffice');
    await row.getByTestId('text-save').click();
    await expect(row.getByTestId('modified')).toBeVisible();
    await expect(row.getByTestId('shipped-original')).toContainText('Shipped:');
    await row.getByTestId('text-reset').click();
    await expect(row.getByTestId('modified')).toHaveCount(0);
});

test('from any Backoffice page on a phone: two presses to a stop, and every button is big enough', async ({
    page,
}) => {
    test.setTimeout(90_000);
    await page.setViewportSize({ width: 375, height: 812 });
    const missing: string[] = [];
    for (const path of BACKOFFICE) {
        await page.goto(path);
        if (!(await page.getByTestId('stop-controls').first().isVisible())) missing.push(path);
    }
    expect(missing).toEqual([]);
    await page.getByTestId('stop-controls').first().click();
    await page.waitForURL('**/admin/settings/stops');
    for (const id of ['chatbot', 'copilot', 'rules', 'sends']) {
        const box = await page.getByTestId('stop-' + id).boundingBox();
        expect(box?.height, id).toBeGreaterThanOrEqual(44);
    }
    await page.getByTestId('stop-rules').click();
    const dialog = page.getByTestId('stop-confirm');
    const size = await dialog.boundingBox();
    expect(size?.width).toBeGreaterThanOrEqual(375);
    await dialog.getByTestId('ask-reason').fill('A wrong rule');
    await dialog.getByTestId('ask-yes').click();
    await expect(page.getByTestId('stopped-rules')).toContainText('A wrong rule');
    await expect(page.getByTestId('stops-log')).toContainText('A wrong rule');
    await page.getByTestId('resume-rules').click();
    await expect(page.getByTestId('stopped-rules')).toHaveCount(0);
});

for (const scheme of ['light', 'dark'] as const) {
    test(`every settings page passes the accessibility check and reads on a phone, ${scheme}`, async ({
        page,
    }) => {
        await page.emulateMedia({ colorScheme: scheme });
        for (const path of PAGES) {
            await page.setViewportSize({ width: 1440, height: 900 });
            await page.goto(`${BASE}/${path}`);
            await page.getByTestId('settings-shell').waitFor();
            const axe = await new AxeBuilder({ page }).analyze();
            expect(
                axe.violations.map(
                    (v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).slice(0, 3)}`,
                ),
                path,
            ).toEqual([]);
            await page.setViewportSize({ width: 375, height: 812 });
            const over = await page.evaluate(
                () => document.documentElement.scrollWidth - window.innerWidth,
            );
            expect(over, path).toBeLessThanOrEqual(0);
        }
    });
}
