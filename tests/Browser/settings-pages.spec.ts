import { AxeBuilder } from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';
import { readFile } from 'node:fs/promises';

/*
 * Doc 16 in a browser: who hears about what (B6-S12), and the configuration as a file (B6-S15).
 * What each test changes it puts back, so the other specs find the fixture company as it was.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT = 'agent@fixture.example';
const BASE = '/admin/settings';

async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}
async function api(page: Page, method: string, path: string, data?: unknown): Promise<unknown> {
    const cookies = await page.context().cookies();
    const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const r = await page.request.fetch(BASE + path, {
        method,
        data,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    });
    expect(r.ok(), `${method} ${path} answered ${r.status()}`).toBe(true);
    return r.json();
}
const setting = (page: Page, value: number): Promise<unknown> =>
    api(page, 'PUT', '/values', {
        changes: [{ key: 'tickets.autoclose.hours', value, version: null }],
    });

test.describe.configure({ mode: 'default' });
test.beforeEach(({ page }) => signIn(page));

test('a person changes one cell, reads why another is as it is, and mutes for a while', async ({
    page,
}) => {
    await page.goto(BASE + '/notifications');
    const cell = page.getByTestId('cell-assignment-email');
    await expect(cell).toContainText('Standard: off');
    await cell.click();
    await expect(cell).toContainText('On');
    await expect(cell).toHaveAttribute('aria-checked', 'true');
    await page.reload();
    await expect(cell).toHaveAttribute('aria-checked', 'true');

    await page.getByTestId('why-assignment-open').click();
    const why = page.getByTestId('notice-assignment');
    await expect(why).toContainText('Your setting');
    await expect(why).toContainText('Default of your role');
    await page.getByTestId('back-assignment-email').click();
    await expect(cell).toContainText('Standard: off');

    await page.getByTestId('mute-2h').click();
    await expect(page.getByTestId('mute')).toContainText('Muted until');
    // The bell knows it too: one mute, wherever it was pressed.
    await page.goto('/inbox');
    await expect(page.getByTestId('bell-muted-dot')).toBeVisible();
    await page.goto(BASE + '/notifications');
    await page.getByTestId('mute-end').click();
    await expect(page.getByTestId('mute')).not.toContainText('Muted until');
});

test('the default of a role says how many it reaches before it is saved, and a lock needs a reason', async ({
    page,
}) => {
    await page.goto(BASE + '/notifications/roles');
    const field = page.getByTestId('default-follower-email');
    await field.selectOption('on');
    const box = page.getByTestId('default-ask');
    await expect(box).toBeVisible();
    await expect(field).toHaveValue(''); // nothing moved yet
    await box.getByTestId('ask-yes').click();
    await expect(field).toHaveValue('on');
    await field.selectOption('');
    await box.getByTestId('ask-yes').click();
    await expect(field).toHaveValue('');

    await page.getByTestId('lock-security-in_app').click();
    const lock = page.getByTestId('lock-ask');
    await lock.getByTestId('ask-yes').click();
    await expect(lock.getByRole('alert')).toBeVisible();
    await lock.getByTestId('ask-reason').fill('Everybody has to hear of it.');
    await lock.getByTestId('ask-yes').click();
    await expect(page.getByTestId('role-grid')).toContainText('Everybody has to hear of it.');
    await page.getByTestId('lock-security-in_app').click();
    await lock.getByTestId('ask-yes').click();
    await expect(page.getByTestId('role-grid')).not.toContainText('Everybody has to hear of it.');
});

test('a file goes out, comes back as a list, is ticked with the keyboard and applied', async ({
    page,
}) => {
    await setting(page, 36);
    await page.goto(BASE + '/transfer');
    const download = page.waitForEvent('download');
    await page.getByTestId('transfer-take').click();
    const file = await download;
    expect(file.suggestedFilename()).toMatch(/-config-\d{4}-\d{2}-\d{2}\.json$/);
    const path = await file.path();
    const text = await readFile(path, 'utf8');
    expect(text).toContain('"tickets.autoclose.hours": 36');

    // Changed by hand after the export: refused as a whole, with the reason.
    await page.getByTestId('transfer-file').setInputFiles({
        name: 'changed.json',
        mimeType: 'application/json',
        buffer: Buffer.from(text.replace('hours": 36', 'hours": 37')),
    });
    await expect(page.getByRole('alert')).toContainText('signature');

    await setting(page, 48);
    await page.getByTestId('transfer-file').setInputFiles(path);
    await page.waitForURL(/transfer\/[0-9a-f-]{36}$/);
    const row = page.locator('[data-key="tickets.autoclose.hours"]');
    await expect(row).toContainText('48 hours');
    await expect(row).toContainText('36 hours');
    const box = row.getByRole('checkbox');
    await expect(box).toHaveAttribute('aria-checked', 'true');
    await expect(box).toHaveAttribute('aria-label', /row 1 of 1.*Now: 48 hours.*In the file: 36/);
    const apply = page.getByTestId('transfer-apply');
    await box.focus();
    await page.keyboard.press('Space');
    await expect(box).toHaveAttribute('aria-checked', 'false');
    await expect(apply).toBeDisabled();
    await page.keyboard.press('Shift+Space');
    await expect(box).toHaveAttribute('aria-checked', 'true');

    await apply.click();
    await page.getByTestId('transfer-ask').getByTestId('ask-yes').click();
    await expect(page.getByTestId('transfer-applied')).toContainText('1 applied', {
        timeout: 20_000,
    });
    await page.goto(BASE + '/transfer');
    await expect(page.getByTestId('transfer-recent')).toContainText('1 applied');
    await setting(page, 48);
});

for (const [name, path] of [
    ['notifications', '/notifications'],
    ['role defaults', '/notifications/roles'],
    ['transfer', '/transfer'],
] as const) {
    test(`${name}: reads on a phone, edits on a computer, passes the accessibility check`, async ({
        page,
    }) => {
        await page.goto(BASE + path);
        let found = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag22aa'])
            .analyze();
        expect(found.violations.map((v) => v.id + ': ' + v.nodes[0]?.html)).toEqual([]);
        await page.setViewportSize({ width: 375, height: 812 });
        await page.goto(BASE + path);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
            375,
        );
        found = await new AxeBuilder({ page })
            .withTags(['wcag2a', 'wcag2aa', 'wcag22aa'])
            .analyze();
        expect(found.violations.map((v) => v.id + ': ' + v.nodes[0]?.html)).toEqual([]);
        if (path === '/transfer') await expect(page.getByTestId('transfer-take')).toHaveCount(0);
    });
}
