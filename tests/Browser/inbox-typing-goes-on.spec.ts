import { expect, type Page, type Route, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import { ownChat } from './support/own-chat';
import { artisan } from './support/sms-screens';

/*
 * Doc 07 FR-17, FR-31, §13 — AFTER A PRESS ON A BUTTON OF THE REPLY BOX THE AGENT TYPES ON. The
 * press took the keyboard from the text, and the first letter of the next reply was a shortcut: N
 * turned the box to Note, E closed the ticket, I took it. Every word here begins with such letters.
 */

const RUN = Date.now().toString(36);
const THREAD = 'Fixture Filler 9';

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    ownChat(THREAD, true);
});
test.afterAll(() => ownChat(THREAD, false));
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

const input = (page: Page) => page.getByTestId('composer-input');
const inMode = (page: Page, mode: 'reply' | 'note') =>
    expect(page.getByTestId(`mode-${mode}`)).toHaveAttribute('aria-selected', 'true');

/** Opens the chat with an empty reply box, and writes down whatever acts on the ticket. */
async function openChat(page: Page): Promise<string[]> {
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    const draft = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            /^\/inbox\/thread\/[^/]+\/draft$/.test(new URL(response.url()).pathname),
    );
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await draft;
    await inMode(page, 'reply');
    await expect(input(page)).toHaveValue('');
    const acted: string[] = [];
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;
        if (request.method() === 'POST' && /\/(transition|claim|assign)$/.test(path)) {
            acted.push(path);
        }
    });
    return acted;
}

test('two replies sent with the mouse, and the agent types on at once: every letter is in the reply box, which stays a reply box', async ({
    page,
}) => {
    const acted = await openChat(page);
    // The button is off while the answer is on its way: each answer waits until the agent types.
    const held: (() => void)[] = [];
    await page.route('**/inbox/thread/*/reply', async (route: Route) => {
        const response = await route.fetch();
        await new Promise<void>((resolve) => held.push(resolve));
        await route.fulfill({ response });
    });
    await input(page).click();
    await page.keyboard.type(`Selam ${RUN}`);
    for (const next of [`nine is set ${RUN}`, `next: open a ${RUN}`]) {
        await page.getByTestId('composer-send').click();
        await expect.poll(() => held.length).toBe(1);
        await expect(page.getByTestId('composer-send')).toBeDisabled();
        await page.keyboard.type(next);
        await inMode(page, 'reply');
        held.pop()?.();
        await expect(page.getByTestId('composer-send')).toBeEnabled();
        await expect(input(page)).toHaveValue(new RegExp(`${next}$`));
        await expect(input(page)).toBeFocused();
        await input(page).fill(next);
    }
    await expect(page.getByTestId('note-mode-banner')).toHaveCount(0);
    await expect(page.getByTestId('action-palette')).toHaveCount(0);
    expect(acted).toEqual([]);
    await input(page).fill('');
});

test('the same after the answer has come, after "Reply" and "Note", and after a menu that was closed again', async ({
    page,
}) => {
    const acted = await openChat(page);
    await input(page).fill(`first ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await page.keyboard.type('nesting');
    await expect(input(page)).toHaveValue('nesting');
    await inMode(page, 'reply');
    await input(page).fill('');

    await page.getByTestId('mode-note').click();
    await page.getByTestId('mode-reply').click();
    await page.keyboard.type('noted');
    await expect(input(page)).toHaveValue('noted');
    await inMode(page, 'reply');

    // The button has the keyboard here: the letter goes to the text all the same.
    await page.getByTestId('split-toggle').click();
    await page.getByTestId('split-toggle').click();
    await expect(page.getByTestId('split-toggle')).toBeFocused();
    await page.keyboard.type(' nine e');
    await expect(input(page)).toHaveValue('noted nine e');
    await inMode(page, 'reply');
    expect(acted).toEqual([]);
    await input(page).fill('');
});

test('"Sara just replied": a letter behind the question does nothing, and after the answer the keyboard is in the reply box', async ({
    page,
}) => {
    const acted = await openChat(page);
    await input(page).fill('racing');
    await page.evaluate(() =>
        (
            window as unknown as { __inboxComposer: { colleagueReplied: (n: string) => void } }
        ).__inboxComposer.colleagueReplied('Sara Bekele'),
    );
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('race-dialog')).toBeVisible();
    await page.keyboard.type('ne');
    await inMode(page, 'reply');
    await expect(input(page)).toHaveValue('racing');
    await page.getByTestId('race-cancel').click();
    await expect(input(page)).toBeFocused();
    await page.keyboard.type(' on');
    await expect(input(page)).toHaveValue('racing on');
    expect(acted).toEqual([]);
    await input(page).fill('');
});

test('FR-31: a press anywhere else, Escape, or Tab out of the text, and the letters are shortcuts again', async ({
    page,
}) => {
    await openChat(page);
    await page.getByTestId('split-toggle').click();
    await page.getByTestId('split-toggle').click();
    await page.keyboard.press('Escape');
    await page.keyboard.press('n');
    await inMode(page, 'note');
    await expect(input(page)).toBeFocused();
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('n');
    await inMode(page, 'note');
    await page.getByTestId('mode-reply').click();
    await page.locator('[data-message]').first().click();
    await page.keyboard.press('n');
    await inMode(page, 'note');
    await page.getByTestId('mode-reply').click();
});
