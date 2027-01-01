import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/**
 * Doc 15 FR-07, FR-08, FR-09 (B5-S04, B5-S05, B5-S06) — the report pages in a real browser:
 *
 *  - every family opens at 1440 and 375, light and dark, without a sideways scroll and axe-clean;
 *  - a filter reaches the numbers, the address and the next visit; Reset takes it back;
 *  - a number opens the list it was counted from, with as many lines as it says; a rate shows its two halves first;
 *    Back, Escape and the focus do what a reader expects;
 *  - without the right to people's figures the list is complete and nameless (SEC-02);
 *  - one panel that fails leaves the others alone (FS-05), and the feed of the home page likewise;
 *  - a cell of a heat map and an hour of a line open exactly their own list (BR-06);
 *  - everything to press on a phone is 44 by 44, nothing jumps when the numbers come, and a sheet of paper cuts nothing off.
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
const READER = 'reports-reader@fixture.example';
const FAMILIES = [
    'agent',
    'team',
    'customer',
    'ai',
    'telegram',
    'livechat',
    'sms',
    'sla',
    'platform',
];

/** The first full week of the fixture: 4 tickets a day, 7 on the Friday, 31 in all. */
function firstWeek(days = 7): string {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Addis_Ababa' }).format();
    const monday = new Date(`${parts}T12:00:00Z`);
    monday.setUTCDate(monday.getUTCDate() - ((monday.getUTCDay() + 6) % 7) - 42);
    const sunday = new Date(monday);
    sunday.setUTCDate(sunday.getUTCDate() + days - 1);
    const day = (at: Date): string => at.toISOString().slice(0, 10);
    return `preset=custom&from=${day(monday)}&to=${day(sunday)}&compare=none`;
}

async function login(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function theme(page: Page, name: 'light' | 'dark'): Promise<void> {
    await page.evaluate(
        (value) => document.documentElement.setAttribute('data-theme', value),
        name,
    );
}

async function expectAxeClean(page: Page, context: string): Promise<void> {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'])
        .analyze();
    expect(
        results.violations.map((v) => `${v.id}: ${v.nodes[0]?.html ?? ''}`),
        context,
    ).toEqual([]);
}

async function settled(page: Page): Promise<void> {
    await expect(page.locator('[aria-busy="true"]')).toHaveCount(0, { timeout: 20_000 });
}

/** The number of a key figure as a person reads it. */
const figure = (page: Page, metric: string) =>
    page.getByTestId(`panel-kpi:${metric}`).locator('.rc-open').first();

test.use({ contextOptions: { reducedMotion: 'reduce' } });
test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\ReportPagesBrowserSeeder', '--force');
});
test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

test.describe('the home of the reports', () => {
    test('shows eight families, what the badge means, and is axe-clean in both themes and widths', async ({
        page,
    }) => {
        await login(page, BOSS);
        for (const width of [1440, 375]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/reports');
            await settled(page);
            await expect(page.locator('[data-testid^="card-"]:not(p)')).toHaveCount(8);
            await expect(page.getByTestId('card-team')).toContainText(/\d/);
            await expect(page.getByTestId('card-triad')).toBeVisible(); // BR-05 on the card too
            for (const name of ['light', 'dark'] as const) {
                await theme(page, name);
                await expectAxeClean(page, `home ${width} ${name}`);
            }
            const over = await page.evaluate(
                () => document.documentElement.scrollWidth - window.innerWidth,
            );
            expect(over, `home ${width}`).toBeLessThanOrEqual(0);
        }

        const badge = page.getByTestId('verified-badge').getByRole('button');
        await badge.click();
        await expect(page.getByTestId('verified-badge-means')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('verified-badge-means')).toHaveCount(0);
        await expect(badge).toBeFocused();
    });

    test('keeps working when the feed alone fails', async ({ page }) => {
        await login(page, BOSS);
        await page.route('**/reports/data/feed', (route) =>
            route.fulfill({ status: 503, contentType: 'application/json', body: '{}' }),
        );
        await page.goto('/reports');
        await expect(page.getByTestId('feed-failed')).toBeVisible();
        await expect(page.getByTestId('card-team')).toContainText(/\d/);
        await expectAxeClean(page, 'feed failed');

        await page.unroute('**/reports/data/feed');
        await page.getByTestId('feed-retry').click();
        await expect(page.getByTestId('feed-failed')).toHaveCount(0);
    });

    test('has its menu in a drawer on a phone, and the focus stays in it', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 812 });
        await login(page, BOSS);
        await page.goto('/reports');
        const open = page.getByTestId('reports-menu');
        await open.click();
        const drawer = page.getByTestId('reports-drawer');
        await expect(drawer.getByTestId('reports-nav-sla')).toBeVisible();
        for (let i = 0; i < 25; i++) await page.keyboard.press('Tab');
        expect(await drawer.evaluate((element) => element.contains(document.activeElement))).toBe(
            true,
        );
        await page.keyboard.press('Escape');
        await expect(drawer).toHaveCount(0);
        await expect(open).toBeFocused();
    });
});

