import { execFileSync } from 'node:child_process';
import { expect, type Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import { finger } from './support/finger';
import { settleList } from './support/settle';

/*
 * Doc 07 §8 — "pull-to-refresh on list", with a real finger (touch events) in a phone view.
 * The mouse version is in inbox-mobile-interactions.spec.ts; a mouse cannot show whether the
 * browser takes the movement for scrolling. Here also: what must stay the browser's own.
 */

test.use({ viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true });

function artisan(...args: string[]): void {
    execFileSync(
        'docker',
        [
            ...['compose', '-f', 'docker/compose.yaml', '-f', 'docker/compose.dev.yaml'],
            ...['exec', '-T', 'app', 'php', 'artisan', ...args],
        ],
        { stdio: 'pipe' },
    );
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxShiftSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

const strip = (page: Page) => page.getByTestId('pull-release-strip');
const refreshing = (page: Page) => page.getByTestId('pull-refreshing-strip');
const orderOf = (page: Page) => page.evaluate(() => window.__inboxList.state().order.join(','));

/** The inbox on a phone, Unassigned, quiet. `asked` counts the questions for the list from now on. */
async function openList(page: Page): Promise<{ x: number; y: number; asked: () => number }> {
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.getByTestId('mobile-views-trigger').click();
    await page.locator('[data-view="unassigned"]').first().click();
    await settleList(page, 'unassigned');
    let asked = 0;
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === '/inbox/list') asked++;
    });
    const box = await page.locator('[data-ticket]').first().boundingBox();
    if (box === null) throw new Error('row not visible');
    return { x: box.x + box.width / 2, y: box.y + box.height / 2, asked: () => asked };
}

/** Nothing of the page took the gesture for something else. */
async function onlyTheList(page: Page): Promise<void> {
    await expect(page.getByTestId('ticket-list')).toBeVisible();
    await expect(page.getByTestId('mobile-selection-bar')).toBeHidden();
    await expect(page.getByTestId('claim-undo-strip')).toBeHidden();
    await expect(page.getByTestId('mobile-actions-sheet')).toBeHidden();
}

test('Doc 07 §8: a finger pulls the list down, the strip says "release", and the release asks the server once', async ({
    page,
}) => {
    const { x, y, asked } = await openList(page);
    const before = await orderOf(page);
    const { press, slide, lift } = await finger(page);

    await press({ x, y });
    await slide({ x, y: y + 130 });
    await expect(strip(page)).toBeVisible();
    // Held: nothing has been asked and nothing has moved under the thumb.
    expect(asked()).toBe(0);
    expect(await orderOf(page)).toBe(before);

    await lift();
    await expect(strip(page)).toBeHidden();
    await expect.poll(asked).toBe(1);
    await expect(refreshing(page)).toBeHidden();
    await onlyTheList(page);

    // And once more: the first pull left nothing behind.
    await press({ x, y });
    await slide({ x, y: y + 130 });
    await expect(strip(page)).toBeVisible();
    await lift();
    await expect.poll(asked).toBe(2);
});

test('Doc 07 §8: a slow pull is a pull, not a long press', async ({ page }) => {
    const { x, y, asked } = await openList(page);
    const { press, slide, lift } = await finger(page);

    await press({ x, y });
    await slide({ x, y: y + 30 }, 6);
    await page.waitForTimeout(700); // longer than a long press takes
    await slide({ x, y: y + 110 }, 40);
    await expect(strip(page)).toBeVisible();
    await lift();
    await expect.poll(asked).toBe(1);
    await onlyTheList(page);
});

test('Doc 07 §8: a short pull, a pull that is taken back and one that the phone breaks off ask nothing', async ({
    page,
}) => {
    const { x, y, asked } = await openList(page);
    const { press, slide, lift, breakOff } = await finger(page);

    await press({ x, y });
    await slide({ x, y: y + 45 });
    await lift();

    await press({ x, y });
    await slide({ x, y: y + 130 });
    await expect(strip(page)).toBeVisible();
    await slide({ x, y: y + 20 });
    await expect(strip(page)).toBeHidden();
    await lift();

    await press({ x, y });
    await slide({ x, y: y + 130 });
    await expect(strip(page)).toBeVisible();
    await breakOff(); // a call comes in
    await expect(strip(page)).toBeHidden();

    await page.waitForTimeout(500);
    expect(asked()).toBe(0);
    await expect(refreshing(page)).toBeHidden();
    await onlyTheList(page);
});

test('Doc 07 §8: the finger still scrolls the list, up and down, and a list that is scrolled down is not pulled', async ({
    page,
}) => {
    const { x, asked } = await openList(page);
    const { press, slide, lift } = await finger(page);
    const scrolled = () => page.locator('#inbox-list').evaluate((region) => region.scrollTop);

    await press({ x, y: 700 });
    await slide({ x, y: 200 }, 12);
    await lift();
    await expect.poll(scrolled).toBeGreaterThan(300);
    await page.waitForTimeout(500);
    const down = await scrolled();

    await press({ x, y: 300 });
    await slide({ x, y: 500 }, 12);
    await expect(strip(page)).toBeHidden();
    await lift();
    await expect.poll(scrolled).toBeLessThan(down - 100);
    await page.waitForTimeout(500);
    expect(asked()).toBe(0);
    await onlyTheList(page);
});

