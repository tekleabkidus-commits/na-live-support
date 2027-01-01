import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page, type Route } from '@playwright/test';

/**
 * Doc 15 §8, §9, §13 (Batch 5) — states that are drawn but seldom happen. The page is the real one; only the server's
 * answer is changed in one place, because nobody can order a company with one queue or a list of 34,812 tickets.
 *
 *  - B14 a company with one queue; C05 a visit that becomes a membership;
 *  - F08 two calendars in one comparison, with and without a recorded change; F13 a list that stops at 10,000;
 *  - L10 without motion nothing moves and nothing is missing; L11 times are said in the company's zone;
 *  - a session that ended in the middle says so, instead of "this number failed to load".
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
type Json = Record<string, unknown>;

async function login(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}
async function changed(page: Page, door: string, change: (answer: Json) => void): Promise<void> {
    await page.route(door, async (route: Route) => {
        const response = await route.fetch();
        const json = (await response.json()) as Json;
        change(json);
        await route.fulfill({ response, json });
    });
}
async function axeClean(page: Page, context: string): Promise<void> {
    for (const name of ['light', 'dark']) {
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), name);
        const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        expect(
            found.violations.map((v) => `${v.id}: ${v.nodes[0]?.html ?? ''}`),
            `${context} ${name}`,
        ).toEqual([]);
    }
}
const settled = (page: Page) =>
    expect(page.locator('[aria-busy="true"]')).toHaveCount(0, { timeout: 20_000 });

test.describe('the live floor', () => {
    test.use({
        contextOptions: { reducedMotion: 'reduce' },
        viewport: { width: 1440, height: 900 },
    });
    test.beforeEach(() => {
        artisan('auth:session-inspect', 'clear-throttle');
        artisan('db:seed', '--class=Database\\Seeders\\LiveFloorBrowserSeeder', '--force');
    });

    test('a company with one queue has a whole board and a word that says so (B5-B14)', async ({
        page,
    }) => {
        await login(page, 'live-boss@fixture.example');
        await changed(page, '**/reports/live/data?*', (floor) => {
            const queues = floor.queues as Json[];
            floor.queues = queues.slice(0, 1);
            floor.departments = (floor.departments as Json[]).slice(0, 1);
            floor.agents = (floor.agents as Json[]).slice(0, 2);
        });
        await page.goto('/reports/live');
        await expect(page.locator('[data-queue]')).toHaveCount(1);
        await expect(page.locator('[data-agent]')).toHaveCount(2);
        await expect(
            page.getByText('With one queue the board is a shared inbox with fairness', {
                exact: false,
            }),
        ).toBeVisible();
        await expect(page.getByTestId('tile-waiting')).toHaveAttribute('data-state', 'ok');
        await axeClean(page, 'one queue');
        await page.setViewportSize({ width: 375, height: 812 });
        // The page is laid out anew after the change of width: the first look can still see the wide one.
        await expect
            .poll(() =>
                page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth),
            )
            .toBeLessThanOrEqual(0);
    });

    test('the third visit of a week can be made a membership, and only by a person (B5-C05)', async ({
        page,
    }) => {
        await login(page, 'live-boss@fixture.example');
        await page.goto('/reports/live');
        const queue = page.locator('[data-queue="Bonuses"]');
        const pull = page.getByTestId('pull-in-dialog');
        for (const time of [1, 2, 3]) {
            await queue.getByTestId('pull-in').click();
            await pull.locator('[data-person="Sara Bekele"]').click();
            await pull.getByTestId('pull-do').click();
            if (time < 3) {
                await page.getByTestId('undo').click();
                await expect(page.getByTestId('toast')).toContainText('Taken back');
            }
        }
        const again = page.getByTestId('recurring-dialog');
        await expect(again).toContainText('three times this week');
        await expect(queue).toContainText('+1 temporary'); // nothing was changed by the question itself
        await again.getByRole('button', { name: 'Make permanent' }).click();
        await expect(page.getByTestId('toast')).toContainText(
            'Sara Bekele is a member of Bonuses now',
        );
        await expect(queue).not.toContainText('temporary');
        // A member is not offered as a visitor any more.
        await queue.getByTestId('pull-in').click();
        await expect(pull.locator('[data-person]').first()).toBeVisible();
        await expect(pull.locator('[data-person="Sara Bekele"]')).toHaveCount(0);
    });
});