test.describe('the report pages', () => {
    for (const width of [1440, 375]) {
        test(`all nine open at ${width}, both themes, axe-clean, without a sideways scroll`, async ({
            page,
        }) => {
            test.setTimeout(240_000);
            await login(page, BOSS);
            await page.setViewportSize({ width, height: 900 });
            for (const family of FAMILIES) {
                await page.goto(`/reports/${family}`);
                await settled(page);
                await expect(page.locator('h1')).toBeVisible();
                await expect(page.getByTestId('kpi-row')).toBeVisible();
                for (const name of ['light', 'dark'] as const) {
                    await theme(page, name);
                    await expectAxeClean(page, `${family} ${width} ${name}`);
                }
                const over = await page.evaluate(
                    () => document.documentElement.scrollWidth - window.innerWidth,
                );
                expect(over, `${family} ${width}`).toBeLessThanOrEqual(0);
            }
        });
    }

    test('the triad of the AI is one group and stands first (BR-05)', async ({ page }) => {
        await login(page, BOSS);
        await page.goto(`/reports/ai?${firstWeek()}`);
        await settled(page);
        const triad = page.getByTestId('panel-triad');
        await expect(triad.locator('.rc-open')).not.toHaveCount(0);
        const [first, second] = await Promise.all([
            triad.boundingBox(),
            page.getByTestId('kpi-row').boundingBox(),
        ]);
        expect(first?.y ?? 0).toBeLessThan(second?.y ?? 0);
    });

    test('a filter reaches the numbers, the address and the next visit; Reset takes it back', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        await expect(figure(page, 'queue.volume_in')).toHaveText('31');

        await page.getByTestId('filter-add-department').click();
        const values = page.getByTestId('values-department');
        await expect(page.getByTestId('values-search')).toBeFocused();
        await values.getByText('Fixture Verification').click();
        await values.getByTestId('values-apply').click();
        await settled(page);
        await expect(page.getByTestId('chip-department')).toContainText('Fixture Verification');
        await expect(figure(page, 'queue.volume_in')).toHaveText('7');
        expect(page.url()).toContain('filters[department]');
        await expect(page.getByTestId('filters-kept')).not.toBeEmpty();
        await page.waitForTimeout(600); // the note to the server goes out a moment after the last change

        // the same address for somebody else, or for the same person tomorrow
        await page.goto('/reports/team');
        await settled(page);
        await expect(page.getByTestId('chip-department')).toContainText('Fixture Verification');
        await expect(figure(page, 'queue.volume_in')).toHaveText('7');

        await page.getByTestId('filters-reset').click();
        await settled(page);
        await expect(page.getByTestId('chip-department')).toHaveCount(0);
        expect(page.url()).toContain('preset=last_30_days');
        await page.waitForTimeout(600);
        await page.goto('/reports/team');
        await expect(page.getByTestId('chip-department')).toHaveCount(0);
    });

    test('the date range takes two days, says what is wrong, and names the grain', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto('/reports/sla');
        await settled(page);
        await page.getByTestId('filter-range').click();
        await page.getByTestId('range-custom').click();
        await page.getByTestId('range-from').fill('2026-12-31');
        await page.getByTestId('range-to').fill('2026-12-01');
        await page.getByTestId('range-apply').click();
        await expect(page.getByRole('alert')).toBeVisible();
        await page.getByTestId('range-from').fill('2026-11-30');
        await page.getByTestId('range-apply').click();
        await settled(page);
        expect(page.url()).toContain('from=2026-11-30&to=2026-12-01');
        await expect(page.getByTestId('report-sub')).toContainText('hourly');
        await page.getByTestId('filters-reset').click();
    });

    test('the filter sheet of a phone does what the bar does', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 812 });
        await login(page, BOSS);
        await page.goto(`/reports/customer?${firstWeek()}`);
        await settled(page);
        await page.getByTestId('filter-sheet-open').click();
        const sheet = page.getByTestId('filter-sheet');
        await sheet.getByTestId('sheet-department').click();
        await sheet.getByText('Fixture Payments').click();
        await sheet.getByTestId('values-apply').click();
        await expectAxeClean(page, 'filter sheet');
        await sheet.getByTestId('filter-sheet-show').click();
        await expect(sheet).toHaveCount(0);
        await settled(page);
        await expect(page.getByTestId('filter-sheet-open')).toContainText('Fixture Payments');
        await expect(figure(page, 'tickets.created')).toHaveText('24');
    });

    test('one panel that fails leaves the others alone and can be asked again (FS-05)', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.route('**/reports/team/panels?panels=flow&**', (route) =>
            route.fulfill({ status: 500, contentType: 'application/json', body: '{}' }),
        );
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        await expect(figure(page, 'queue.volume_in')).toHaveText('31');
        const flow = page.getByTestId('panel-flow');
        await expect(flow.getByRole('button')).toBeVisible();
        await page.unroute('**/reports/team/panels?panels=flow&**');
        await flow.getByRole('button').click();
        await expect(flow.locator('svg').first()).toBeVisible();
    });
});