test('Doc 07 §8: a swipe that sinks is not a pull', async ({ page }) => {
    const { x, y, asked } = await openList(page);
    const { press, slide, lift } = await finger(page);

    // It ends far below the row, also further down than sideways: still not a pull.
    await press({ x, y });
    await slide({ x: x - 60, y: y + 4 }, 6);
    await slide({ x: x - 70, y: y + 130 }, 8);
    await expect(strip(page)).toBeHidden();
    await lift();

    // It began downwards and turned: the row is still swiped, and only that.
    await press({ x, y });
    await slide({ x, y: y + 25 }, 3);
    await slide({ x: x - 150, y: y + 75 }, 8);
    await expect(strip(page)).toBeHidden();
    await lift();
    await expect(page.getByTestId('mobile-actions-sheet')).toBeVisible();
    expect(asked()).toBe(0);
});

test("Doc 07 §8: only a pull is kept from the browser: not a push up, a swipe, two fingers or a pull on the page's head", async ({
    page,
}) => {
    const { x, y } = await openList(page);
    const { press, slide, lift } = await finger(page);
    const cdp = await page.context().newCDPSession(page);
    await page.evaluate(() => {
        const seen = window as unknown as { __kept: boolean };
        seen.__kept = false;
        window.addEventListener('touchmove', (event) => {
            seen.__kept ||= event.defaultPrevented;
        });
    });
    const kept = () =>
        page.evaluate(() => {
            const seen = window as unknown as { __kept: boolean };
            const answer = seen.__kept;
            seen.__kept = false;
            return answer;
        });

    await press({ x, y });
    await slide({ x, y: y + 100 });
    await lift();
    expect(await kept(), 'a pull').toBe(true);
    await expect(refreshing(page)).toBeHidden();

    await press({ x, y: y + 200 });
    await slide({ x, y: y + 100 });
    await lift();
    expect(await kept(), 'a push up').toBe(false);
    // Back to the top, and at rest there (the push up still rolls on for a moment).
    const region = page.locator('#inbox-list');
    await expect
        .poll(async () => {
            await region.evaluate((list) => list.scrollTo(0, 0));
            await page.waitForTimeout(300);
            return await region.evaluate((list) => list.scrollTop);
        })
        .toBe(0);

    await press({ x, y });
    await slide({ x: x + 40, y });
    await lift();
    expect(await kept(), 'a swipe').toBe(false);

    const two = (dy: number) => [
        { x: x - 40, y: y + dy, id: 0 },
        { x: x + 40, y: y + 60 + dy * 2, id: 1 },
    ];
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: two(0) });
    for (const dy of [10, 20, 40, 70, 100]) {
        await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: two(dy) });
    }
    await expect(strip(page)).toBeHidden();
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    expect(await kept(), 'two fingers').toBe(false);

    const head = await page.getByTestId('mobile-views-trigger').boundingBox();
    if (head === null) throw new Error('head not visible');
    await press({ x: x + 60, y: head.y + head.height / 2 });
    await slide({ x: x + 60, y: head.y + 160 });
    await lift();
    expect(await kept(), "the page's head").toBe(false);
});

test('Doc 07 §8: a finger that only trembles is not a pull: its tap stays a tap', async ({
    page,
}) => {
    const { x, y } = await openList(page);
    // Chromium does not report such small steps, other browsers do: the events are made by hand.
    const kept = await page
        .locator('[data-ticket]')
        .first()
        .evaluate(
            (row, at) => {
                const id = { bubbles: true, isPrimary: true, clientX: at.x, clientY: at.y };
                row.dispatchEvent(new PointerEvent('pointerdown', id));
                const step = (down: number): boolean => {
                    const [clientX, clientY] = [at.x, at.y + down];
                    const touch = new Touch({ identifier: 1, target: row, clientX, clientY });
                    const move = { bubbles: true, cancelable: true, touches: [touch] };
                    const event = new TouchEvent('touchmove', move);
                    row.dispatchEvent(event);
                    return event.defaultPrevented;
                };
                const answers = [step(2), step(3), step(12)];
                row.dispatchEvent(new PointerEvent('pointercancel', id));
                return answers;
            },
            { x, y },
        );
    expect(kept).toEqual([false, false, true]);
});

test('Doc 07 §8: a second pull while the list is being asked for asks nothing more', async ({
    page,
}) => {
    const { x, y, asked } = await openList(page);
    const { press, slide, lift } = await finger(page);
    let answer: () => void = () => undefined;
    const held = new Promise<void>((resolve) => (answer = resolve));
    await page.route('**/inbox/list?*', async (route) => {
        await held;
        await route.continue();
    });

    for (const pull of ['first', 'second']) {
        await press({ x, y });
        await slide({ x, y: y + 130 });
        if (pull === 'second') await expect(strip(page)).toBeHidden();
        await lift();
        await expect(refreshing(page), pull).toBeVisible();
    }
    expect(asked()).toBe(1);
    answer();
    await expect(refreshing(page)).toBeHidden();
    await onlyTheList(page);
});

test('Doc 07 §8: the line is lost during the refresh: the strip goes away, and the next pull asks again', async ({
    page,
}) => {
    const { x, y, asked } = await openList(page);
    const { press, slide, lift } = await finger(page);
    const pullOnce = async (): Promise<void> => {
        await press({ x, y });
        await slide({ x, y: y + 130 });
        await expect(strip(page)).toBeVisible();
        await lift();
    };

    await page.route('**/inbox/list?*', (route) => route.abort('failed'));
    await pullOnce();
    await expect.poll(asked).toBe(1);
    await expect(refreshing(page)).toBeHidden();
    await expect(page.locator('[data-ticket]').first()).toBeVisible();

    await page.unroute('**/inbox/list?*');
    await pullOnce();
    await expect.poll(asked).toBe(2);
    await expect(refreshing(page)).toBeHidden();
});