test.describe('the report pages', () => {
    test.use({
        contextOptions: { reducedMotion: 'reduce' },
        viewport: { width: 1440, height: 900 },
    });
    test.beforeAll(() => {
        artisan('db:seed', '--class=Database\\Seeders\\ReportPagesBrowserSeeder', '--force');
    });
    test.beforeEach(async ({ page }) => {
        artisan('auth:session-inspect', 'clear-throttle');
        await login(page, 'reports-boss@fixture.example');
    });

    test('two calendars in one comparison are named; the reason is given only when it is on record (B5-F08, EC-09)', async ({
        page,
    }) => {
        let reason: Json | null = {
            name: 'Payments',
            at: '2026-12-15',
            from: 'Mon–Fri 08:00–20:00',
            to: 'every day 08:00–22:00',
        };
        await changed(page, '**/reports/agent/panels?*', (answer) => {
            for (const panel of Object.values(answer.panels as Record<string, Json>)) {
                for (const head of (panel.metrics as Json[] | undefined) ?? []) {
                    const formula = head.formula as Json;
                    if (formula.clock !== 'business') continue;
                    formula.calendars = {
                        now: [{ name: 'Payments', hours: 'every day 08:00–22:00' }],
                        before: [{ name: 'Payments', hours: 'Mon–Fri 08:00–20:00' }],
                        differ: true,
                        changed: reason,
                    };
                }
            }
        });
        await page.goto('/reports/agent?preset=last_30_days&compare=previous');
        await settled(page);
        const banner = page.getByTestId('banner-calendars');
        await expect(banner).toContainText('These two periods used different business hours');
        await expect(banner).toContainText('every day 08:00–22:00');
        await expect(banner).toContainText('Mon–Fri 08:00–20:00');
        await expect(banner).toContainText('The comparison is still valid.');
        await expect(banner).toContainText('The hours of “Payments” changed on');
        await axeClean(page, 'two calendars');

        reason = null;
        await page.reload();
        await settled(page);
        await expect(banner).toContainText('The comparison is still valid.');
        await expect(banner).not.toContainText('changed on');
    });

    test('both clock changes are told: an hour that comes twice, and an hour that was not there (B5-K08, EC-01)', async ({
        page,
    }) => {
        // The fixture lives in a zone without clock changes; the page is told that it stands in Berlin.
        await page.route('**/reports/team?*', async (route) => {
            const response = await route.fetch();
            const body = (await response.text())
                .replaceAll('Africa\\/Addis_Ababa', 'Europe\\/Berlin')
                .replaceAll('Africa/Addis_Ababa', 'Europe/Berlin');
            await route.fulfill({ response, body });
        });
        let begin = Date.UTC(2026, 9, 24, 22); // 25 October, 00:00 in Berlin
        let hours = 25;
        await changed(page, '**/reports/team/panels?*', (answer) => {
            const flow = (answer.panels as Record<string, Json>).flow;
            if (!flow) return;
            const at = Array.from({ length: hours }, (_, i) =>
                new Date(begin + i * 3_600_000).toISOString(),
            );
            flow.grain = 'hour';
            flow.buckets = at.map((one, i) =>
                hours === 25 && (i === 2 || i === 3)
                    ? { at: one, twice: i === 2 ? 'a' : 'b' }
                    : { at: one },
            );
            for (const line of flow.series as Json[]) {
                line.values = at.map(() => 3);
                line.counts = at.map(() => 3);
            }
        });
        await page.goto('/reports/team?preset=last_30_days&compare=none');
        await settled(page);
        const flow = page.getByTestId('panel-flow');
        await expect(flow).toContainText(
            'the clock went back: the hour 02 comes twice and is written 02a and 02b',
        );
        await flow.getByRole('button', { name: 'Table view' }).click();
        await expect(flow.getByRole('rowheader', { name: /02a/ })).toHaveCount(1);
        await expect(flow.getByRole('rowheader', { name: /02b/ })).toHaveCount(1);

        begin = Date.UTC(2026, 2, 28, 23); // 29 March, 00:00 in Berlin
        hours = 23;
        await page.reload();
        await settled(page);
        await expect(flow).toContainText('the clock went forward: the hour 02 did not exist');
        await expect(flow).not.toContainText('comes twice');
    });

    test('a list that stops says at how many, of how many, and where the rest is (B5-F13, EC-07)', async ({
        page,
    }) => {
        await changed(page, '**/reports/team/panels?*', (answer) => {
            const panel = (answer.panels as Record<string, Json>)['kpi:queue.volume_in'];
            for (const head of (panel?.metrics as Json[] | undefined) ?? []) {
                (head.total as Json).value = 34_812;
            }
        });
        await changed(page, '**/reports/data/list?*', (answer) => {
            Object.assign(answer, { total: 10_000, cap: 10_000, capped: true });
        });
        await page.goto('/reports/team');
        await settled(page);
        await page.getByTestId('panel-kpi:queue.volume_in').locator('.rc-open').first().click();
        const capped = page.getByTestId('list-capped');
        await expect(capped).toContainText('Showing the first 10,000 of 34,812.');
        await axeClean(page, 'a capped list');
        await capped.getByRole('button', { name: 'Export all' }).click();
        await expect(page.getByRole('dialog').last()).toContainText('Export');
    });

    test('without motion every line, mark and skeleton stands still and is complete (B5-L10)', async ({
        page,
    }) => {
        const moving = () =>
            page.evaluate(() =>
                document
                    .getAnimations()
                    .filter((one) => Number(one.effect?.getComputedTiming().duration ?? 0) > 1)
                    .map(
                        (one) => (one.effect as KeyframeEffect).target?.className.toString() ?? '',
                    ),
            );
        for (const path of ['/reports', '/reports/ai', '/reports/live', '/reports/dashboards']) {
            await page.goto(path);
            expect(await moving(), `${path} while it loads`).toEqual([]);
            await settled(page);
            expect(await moving(), path).toEqual([]);
        }
        await page.goto('/reports/team');
        await settled(page);
        const cut = await page
            .locator('svg.spark')
            .evaluateAll(
                (all) => all.filter((one) => getComputedStyle(one).clipPath !== 'none').length,
            );
        expect(cut).toBe(0);
    });

    test('a session that ended in the middle says so and leads to the sign-in page', async ({
        page,
        context,
    }) => {
        await page.goto('/reports/customer');
        await settled(page);
        await context.clearCookies();
        await page.getByTestId('filter-compare').click();
        await page.getByTestId('compare-year').click();
        const gone = page.getByRole('alert').filter({ hasText: 'You were signed out' });
        await expect(gone).toBeVisible();
        await expect(gone.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    });
});
