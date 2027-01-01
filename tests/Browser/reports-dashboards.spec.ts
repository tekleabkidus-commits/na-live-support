import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type Page } from '@playwright/test';

/**
 * Doc 15 FR-12 … FR-15, T-07, SEC-04 (B5-S07, B5-S03): one's own dashboards and the wall, in a real browser:
 *
 *  - a board is built from the dictionary, with the mouse, with the keyboard alone and on a phone, saved and found again;
 *  - an AI rate comes with its two companions or not at all (BR-05), and a clash of two editors loses nobody's work;
 *  - who shares sees who is shut out; who may not see a number sees a lock, and without the right to reports, nothing;
 *  - the wall needs no sign-in, shows nobody's figures, turns its pages, has nothing that can be pressed, and goes dark
 *    when it is ended.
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
const NO_REPORTS = 'reports-none@fixture.example';
const PRESSABLE =
    'a, button, input, select, textarea, summary, [tabindex], [contenteditable], [role="slider"], [onclick]';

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
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(
        results.violations.map((v) => `${v.id}: ${v.nodes[0]?.html ?? ''}`),
        context,
    ).toEqual([]);
}

async function noSidewaysScroll(page: Page, context: string): Promise<void> {
    const over = await page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );
    expect(over, context).toBeLessThanOrEqual(0);
}

async function settled(page: Page): Promise<void> {
    await expect(page.locator('[aria-busy="true"]')).toHaveCount(0, { timeout: 20_000 });
}

const card = (page: Page, name: string) =>
    page.locator('[data-board]').filter({ has: page.getByRole('link', { name, exact: true }) });

/** Opens a board of the list; `edit` goes straight into the builder. */
async function open(page: Page, name: string, edit = false): Promise<string> {
    await page.goto('/reports/dashboards');
    await card(page, name)
        .getByRole('link')
        .nth(edit ? 1 : 0)
        .click();
    await page.waitForURL(/\/reports\/dashboards\/[0-9a-f-]{36}/);
    await settled(page);
    return new URL(page.url()).pathname;
}

/** What the grid says, in cells: where a widget begins and how much it takes. */
const place = (page: Page, id: string) =>
    page.locator(`[data-widget="${id}"]`).evaluate((element) => {
        const { gridColumnStart, gridColumnEnd, gridRowStart, gridRowEnd } = (
            element as HTMLElement
        ).style;
        return [gridColumnStart, gridColumnEnd, gridRowStart, gridRowEnd].join(' ');
    });

test.use({
    contextOptions: { reducedMotion: 'reduce' },
    viewport: { width: 1440, height: 900 },
});
test.beforeEach(() => {
    artisan('db:seed', '--class=Database\\Seeders\\ReportDashboardsBrowserSeeder', '--force');
    artisan('auth:session-inspect', 'clear-throttle');
});