test.describe('the list behind a number (FR-08, BR-06)', () => {
    test('has as many lines as the number says; Back, Escape and the focus behave', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto(`/reports/agent?${firstWeek()}`);
        await settled(page);
        const handled = figure(page, 'agent.handled');
        await expect(handled).toHaveText('31');
        await handled.click();
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-line')).toHaveCount(31);
        await expect(list.getByTestId('list-title')).toContainText('31');
        await expect(list.getByTestId('list-line').first().locator('a')).toHaveAttribute(
            'href',
            /\/inbox\/t\//,
        );
        for (const name of ['light', 'dark'] as const) {
            await theme(page, name);
            await expectAxeClean(page, `list ${name}`);
        }

        await page.keyboard.press('Escape');
        await expect(list).toHaveCount(0);
        await expect(handled).toBeFocused();
        await expect(handled).toHaveText('31'); // the page below was not drawn anew

        await handled.click();
        await expect(list).toBeVisible();
        const link = page.url();
        await page.goBack();
        await expect(list).toHaveCount(0);
        await page.goForward();
        await expect(list.getByTestId('list-line')).toHaveCount(31);

        // the list has an address of its own
        await page.goto(link);
        await expect(page.getByTestId('list-behind').getByTestId('list-line')).toHaveCount(31);
        await page.getByTestId('list-close').click();
        await expect(page.getByTestId('list-behind')).toHaveCount(0);
        expect(page.url()).not.toContain('list=');
    });

    test('a rate shows its two halves first, each with a list of its own (B5-F12)', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto(`/reports/agent?${firstWeek()}`);
        await settled(page);
        await figure(page, 'agent.reopen_rate').click();
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-halves')).toBeVisible();
        await expect(list.getByTestId('half-per')).toBeEnabled();
        await expectAxeClean(page, 'halves');
        await list.getByTestId('half-per').click();
        await expect(list.getByTestId('list-line').first()).toBeVisible();
        await page.goBack();
        await expect(list.getByTestId('list-halves')).toBeVisible();
        await page.goBack();
        await expect(list).toHaveCount(0);
    });

    test('a cell of the table opens its own slice, and a cut can be taken away', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        const row = page.getByTestId('panel-by_queue').getByRole('row', { name: /Verification/ });
        await row.locator('.rc-open').first().click();
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-line')).toHaveCount(7);
        await expect(list.getByTestId('cut-queue')).toContainText('Fixture Verification');
        await list.getByTestId('cut-queue').getByRole('button').click();
        await expect(list.getByTestId('list-line')).toHaveCount(31);
    });

    test('without the right to names: the whole list, no colleague, and only one’s own department', async ({
        page,
    }) => {
        await login(page, READER);
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        await expect(page.getByTestId('filter-add-agent')).toHaveCount(0);
        await expect(page.getByTestId('reports-nav-platform')).toHaveCount(0);
        await expect(figure(page, 'queue.volume_in')).toHaveText('24'); // the same page, counted for this reader
        await figure(page, 'queue.volume_in').click();
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-line')).toHaveCount(24);
        await expect(list.getByTestId('list-agents-hidden')).toBeVisible();
        await expect(list).not.toContainText('Sara Bekele');
        await expect(list.getByTestId('list-export')).toHaveCount(0);
    });
});

