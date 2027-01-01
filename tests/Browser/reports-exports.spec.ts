import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

/**
 * Doc 15 FR-16, FR-17 (B5-S08) — files and schedules in a real browser:
 *
 *  - every state of a file, both themes and widths, axe-clean and without a sideways scroll (I05, I06, I13);
 *  - the dialog shows the filters before it commits, keeps the focus, and leaves live numbers out aloud (I01, I04);
 *  - a file is made and really arrives (I05);
 *  - a schedule is written, confirmed with what it means, paused, resumed and deleted (I07, I08, I09);
 *  - a paused schedule says why and offers its one way out (I10, I11); the history shows its gaps (I12).
 */
function artisan(...args: string[]): void {
    execFileSync('docker', [
        'compose',
        '-f',
        'docker/compose.yaml',
        'exec',
        '-T',
        'app',
        'php',
        'artisan',
        ...args,
    ]);
}

const PASSWORD = 'browser-fixture-password';
const BOSS = 'reports-boss@fixture.example';

async function login(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function expectAxeClean(page: Page, context: string): Promise<void> {
    for (const name of ['light', 'dark'] as const) {
        await page.evaluate(
            (value) => document.documentElement.setAttribute('data-theme', value),
            name,
        );
        const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        expect(
            results.violations.map((v) => `${v.id}: ${v.nodes[0]?.html ?? ''}`),
            `${context} ${name}`,
        ).toEqual([]);
    }
    const over = await page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );
    expect(over, context).toBeLessThanOrEqual(0);
}

/** The row of one schedule, found by its name as a person finds it. */
const schedule = (page: Page, name: string) =>
    page
        .getByTestId('schedules-list')
        .locator('article')
        .filter({ has: page.getByRole('heading', { name }) });

test.use({ contextOptions: { reducedMotion: 'reduce' } });
test.beforeEach(() => {
    artisan('db:seed', '--class=Database\\Seeders\\ReportExportsBrowserSeeder', '--force');
    artisan('auth:session-inspect', 'clear-throttle');
});

test.describe('the files', () => {
    test('show every state, axe-clean in both themes and widths, and a ready one downloads', async ({
        page,
    }) => {
        await login(page, BOSS);
        for (const width of [1440, 375]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/reports/exports');
            const list = page.getByTestId('exports-list');
            for (const state of ['running', 'refused', 'failed', 'done']) {
                await expect(list.locator(`[data-state="${state}"]`).first()).toBeVisible();
            }
            await expect(list.getByRole('progressbar').first()).toHaveAttribute(
                'aria-valuenow',
                '68',
            );
            await expect(list.locator('[data-state="failed"]')).toContainText('EXP-7741AX');
            await expectAxeClean(page, `exports ${width}`);
        }

        const file = page.waitForEvent('download');
        await page.getByTestId('export-download').first().click();
        expect((await file).suggestedFilename()).toMatch(/\.(csv|xlsx)$/);
    });

    test('a refused file says why and can be made without the figures of people', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto('/reports/exports');
        const refused = page.locator('[data-state="refused"]');
        await expect(refused).toContainText('individual agent figures');
        const before = await page.locator('[data-testid="exports-list"] > article').count();
        await refused.getByTestId('export-without-people').click();
        await expect(refused).toHaveCount(0); // the new file stands in its place
        await expect(page.locator('[data-testid="exports-list"] > article')).toHaveCount(before);

        const team = page
            .locator('[data-state="running"]')
            .filter({ hasText: 'Team Queue report' });
        await team.getByTestId('export-cancel').click();
        await expect(team).toHaveCount(0);
    });
});

test.describe('the export dialog', () => {
    test('shows the filters first, keeps the focus, makes the file and hands it over', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await login(page, BOSS);
        await page.goto('/reports/agent?preset=last_7_days&compare=previous');
        const open = page.getByTestId('report-export');
        await open.click();
        const dialog = page.getByTestId('export-dialog');
        await expect(dialog.getByTestId('export-chips').locator('li')).not.toHaveCount(0);
        await expect(dialog.getByTestId('export-make')).toBeEnabled();
        const clean = await new AxeBuilder({ page })
            .include('[data-testid="export-dialog"]')
            .withTags(['wcag2a', 'wcag2aa'])
            .analyze();
        expect(clean.violations.map((v) => v.id)).toEqual([]);
        for (let i = 0; i < 15; i++) await page.keyboard.press('Tab');
        expect(await dialog.evaluate((box) => box.contains(document.activeElement))).toBe(true);

        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(open).toBeFocused();

        await open.click();
        await dialog.getByText('CSV', { exact: true }).click();
        await expect(dialog.getByTestId('format-csv')).toBeChecked();
        await dialog.getByTestId('export-make').click();
        const ready = page.getByTestId('export-progress').getByTestId('export-download');
        await expect(ready).toBeVisible({ timeout: 60_000 });
        const file = page.waitForEvent('download');
        await ready.click();
        expect((await file).suggestedFilename()).toMatch(/^Agent report .*\.csv$/);
    });
});