test.describe('the list and the page', () => {
    for (const width of [1440, 375]) {
        test(`open in both themes at ${width} without a sideways scroll and axe-clean`, async ({
            page,
        }) => {
            await login(page, BOSS);
            await page.setViewportSize({ width, height: 900 });
            await page.goto('/reports/dashboards');
            await expect(page.getByTestId('boards-mine').locator('[data-board]')).toHaveCount(3);
            for (const name of ['light', 'dark'] as const) {
                await theme(page, name);
                await expectAxeClean(page, `list ${width} ${name}`);
            }
            await noSidewaysScroll(page, `list ${width}`);

            await open(page, 'Night shift board');
            await expect(page.getByTestId('board-canvas').locator('[data-widget]')).toHaveCount(7);
            for (const name of ['light', 'dark'] as const) {
                await theme(page, name);
                await expectAxeClean(page, `board ${width} ${name}`);
            }
            await noSidewaysScroll(page, `board ${width}`);
        });
    }

    test('one widget that fails leaves the others standing, and is read again alone (FS-05)', async ({
        page,
    }) => {
        await login(page, BOSS);
        await page.route('**/reports/dashboards/*/panels?*', async (route) => {
            const response = await route.fetch();
            const body = (await response.json()) as { panels: Record<string, { state: string }> };
            if (body.panels.w2) body.panels.w2 = { ...body.panels.w2, state: 'error' };
            await route.fulfill({ response, json: body });
        });
        await open(page, 'Night shift board');
        const failed = page.locator('[data-widget="w2"]');
        await expect(failed.getByRole('button')).toHaveCount(1);
        await expect(failed).not.toContainText(/\d/);
        await expect(page.locator('[data-widget="w7"]')).toContainText('Fixture Payments');
        const retry = await failed.getByRole('button').boundingBox();
        const room = await failed.boundingBox();
        expect(retry!.y + retry!.height).toBeLessThanOrEqual(room!.y + room!.height); // a low card, and still pressable
        await expectAxeClean(page, 'one widget failed');

        await page.unroute('**/reports/dashboards/*/panels?*');
        await failed.getByRole('button').click();
        await expect(failed).toContainText(/\d/);
    });

    test('every widget keeps its drawing inside its card, and a live number leads to the floor', async ({
        page,
    }) => {
        await login(page, BOSS);
        for (const width of [1440, 375]) {
            await page.setViewportSize({ width, height: 900 });
            await open(page, 'Night shift board');
            const out = await page.evaluate(() =>
                [...document.querySelectorAll<HTMLElement>('[data-widget]')]
                    .filter((card) => {
                        const room = card.getBoundingClientRect();
                        return [...card.querySelectorAll('svg, .value, table, button')].some(
                            (one) => {
                                const box = one.getBoundingClientRect();
                                return (
                                    box.width > 0 &&
                                    !one.closest('.sr-only, [class*="scroll"]') &&
                                    (box.right > room.right + 1 ||
                                        box.left < room.left - 1 ||
                                        (/^(svg|BUTTON)$/.test(one.tagName) &&
                                            box.bottom > room.bottom + 1))
                                );
                            },
                        );
                    })
                    .map((card) => card.dataset.widget),
            );
            expect(out, `${width}`).toEqual([]);
        }
        // nothing counted stands behind a number of now: the floor itself does (BR-03)
        await page.locator('[data-widget="w1"] .rc-open').click();
        await page.waitForURL('**/reports/live');
    });

    test('a deleted queue is named and nothing is counted instead (EC-11); parts and total agree', async ({
        page,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board');
        const gone = page.locator('[data-widget="w6"]').getByTestId('filter-gone');
        await expect(gone).toContainText('Fixture Promotions');
        await expect(gone).not.toContainText(/\d/);

        const cells = await page
            .locator('[data-widget="w7"] tr')
            .evaluateAll((rows) =>
                rows
                    .slice(1)
                    .map((row) => Number(row.querySelector('td')?.textContent?.replace(/\D/g, ''))),
            );
        expect(cells).toHaveLength(3);
        expect(cells[0]).toBeGreaterThan(0);
        expect((cells[0] ?? 0) + (cells[1] ?? 0)).toBe(cells[2]);
    });
});

test.describe('the builder', () => {
    test('builds a board from nothing, saves it and finds it again as it was', async ({ page }) => {
        await login(page, BOSS);
        await page.goto('/reports/dashboards');
        await page.getByTestId('board-new').click();
        await expect(page.getByTestId('board-empty')).toBeVisible();
        await expect(page.getByTestId('board-save')).toBeDisabled();
        await expectAxeClean(page, 'empty canvas');

        await page.getByTestId('palette-kpi_card').click();
        await page.getByTestId('metric-open').or(page.getByTestId('metric-search')).first().click();
        const search = page.getByTestId('metric-search');
        await search.fill('tickets.resolved');
        await expectAxeClean(page, 'metric picker');
        await search.press('Enter');
        await expect(page.locator('[data-widget]').first()).toContainText(/\d/);

        // no name, no board
        await page.getByTestId('board-save').click();
        await expect(page.getByRole('alert').first()).toBeVisible();
        await page.getByTestId('board-name').fill('Tuesday board');
        await page.getByTestId('board-save').click();
        await expect(page.getByTestId('board-dirty')).toHaveCount(0);
        await page.waitForURL(/\/reports\/dashboards\/[0-9a-f-]{36}/);

        await open(page, 'Tuesday board');
        await expect(page.locator('[data-widget]')).toHaveCount(1);
        await expect(page.locator('[data-widget]').first()).toContainText(/\d/);
    });

    test('offers only what the metric allows: no agent split without a person’s metric, no band on a rate that has none', async ({
        page,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        await page.getByTestId('cover-w3').click();
        // a time has six ways to be counted, each its own entry of the dictionary; none of them is a sum
        const ways = page.locator('[data-way]');
        await expect(ways).toHaveCount(6);
        await expect(page.locator('[data-way*="sum"]')).toHaveCount(0);
        await page.locator('[data-way="tickets.frt.p90"]').click();
        await expect(page.locator('[data-way="tickets.frt.p90"]')).toHaveAttribute(
            'aria-pressed',
            'true',
        );
        await expect(page.getByTestId('board-dirty')).toBeVisible();
        await page.getByTestId('band-upto').first().fill('12');
        await page.getByTestId('band-upto').first().press('Enter');
        await expectAxeClean(page, 'inspector light');
        await theme(page, 'dark');
        await expectAxeClean(page, 'inspector dark');
    });

    test('an AI rate comes with its companions or not at all (BR-05)', async ({ page }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        await page.getByTestId('cover-w2').click();
        await page.getByTestId('metric-open').click();
        await page.getByTestId('metric-search').fill('ai.resolution_rate');
        await page.locator('[role="option"][data-key="ai.resolution_rate"]').click();
        await expect(page.getByTestId('triad-ask').locator('li')).toHaveCount(3);
        await expect(page.getByTestId('board-dirty')).toHaveCount(0); // nothing is taken over yet
        await expectAxeClean(page, 'triad');
        await page.getByTestId('triad-all').click();
        await expect(page.getByTestId('triad-ask')).toHaveCount(0);
        await settled(page);
        await expect(page.getByTestId('inspector').locator('.rb-beside li')).toHaveCount(2);
        await page.getByTestId('board-save').click();
        await expect(page.getByTestId('board-dirty')).toHaveCount(0);
    });

    test('is worked from the keyboard alone: move, resize, reorder, remove', async ({ page }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        const cover = page.getByTestId('cover-w6');
        await cover.focus();
        expect(await place(page, 'w6')).toBe('1 span 4 8 span 4');
        await page.keyboard.press('Shift+ArrowLeft');
        await expect.poll(() => place(page, 'w6')).toBe('1 span 3 8 span 4');
        await page.keyboard.press('ArrowRight');
        await expect.poll(() => place(page, 'w6')).toBe('2 span 3 8 span 4');
        await expect(cover).toBeFocused();
        await page.keyboard.press('Shift+ArrowUp');
        await expect.poll(() => place(page, 'w6')).toBe('2 span 3 8 span 3');
        await page.keyboard.press('Delete');
        await expect(page.getByTestId('board-ask-no')).toBeFocused();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Enter');
        await expect(page.locator('[data-widget="w6"]')).toHaveCount(0);

        await page.getByTestId('palette-bar').focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('[data-type="bar"]')).toHaveCount(1);
    });

    test('is worked with the mouse: a card is moved, stretched and taken from the palette', async ({
        page,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        const drag = async (testid: string, dx: number, dy: number): Promise<void> => {
            const box = await page.getByTestId(testid).boundingBox();
            if (!box) throw new Error(testid);
            const [x, y] = [
                box.x + Math.min(20, box.width / 2),
                box.y + Math.min(20, box.height / 2),
            ];
            await page.mouse.move(x, y);
            await page.mouse.down();
            await page.mouse.move(x + dx / 2, y + dy / 2, { steps: 4 });
            await page.mouse.move(x + dx, y + dy, { steps: 4 });
            await page.mouse.up();
        };
        const cell = await page
            .getByTestId('board-canvas')
            .evaluate((element) => (element.clientWidth + 10) / 12);

        await page.getByTestId('cover-w6').scrollIntoViewIfNeeded();
        await drag('corner-w6', -cell, -54);
        await expect.poll(() => place(page, 'w6')).toBe('1 span 3 8 span 3');
        await drag('cover-w6', cell, 0);
        await expect.poll(() => place(page, 'w6')).toBe('2 span 3 8 span 3');

        // what is held goes back where it was when Escape is pressed
        const box = await page.getByTestId('cover-w6').boundingBox();
        if (!box) throw new Error('w6');
        await page.mouse.move(box.x + 40, box.y + 40);
        await page.mouse.down();
        await page.mouse.move(box.x + 40 + cell, box.y + 40, { steps: 4 });
        await page.keyboard.press('Escape');
        await page.mouse.up();
        expect(await place(page, 'w6')).toBe('2 span 3 8 span 3');

        await page.evaluate(() => window.scrollTo(0, 0));
        const from = await page.getByTestId('palette-line').boundingBox();
        const canvas = await page.getByTestId('board-canvas').boundingBox();
        if (!from || !canvas) throw new Error('palette');
        await page.mouse.move(from.x + 40, from.y + 20);
        await page.mouse.down();
        await page.mouse.move(canvas.x + 300, canvas.y + 200, { steps: 8 });
        await page.mouse.up();
        await expect(page.locator('[data-type="line"]')).toHaveCount(2);
    });

    test('does not let work be lost: leaving asks, and giving up is a decision', async ({
        page,
    }) => {
        await login(page, BOSS);
        const path = await open(page, 'Empty board', true);
        await page.getByTestId('add-first').click();
        await expect(page.getByTestId('board-dirty')).toBeVisible();
        await page.locator('.rp-back').first().click();
        const ask = page.getByTestId('board-ask');
        await expect(ask).toBeVisible();
        await expectAxeClean(page, 'leaving');
        expect((await page.getByTestId('board-ask-yes').boundingBox())?.height).toBeGreaterThan(47);
        await page.keyboard.press('Escape');
        await expect(ask).toHaveCount(0);
        expect(new URL(page.url()).pathname).toBe(path);

        await page.locator('.rp-back').first().click();
        await page.getByTestId('board-leave-drop').click();
        await page.waitForURL((url) => url.pathname !== path);
        await open(page, 'Empty board');
        await expect(page.locator('[data-widget]')).toHaveCount(0);
    });

    test('what is changed while a save is on its way is still a change (B5-H13)', async ({
        page,
    }) => {
        await login(page, BOSS);
        await open(page, 'Empty board', true);
        let arrive = (): void => {};
        const held = new Promise<void>((resolve) => (arrive = resolve));
        await page.route('**/reports/dashboards/*', async (route) => {
            if (route.request().method() === 'PUT') await held;
            await route.continue();
        });
        await page.getByTestId('board-name').fill('Empty board, named');
        await page.getByTestId('board-save').click();
        await page.getByTestId('add-first').click();
        arrive();
        await expect(page.getByTestId('board-save')).toBeEnabled();
        await expect(page.getByTestId('board-dirty')).toBeVisible();
    });

    test('two editors: the second is told, and can keep the work as a copy', async ({
        page,
        context,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        const other = await context.newPage();
        await open(other, 'Night shift board', true);

        await other.getByTestId('board-name').fill('Night shift board, tidy');
        await other.getByTestId('board-save').click();
        await expect(other.getByTestId('board-dirty')).toHaveCount(0);

        await page.getByTestId('board-name').fill('Night shift board, mine');
        await page.getByTestId('board-save').click();
        const conflict = page.getByTestId('board-conflict');
        await expect(conflict).toBeVisible();
        await expectAxeClean(page, 'conflict');
        await conflict.getByRole('button').nth(1).click();
        await expect(conflict).toHaveCount(0);
        await page.goto('/reports/dashboards');
        await expect(card(page, 'Night shift board, tidy')).toHaveCount(1);
        await expect(page.getByTestId('boards-mine').locator('[data-board]')).toHaveCount(4);
    });

    test('works on a phone: add, order, change and save', async ({ page }) => {
        await page.setViewportSize({ width: 375, height: 812 });
        await login(page, BOSS);
        await open(page, 'Night shift board', true);
        const list = page.getByTestId('phone-board').locator('[data-widget]');
        await expect(list).toHaveCount(7);
        await expect(list.first()).toHaveAttribute('data-widget', 'w1');
        await list.first().getByRole('button').nth(2).click();
        await expect(list.nth(1)).toHaveAttribute('data-widget', 'w1');

        await page.getByTestId('phone-add').click();
        await expectAxeClean(page, 'phone palette');
        await page.getByTestId('palette-close').click();
        await page.locator('[data-widget="w3"] button').first().click();
        const sheet = page.getByTestId('inspector-sheet');
        await expect(sheet).toBeVisible();
        for (const name of ['light', 'dark'] as const) {
            await theme(page, name);
            await expectAxeClean(page, `phone inspector ${name}`);
        }
        await noSidewaysScroll(page, 'phone builder');
        await sheet.getByTestId('widget-title').fill('First reply');
        await sheet.getByTestId('widget-title').press('Tab');
        await sheet.getByTestId('inspector-close').click();
        await expect(page.locator('[data-widget="w3"]')).toContainText('First reply');
        await page.getByTestId('board-save').click();
        await expect(page.getByTestId('board-dirty')).toHaveCount(0);
    });

    test('deletes only after asking, and says that others lose the board too', async ({ page }) => {
        await login(page, BOSS);
        await page.goto('/reports/dashboards');
        await card(page, 'Night shift board').getByTestId('board-delete').click();
        const ask = page.getByTestId('board-ask');
        await expect(ask).toContainText('2'); // the two of the team
        await expect(page.getByTestId('board-ask-no')).toBeFocused();
        await expectAxeClean(page, 'delete');
        await page.getByTestId('board-ask-no').click();
        await expect(card(page, 'Night shift board')).toHaveCount(1);

        await card(page, 'Night shift board').getByTestId('board-delete').click();
        await page.getByTestId('board-ask-yes').click();
        await expect(card(page, 'Night shift board')).toHaveCount(0);
        await page.reload();
        await expect(card(page, 'Night shift board')).toHaveCount(0);
    });
});

test.describe('sharing', () => {
    test('says before it is done who will not see it all, and shows the board as a role sees it', async ({
        page,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board');
        await expect(page.getByTestId('board-health')).toBeVisible();
        await page.getByTestId('board-share').click();
        const dialog = page.getByTestId('share-dialog');
        await expect(dialog.getByTestId('share-health')).toHaveCount(2);
        await expect(dialog.getByTestId('share-health').last()).toContainText('Agent leaderboard');
        await expectAxeClean(page, 'share dialog');
        await dialog.getByTestId('share-private').check();
        await dialog.getByTestId('share-apply').click();
        await expect(dialog).toHaveCount(0);
        await expect(page.getByTestId('board-health')).toHaveCount(0);

        await page.getByTestId('view-as').selectOption({ label: 'Fixture report reader' });
        await expect(page.getByTestId('as-note')).toContainText('Fixture report reader');
        await expect(page.locator('[data-widget="w4"]')).not.toContainText('Dawit');
        await expectAxeClean(page, 'view as');
    });

    test('a reader sees the numbers of their own scope and a lock where a person is counted (US-05)', async ({
        page,
    }) => {
        await login(page, READER);
        await open(page, 'Night shift board');
        await expect(page.locator('[data-widget="w7"]')).toContainText('Fixture Payments');
        await expect(page.locator('[data-widget="w7"]')).not.toContainText('Fixture Verification');
        await expect(page.locator('[data-widget="w4"]')).not.toContainText('Dawit');
        await expect(page.getByTestId('board-edit')).toHaveCount(0);
        await expect(page.getByTestId('board-share')).toHaveCount(0);
        await expect(page.getByTestId('board-tv')).toHaveCount(0);
        await expectAxeClean(page, 'reader');
    });

    test('without the right to reports there is a sentence and no number (EC-05)', async ({
        page,
        browser,
    }) => {
        await login(page, BOSS);
        const path = await open(page, 'Night shift board');
        const other = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
        await login(other, NO_REPORTS);
        const answer = await other.goto(path);
        expect(answer?.status()).toBe(403);
        await expect(other.getByTestId('board-restricted')).toContainText('Night shift board');
        await expect(other.getByTestId('board-canvas')).toHaveCount(0);
        expect(await answer?.text()).not.toContain('tickets.resolved');
        await expectAxeClean(other, 'restricted');
        await other.context().close();
    });
});

test.describe('the wall', () => {
    /** A browser nobody has signed in to. */
    async function screen(browser: Browser): Promise<Page> {
        const context = await browser.newContext({
            ignoreHTTPSErrors: true,
            viewport: { width: 1920, height: 1080 },
            reducedMotion: 'reduce',
        });
        return context.newPage();
    }

    /** A wall is read from four metres: the words on it that are smaller than 24 px. */
    const tiny = (wall: Page): Promise<string[]> =>
        wall.evaluate(() =>
            [...document.querySelectorAll('.wall *')]
                .filter((one) =>
                    [...one.childNodes].some((n) => n.nodeType === 3 && n.textContent?.trim()),
                )
                .filter((one) => !one.closest('.sr-only') && one.getClientRects().length > 0)
                .filter((one) => parseFloat(getComputedStyle(one).fontSize) < 24)
                .map((one) => one.textContent?.trim() ?? ''),
        );

    test('needs no sign-in, has nothing to press, names nobody, turns its pages, and ends', async ({
        page,
        browser,
    }) => {
        test.setTimeout(120_000);
        await login(page, BOSS);
        await open(page, 'Night shift board');
        await page.getByTestId('board-tv').click();
        await expect(page.getByTestId('tv-locked')).toContainText('Agent leaderboard');
        await page.getByTestId('tv-rotate').selectOption('10');
        await page.getByTestId('tv-contrast').check();
        await page.getByTestId('tv-apply').click();
        await expect(page.getByTestId('tv-apply')).toBeDisabled();
        await page.getByTestId('wall-label').fill('Ops room');
        await page.getByTestId('wall-open').click();
        const url = await page.getByTestId('wall-url').inputValue();
        await expectAxeClean(page, 'tv settings');

        const wall = await screen(browser);
        const answer = await wall.goto(
            new URL(url).pathname.replace(/^/, new URL(page.url()).origin),
        );
        expect(answer?.status()).toBe(200);
        expect(answer?.headers()['set-cookie']).toBeUndefined();
        await expect(wall.getByTestId('wall-lock')).toContainText('Agent leaderboard');
        await settled(wall);
        expect(await wall.locator(PRESSABLE).count()).toBe(0);
        expect(await wall.context().cookies()).toEqual([]);
        const html = await wall.content();
        for (const person of ['Dawit', 'Sara', 'ሃና']) expect(html).not.toContain(person);
        expect(
            await wall.evaluate(() => getComputedStyle(document.body).cursor),
            'no cursor on a wall',
        ).toBe('none');
        await expectAxeClean(wall, 'wall');

        expect(await tiny(wall), 'page 1').toEqual([]);

        // the second page comes by itself and holds nothing to press either
        await expect(wall.locator('[data-widget="w7"]')).toBeVisible({ timeout: 25_000 });
        await expect(wall.locator('[data-widget="w1"]')).toHaveCount(0);
        await expect(wall.locator('[data-widget="w7"]')).toContainText('Fixture Payments');
        expect(await wall.locator(PRESSABLE).count()).toBe(0);
        await expectAxeClean(wall, 'wall page 2');
        expect(await tiny(wall), 'page 2').toEqual([]);

        // ended in the list: the link is dead at once, and a wall that is opened with it says so
        await page.goto('/reports/dashboards');
        await page.getByTestId('wall-end').click();
        await page.getByTestId('board-ask-yes').click();
        await expect(page.getByTestId('walls-none')).toBeVisible();
        const after = await wall.reload();
        expect(after?.status()).toBe(404);
        await expect(wall.getByTestId('tv-gone')).toBeVisible();
        await expect(wall.getByTestId('wall')).toHaveCount(0);
        await wall.context().close();
    });

    test('says that the line is down, and goes dark by itself when the board is taken away', async ({
        page,
        browser,
    }) => {
        await login(page, BOSS);
        await open(page, 'Night shift board');
        await page.getByTestId('board-tv').click();
        await page.getByTestId('tv-refresh').selectOption('10');
        await page.getByTestId('tv-apply').click();
        await expect(page.getByTestId('tv-apply')).toBeDisabled();
        await page.getByTestId('wall-label').fill('Ops room');
        await page.getByTestId('wall-open').click();
        const { pathname } = new URL(await page.getByTestId('wall-url').inputValue());

        const wall = await screen(browser);
        await wall.goto(new URL(page.url()).origin + pathname);
        await expect(wall.locator('[data-widget="w2"]')).toContainText(/\d/);
        await wall.context().setOffline(true);
        await expect(wall.getByRole('status')).toBeVisible({ timeout: 25_000 });
        await wall.context().setOffline(false);
        await expect(wall.getByRole('status')).toHaveCount(0, { timeout: 25_000 });

        await page.goto('/reports/dashboards');
        await card(page, 'Night shift board').getByTestId('board-delete').click();
        await page.getByTestId('board-ask-yes').click();
        await expect(card(page, 'Night shift board')).toHaveCount(0);
        await expect(wall.getByTestId('wall')).toHaveCount(0, { timeout: 25_000 });
        await expect(wall.getByTestId('tv')).not.toContainText('Night shift board');
        await wall.context().close();
    });
});
