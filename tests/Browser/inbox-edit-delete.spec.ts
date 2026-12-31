import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { expect, type Locator, type Page, type Route, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * B12-S02, Doc 04 FR-21, FR-22, FR-23, BR-03 (ADR 0084) — A SENT REPLY IS CHANGED OR TAKEN BACK.
 *
 * The seeded reply was never at a real Telegram, so the two doors are given their answers here; what they
 * decide, and what Telegram is asked, is proven in tests/Feature/Inbox/SentMessageTest.php.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const MINE = 'Thank you for the receipt. I have escalated this to our payments team.';
const DOOR = /\/inbox\/thread\/[0-9a-f-]{36}\/messages\/[0-9a-f-]{36}$/;

function artisan(...args: string[]): void {
    execFileSync(
        'docker',
        [
            'compose',
            '-f',
            'docker/compose.yaml',
            '-f',
            'docker/compose.dev.yaml',
            'exec',
            '-T',
            'app',
            'php',
            'artisan',
            ...args,
        ],
        { stdio: 'pipe' },
    );
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});
test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function openThread(page: Page, width = 1440): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page
        .locator('[data-ticket]', { hasText: 'Yonas Tesfaye' })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.locator('[data-message]').first()).toBeVisible();
}
const bubble = (page: Page, text: string): Locator =>
    page.locator('[data-message]', { hasText: text });
async function openMenu(page: Page, text: string): Promise<void> {
    await bubble(page, text).locator('[data-role="message-actions"]').click();
    await expect(page.getByTestId('message-menu')).toBeVisible();
}
const done = (route: Route): Promise<void> =>
    route.fulfill({
        json: { message_id: new URL(route.request().url()).pathname.split('/').pop() },
    });

test('FR-22: the writer edits a sent reply in a window of its own; a refusal is said in words and the new text stays', async ({
    page,
}) => {
    const asked: { method: string; body: string }[] = [];
    let sends = 0;
    await page.route('**/inbox/thread/*/reply', async (route) => {
        sends += 1;
        await route.abort();
    });
    await page.route(DOOR, async (route) => {
        const { body } = route.request().postDataJSON();
        asked.push({ method: route.request().method(), body });
        if (asked.length > 1) await done(route);
        else
            await route.fulfill({
                status: 503,
                json: { code: 'revision_refused', refusal_code: 'no_answer' },
            });
    });
    await openThread(page);
    await page.getByTestId('composer-input').fill('A reply that I am still writing');

    await openMenu(page, MINE);
    await page.getByTestId('message-edit').click();
    const dialog = page.getByTestId('revise-dialog');
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('revise-text')).toBeFocused();
    await expect(page.getByTestId('revise-text')).toHaveValue(MINE);
    await expect(page.getByTestId('revise-left')).toContainText('left to change it');
    await expect(page.getByTestId('revise-go')).toBeDisabled(); // nothing is changed yet

    await page.getByTestId('revise-text').fill('We pay you 2,500 birr today.');
    await page.getByTestId('revise-go').click();
    await expect(page.getByTestId('revise-refused')).toContainText('Try again');
    await expect(page.getByTestId('revise-text')).toHaveValue('We pay you 2,500 birr today.');

    // ⌘↵ saves the edit here. It never sends what stands in the reply box behind the window.
    await page.getByTestId('revise-text').press('Control+Enter');
    await expect(dialog).toHaveCount(0);
    expect(asked).toEqual([
        { method: 'PATCH', body: 'We pay you 2,500 birr today.' },
        { method: 'PATCH', body: 'We pay you 2,500 birr today.' },
    ]);
    expect(sends).toBe(0);
    await expect(page.getByTestId('composer-input')).toHaveValue('A reply that I am still writing');
});

test('FR-22: "Delete for everyone" asks first, on the answer that changes nothing; Escape leaves the reply as it is', async ({
    page,
}) => {
    const asked: string[] = [];
    await page.route(DOOR, async (route) => {
        asked.push(route.request().method());
        await done(route);
    });
    await openThread(page);

    await openMenu(page, MINE);
    await page.getByTestId('message-delete').click();
    await expect(page.getByTestId('revise-dialog')).toContainText('disappears for the customer');
    await expect(page.getByTestId('revise-cancel')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('revise-dialog')).toHaveCount(0);
    expect(asked).toEqual([]);
    await expect(bubble(page, MINE).locator('[data-role="message-actions"]')).toBeFocused();

    await openMenu(page, MINE);
    await page.getByTestId('message-delete').click();
    await page.getByTestId('revise-go').click();
    await expect(page.getByTestId('revise-dialog')).toHaveCount(0);
    expect(asked).toEqual(['DELETE']);
});

test('FR-23, B12-S02: the AI has no menu at all; a reply that did not go out has only "Copy text"; a letter in the menu is no shortcut', async ({
    page,
}) => {
    await openThread(page);
    const ai = page.locator('[data-message]', { has: page.locator('[data-role="ai-marker"]') });
    await expect(ai.first()).toBeVisible();
    await expect(ai.locator('[data-role="message-actions"]')).toHaveCount(0);

    await openMenu(page, 'This one failed to send.');
    await expect(page.getByTestId('message-copy')).toBeFocused();
    await expect(page.getByTestId('message-edit')).toHaveCount(0);
    await expect(page.getByTestId('message-delete')).toHaveCount(0);

    await page.keyboard.press('n'); // would switch the reply box to a note
    await expect(page.getByTestId('note-mode-banner')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('message-menu')).toHaveCount(0);
});

test('BR-03, B12-S02: the mark counts the versions and opens them: the current one, then the original', async ({
    page,
}) => {
    await openThread(page);
    const mark = page.locator('[data-role="edited-marker"]').first();
    await expect(mark).toContainText('2 versions');
    await mark.click();
    await expect(page.locator('[data-role="revision-current"]')).toContainText('Current');
    await expect(page.locator('[data-role="revision"]')).toHaveCount(1);
    await expect(page.locator('[data-role="revision"]')).toContainText('Original');
    await expect(page.locator('[data-role="revision"]')).toContainText('I sent 2,500 birr');
});

test('§13: on a phone the menu is a sheet with 44 px rows; the window and the menu have nothing for axe', async ({
    page,
}) => {
    await openThread(page, 375);
    await openMenu(page, MINE);
    for (const row of ['message-edit', 'message-copy', 'message-delete']) {
        expect((await page.getByTestId(row).boundingBox())?.height).toBeGreaterThanOrEqual(44);
    }
    const look = async (part: string): Promise<void> => {
        const axe = await new AxeBuilder({ page })
            .include(`[data-testid="${part}"]`)
            .withTags(['wcag2a', 'wcag2aa'])
            .analyze();
        expect(axe.violations).toEqual([]);
    };
    await look('message-menu');
    await page.getByTestId('message-edit').click();
    await look('revise-dialog');
});