test.describe('the numbers between the lines open their own list (BR-06)', () => {
    test('a cell of the heat map: one stop for the Tab key, arrows inside, its weekday and hour in the list', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        const heat = page.getByTestId('panel-busy_hours');
        await expect(heat.locator('[data-cell][tabindex="0"]')).toHaveCount(1);
        await heat.locator('[data-cell="1-8"]').focus();
        for (let day = 2; day <= 5; day++) await page.keyboard.press('ArrowDown');
        await expect(heat.locator('[data-cell="5-8"]')).toBeFocused();
        await page.keyboard.press('Enter');
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-line')).toHaveCount(1); // Friday, 08:00
        await expect(list.getByTestId('cut-weekday')).toContainText('Friday');
        await expect(list.getByTestId('cut-hour')).toContainText('08:00');
        await expectAxeClean(page, 'list of a cell');
        await list.getByTestId('cut-hour').getByRole('button').click();
        await expect(list.getByTestId('list-line')).toHaveCount(7); // the whole Friday
        await page.keyboard.press('Escape');
        await expect(list).toHaveCount(0);
    });

    test('an hour of a line is an hour in the list, not the whole day', async ({ page }) => {
        await login(page, BOSS);
        await page.goto(`/reports/team?${firstWeek(1)}`);
        await settled(page);
        await expect(page.getByTestId('report-sub')).toContainText('hourly');
        await expect(figure(page, 'queue.volume_in')).toHaveText('4');
        const flow = page.getByTestId('panel-flow');
        await flow.getByRole('button', { name: 'Table view' }).click();
        await flow.getByRole('row', { name: /09:00/ }).locator('.rc-open').first().click();
        const list = page.getByTestId('list-behind');
        await expect(list.getByTestId('list-line')).toHaveCount(1);
        await expect(list.getByTestId('list-line')).toContainText('09:15');
    });

    test('without a comparison nothing is called new or changed (B5-F05)', async ({ page }) => {
        await login(page, BOSS);
        await page.goto(`/reports/team?${firstWeek()}`);
        await settled(page);
        await expect(figure(page, 'queue.volume_in')).toHaveText('31');
        await expect(page.locator('.delta-chip')).toHaveCount(0);
        await page.goto(`/reports/team?${firstWeek().replace('compare=none', 'compare=previous')}`);
        await settled(page);
        await expect(page.locator('.delta-chip').first()).toBeVisible();
    });
});

