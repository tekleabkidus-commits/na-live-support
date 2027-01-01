import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { seatOf } from './support/seat';

/*
 * Doc 16 in a browser: the pages made from the registry (B6-S11), the switches (B6-S13), the texts
 * (B6-S14) and the stop page (B6-S16). What each test changes it puts back.
 */

const BASE = '/admin/settings';
const PAGES = [
    'general',
    'security',
    'tickets',
    'channels',
    'ai',
    'sms',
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
let seat: Awaited<ReturnType<typeof seatOf>>;
test.beforeAll(async ({ browser }) => {
    seat = await seatOf(browser, 'agent@fixture.example');
});
test.beforeEach(async ({ context }) => {
    await context.addCookies(seat.cookies);
});

test('a setting is found with the keyboard, warns before it is saved, and goes back to its default', async ({
    page,
}) => {
    await page.goto(BASE + '/general');
    await page.getByTestId('settings-shell').waitFor(); // before it stands, nobody listens to the keys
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

test('from which addresses a role may sign in: a wrong one is named, a right one is kept', async ({
    page,
}) => {
    await page.goto(BASE + '/security');
    const role = page
        .getByTestId('places')
        .locator('[data-testid^="places-"]')
        .filter({ has: page.getByTestId('places-edit') })
        .filter({ hasNotText: 'Super Admin' })
        .first();
    const id = (await role.getAttribute('data-testid'))!;
    const row = page.getByTestId(id);
    await row.getByTestId('places-edit').click();
    await row.getByTestId('places-text').fill('the office');
    await row.getByTestId('places-save').click();
    await expect(row.getByTestId('places-problem')).toContainText('the office');
    await row.getByTestId('places-text').fill('196.188.1.0/24');
    await row.getByTestId('places-save').click();
    await expect(row.locator('code')).toHaveText('196.188.1.0/24');
    await row.getByTestId('places-edit').click();
    await row.getByTestId('places-text').fill('');
    await row.getByTestId('places-save').click();
    await expect(row.locator('code')).toHaveCount(0);
    await expect(row.getByTestId('places-edit')).toBeVisible();
});

test('the default language is changed where the languages are, and goes back', async ({ page }) => {
    await page.goto(BASE + '/languages');
    const row = page.getByTestId('setting-tenant.default_language');
    const was = await row.locator('select').inputValue();
    await row.locator('select').selectOption('am');
    await page.getByTestId('save').click();
    const dialog = page.getByRole('dialog');
    if (await dialog.isVisible()) await dialog.getByTestId('ask-yes').click();
    await expect(row.getByTestId('provenance')).toContainText('Changed by');
    await expect(page.getByTestId('chain')).toContainText('አማርኛ');
    await row.getByTestId('reset').click();
    await expect(row.locator('select')).toHaveValue(was);
});

test('a save or a switch that does not get through says so and loses nothing', async ({ page }) => {
    await page.goto(BASE + '/general');
    await page.route('**/admin/settings/values', (route) => route.abort());
    const hours = page.getByTestId('setting-tenant.display_timezone').locator('select');
    await hours.selectOption('Africa/Nairobi');
    await page.getByTestId('save').click();
    await expect(page.getByRole('alert').first()).toBeVisible();
    await expect(hours).toHaveValue('Africa/Nairobi');
    await page.getByTestId('discard').click();

    await page.goto(BASE + '/flags');
    await page.route('**/admin/settings/flags/**', (route) => route.abort());
    await page.getByTestId('switch-voice.enabled').click();
    await page.getByTestId('flag-confirm').getByTestId('ask-yes').click();
    await expect(page.getByTestId('flag-failed')).toBeVisible();
    await expect(page.getByTestId('switch-voice.enabled')).toHaveAttribute('aria-checked', 'true');
});

test('which module needs which is drawn for the mouse and for the keyboard, and another person is seen', async ({
    page,
}) => {
    await page.clock.install();
    await page.goto(BASE + '/flags');
    await page.getByTestId('flag-kb.enabled').hover();
    await expect(page.getByTestId('dependency-lines').locator('> path')).not.toHaveCount(0);
    await page.mouse.move(0, 0);
    await expect(page.getByTestId('dependency-lines')).toHaveCount(0);
    await page.getByTestId('switch-ai_copilot.enabled').focus();
    await expect(page.getByTestId('dependency-lines').locator('> path')).not.toHaveCount(0);

    // Somebody else switches a module off: an open page shows it within fifteen seconds.
    const post = async (on: boolean): Promise<void> => {
        const cookies = await page.context().cookies();
        const token = cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
        const r = await page.request.post(BASE + '/flags/voice.enabled', {
            data: { on, reason: 'A colleague', confirmed: [] },
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) },
        });
        expect(r.ok(), await r.text()).toBe(true);
    };
    await post(false);
    try {
        await page.clock.runFor(16_000);
        const voice = page.getByTestId('switch-voice.enabled');
        await expect(voice).toHaveAttribute('aria-checked', 'false');
    } finally {
        await post(true);
    }
});

test('a dialog stays open, with what was written in it, while the look of the company changes', async ({
    page,
}) => {
    await page.goto(BASE + '/flags');
    await page.getByTestId('switch-voice.enabled').click();
    const dialog = page.getByTestId('flag-confirm');
    await dialog.getByTestId('ask-reason').fill('Half a sen');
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
    await expect(dialog.getByTestId('ask-reason')).toHaveValue('Half a sen');
    await expect(dialog.getByTestId('ask-reason')).toBeFocused();
    await dialog.getByTestId('ask-no').click();
});

test('a page that takes its time shows that it is coming, and who wants no movement gets none', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto(BASE + '/general');
    await page.route('**/admin/settings/files', async (route) => {
        await new Promise((go) => setTimeout(go, 1500));
        await route.continue();
    });
    // While a page is on its way the test cannot look at the old one, so the old one writes down what it shows.
    await page.evaluate(() => {
        new MutationObserver(() => {
            if (!document.querySelector('[data-testid="loading"]')) return;
            const moving = document
                .getAnimations()
                .filter((a) => Number(a.effect?.getComputedTiming().duration ?? 0) > 1);
            sessionStorage.setItem('seen', String(moving.length));
        }).observe(document.body, { childList: true, subtree: true });
    });
    await page.getByTestId('settings-nav-files').click();
    await expect(page.getByTestId('held')).toBeVisible();
    expect(new URL(page.url()).pathname).toBe(BASE + '/files');
    await expect(page.getByTestId('loading')).toHaveCount(0);
    expect(await page.evaluate(() => sessionStorage.getItem('seen'))).toBe('0');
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