test.describe('the schedules', () => {
    test('list, editor, confirmation and history are axe-clean in both themes and widths', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await login(page, BOSS);
        for (const width of [1440, 375]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/reports/schedules');
            await expect(page.locator('[data-state="paused"]')).toHaveCount(2);
            await expectAxeClean(page, `schedules ${width}`);

            const weekly = schedule(page, 'Weekly Payments SLA');
            await weekly.getByTestId('schedule-edit').click();
            await expect(page.getByTestId('schedule-freeze')).toBeVisible();
            await expectAxeClean(page, `editor ${width}`);
            await page.getByTestId('schedule-save').click();
            const yes = page.getByTestId('schedule-yes');
            await expect(page.getByTestId('schedule-confirm')).toContainText('2 recipients');
            expect((await yes.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(48);
            await expectAxeClean(page, `confirmation ${width}`);
            await page.goto('/reports/schedules');

            await weekly.getByTestId('schedule-history-open').click();
            const runs = page.getByTestId('schedule-history').locator('[data-outcome]');
            await expect(runs).toHaveCount(5);
            await expect(runs.and(page.locator('[data-outcome="missed"]'))).toHaveCount(1); // I12: gaps stay in the list
            await expectAxeClean(page, `history ${width}`);
        }
    });

    test('a new one is confirmed before it exists, then paused, resumed and deleted', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto('/reports/schedules');
        await page.getByTestId('schedule-new').click();
        await page.getByTestId('schedule-save').click();
        await expect(page.getByTestId('schedule-wrong')).toBeVisible();

        await page.getByTestId('schedule-name').fill('Daily team look');
        await page.getByTestId('schedule-target').selectOption({ label: 'Team / Queue report' });
        await page.getByTestId('schedule-cadence').selectOption('daily');
        await page.getByTestId('schedule-time').fill('09:30');
        await page.getByTestId('recipient-search').fill('Marta');
        await page.getByTestId('recipient-choice').filter({ hasText: 'Marta' }).click();
        await page.getByTestId('schedule-save').click();
        await expect(page.getByTestId('schedule-confirm')).toContainText('Marta Gebre');
        await expect(schedule(page, 'Daily team look')).toHaveCount(0);
        await page.getByTestId('schedule-yes').click();

        const row = schedule(page, 'Daily team look');
        await expect(row).toContainText('09:30');
        await row.getByTestId('schedule-pause').click();
        await expect(row).toHaveAttribute('data-state', 'paused');
        await row.locator('[data-testid^="fix-"]').first().click();
        await expect(row).toHaveAttribute('data-state', 'active');
        await row.getByTestId('schedule-delete').click();
        await page.getByTestId('schedule-drop-yes').click();
        await expect(row).toHaveCount(0);
    });

    test('a schedule whose owner left waits until somebody takes it', async ({ page }) => {
        await login(page, BOSS);
        await page.goto('/reports/schedules');
        const board = schedule(page, 'Monthly board pack');
        await expect(board).toContainText('Bereket Haile');
        await board.locator('[data-testid^="fix-"]').click();
        await expect(board).toHaveAttribute('data-state', 'active');
        await expect(board).toContainText('Marta Gebre (you)');
    });
});

test.describe('a reader in another country', () => {
    test.use({ timezoneId: 'Europe/London', contextOptions: { reducedMotion: 'reduce' } });

    test('sees the company’s time and, beside it, what that is on their own clock (Doc 15 §14, FR-17)', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto('/reports/schedules');
        const next = page
            .locator('.rx-next')
            .filter({ has: page.getByTestId('schedule-your-time') });
        const [company, mine] = (await next.first().innerText())
            .match(/\d\d:\d\d/g)!
            .map((time) => Number(time.slice(0, 2)) * 60 + Number(time.slice(3)));
        // Addis Ababa is three hours before London in winter and two in summer
        expect([120, 180]).toContain((company! - mine! + 1440) % 1440);
        await page.getByTestId('schedule-new').click();
        await expect(
            page.getByTestId('schedule-editor').getByTestId('schedule-your-time'),
        ).toBeVisible();
    });
});