test.describe('on the way from the server to the eye', () => {
    for (const width of [1440, 375]) {
        test(`nothing jumps when the numbers come, at ${width} (B5-F19)`, async ({ page }) => {
            await login(page, BOSS);
            await page.setViewportSize({ width, height: 900 });
            await page.addInitScript(() => {
                const shown = window as unknown as { moved: number };
                shown.moved = 0;
                new PerformanceObserver((list) => {
                    for (const entry of list.getEntries()) {
                        const shift = entry as unknown as {
                            value: number;
                            hadRecentInput: boolean;
                        };
                        if (!shift.hadRecentInput) shown.moved += shift.value;
                    }
                }).observe({ type: 'layout-shift', buffered: true });
            });
            for (const path of ['', '/agent', '/team', '/ai', '/sms']) {
                await page.goto(`/reports${path}`);
                await settled(page);
                await page.waitForTimeout(300);
                const moved = await page.evaluate(
                    () => (window as unknown as { moved: number }).moved,
                );
                expect(moved, `/reports${path} at ${width}`).toBeLessThan(0.1); // "good" by Web Vitals
            }
        });
    }

    test('a sheet of paper cuts no line off and prints light (B5-F18)', async ({ page }) => {
        await login(page, BOSS);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto(`/reports/agent?${firstWeek()}`);
        await settled(page);
        await theme(page, 'dark');
        // The browser takes the picture for the paper right after the event, so it is measured in the same breath.
        const look = (event: string | null) =>
            page.evaluate((name) => {
                if (name) window.dispatchEvent(new Event(name));
                const drawings = [...document.querySelectorAll('.rp-content .line-plot > svg')];
                return {
                    widest: Math.max(...drawings.map((one) => one.getBoundingClientRect().width)),
                    theme: document.documentElement.dataset.theme,
                };
            }, event);
        expect((await look(null)).widest).toBeGreaterThan(900);
        const paper = await look('beforeprint');
        expect(paper.widest).toBeLessThanOrEqual(691); // A4 without its margins
        expect(paper.theme).toBe('light');
        await look('afterprint');
        await expect.poll(async () => (await look(null)).widest).toBeGreaterThan(900);
        expect((await look(null)).theme).toBe('dark');
    });
});

test.describe('under a finger', () => {
    test.use({ hasTouch: true, viewport: { width: 375, height: 812 } });

    test('every place to press on a phone is 44 by 44 (WCAG 2.5.5, B5-F17)', async ({ page }) => {
        await login(page, BOSS);
        for (const path of ['', '/agent', '/team', '/ai']) {
            await page.goto(`/reports${path}`);
            await settled(page);
            const small = await page.evaluate(() =>
                [...document.querySelectorAll<HTMLElement>('.rp-main button, .rp-main select')]
                    .filter((one) => one.getClientRects().length > 0)
                    .map((one) => {
                        const box = one.getBoundingClientRect();
                        const after = getComputedStyle(one, '::after');
                        const larger = after.content !== 'none' && after.position === 'absolute';
                        return {
                            what: one.className || one.tagName,
                            wide: Math.max(box.width, larger ? parseFloat(after.width) : 0),
                            high: Math.max(box.height, larger ? parseFloat(after.height) : 0),
                        };
                    })
                    .filter((one) => one.wide < 43.5 || one.high < 43.5),
            );
            expect(small, `/reports${path}`).toEqual([]);
        }
    });
});

test('the inbox shows the way to the reports to those who may go', async ({ page }) => {
    await login(page, READER);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.getByTestId('rail-reports').click();
    await expect(page.getByTestId('reports-shell')).toBeVisible();
});
