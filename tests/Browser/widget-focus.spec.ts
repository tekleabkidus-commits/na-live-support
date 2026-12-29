// Doc 13 §13: the open panel is a dialog with a focus trap and Esc-close, also when the part that holds focus is
// replaced or disabled. EC-05 / N-17: the panel takes the keyboard only when the visitor opens it, never from a
// field of the host page. Keys go through page.keyboard: they reach whatever really has the keyboard.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type FrameLocator, type Page } from '@playwright/test';
import { CUSTOMER, harnessWidgetKey } from './support/harness';
import { harness, openWidget, sendFromPanel } from './support/panel';

const panelFrame = (page: Page) => page.frames().find((f) => f.url().includes('frame=panel'))!;
const hasKeyboard = (page: Page) => panelFrame(page).evaluate(() => document.hasFocus());
const focusInside = (page: Page) =>
    panelFrame(page).evaluate(
        () => document.hasFocus() && !!document.activeElement?.closest('[role=dialog]'),
    );
const panelMounted = (page: Page) =>
    expect(page.frameLocator('iframe#nlw-panel').locator('[role=dialog]')).toHaveCount(1);
const settingsKnown = (page: Page) =>
    panelFrame(page).evaluate(
        () =>
            (
                window as unknown as { __nlwPanel: { hoursOpen(): boolean | null } }
            ).__nlwPanel.hoursOpen() !== null,
    );
const hostPage = (file: string) =>
    `${CUSTOMER}/${file}?key=${encodeURIComponent(harnessWidgetKey())}`;
const openByHost = (page: Page) =>
    page.evaluate(() =>
        (window as unknown as { PlatformChat: { open(): void } }).PlatformChat.open(),
    );

/** Home's stand-in button (drawn until the settings are known) and the moment the settings replace it. */
async function holdSettings(page: Page) {
    harness('config', '--value=off'); // publishes shortcuts: they are what replaces the button
    let release: () => void = () => {};
    const gate = new Promise<void>((resolve) => (release = resolve));
    let asked = 0;
    await page.route('**/api/widget/v1/config*', async (route) => {
        asked++;
        await gate;
        await route.continue();
    });
    return async (panel: FrameLocator) => {
        await expect.poll(() => asked).toBeGreaterThan(0);
        const button = panel.locator('.nlw-home .nlw-list button').first();
        await expect(button).toBeVisible();
        const node = (await button.elementHandle())!;
        return {
            button,
            arrive: async () => {
                release();
                await expect.poll(() => node.evaluate((el) => el.isConnected)).toBe(false);
            },
        };
    };
}

/** The keyboard is in the page's field, and the keys land there — also after the panel's own effects have run. */
async function expectFieldKeepsKeyboard(page: Page): Promise<void> {
    await page.waitForTimeout(500); // the effects run within a frame or 35 ms
    await expect(page.locator('#host-input')).toBeFocused();
    expect(await hasKeyboard(page)).toBe(false);
    await page.keyboard.type('typed');
    await expect(page.locator('#host-input')).toHaveValue(/typed/);
}

test('§13: the settings replace the focused button — focus stays in the dialog, Tab and Shift+Tab cycle inside, axe is clean', async ({
    page,
}) => {
    const settings = await holdSettings(page);
    const { panel } = await openWidget(page);
    const { button, arrive } = await settings(panel);
    await button.focus();
    await arrive();
    expect(await focusInside(page), 'after the settings arrived').toBe(true);

    const axe = await new AxeBuilder({ page })
        .include(['iframe#nlw-panel', '[role=dialog]'])
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
    expect(axe.passes.length).toBeGreaterThan(0); // it really looked at the panel
    expect(axe.violations).toEqual([]);

    await page.keyboard.press('Shift+Tab');
    await expect(panel.locator('[role=dialog] button').last()).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(panel.locator('[role=dialog] button').first()).toBeFocused();
});

test('§13: Esc closes the panel after the settings replaced the focused button, and after a menu closed', async ({
    page,
}) => {
    const settings = await holdSettings(page);
    const { panel } = await openWidget(page);
    const frame = page.locator('iframe#nlw-panel');
    const { button, arrive } = await settings(panel);
    await button.focus();
    await arrive();
    await page.keyboard.press('Escape');
    await expect(frame).toHaveAttribute('aria-hidden', 'true');

    await openByHost(page);
    await expect(frame).toHaveAttribute('aria-hidden', 'false');
    await panel.locator('button[aria-label="More options"]').focus();
    await page.keyboard.press('Enter');
    await panel.locator('[role=menuitem]').first().focus();
    await page.keyboard.press('Enter');
    await expect(panel.locator('[role=menu]')).toHaveCount(0);
    expect(await focusInside(page), 'after the menu closed').toBe(true);
    await page.keyboard.press('Escape');
    await expect(frame).toHaveAttribute('aria-hidden', 'true');
});

test('§13: opened with the launcher, the panel has the keyboard: focus is inside it and Esc closes it', async ({
    page,
}) => {
    await page.goto(hostPage('host.html'));
    await panelMounted(page);
    const launcher = page.frameLocator('iframe#nlw-launcher').locator('button').first();
    await launcher.focus();
    await page.keyboard.press('Enter');
    const frame = page.locator('iframe#nlw-panel');
    await expect(frame).toHaveAttribute('aria-hidden', 'false');
    await expect.poll(() => focusInside(page)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(frame).toHaveAttribute('aria-hidden', 'true');
});

test('§13: a message sent with Enter or with the button, and a staff reply, do not move focus out of the text field or the dialog', async ({
    page,
}) => {
    const { panel } = await openWidget(page);
    await sendFromPanel(panel, 'focus stays'); // sent with Enter
    const log = panel.locator('[role=log][aria-live=polite]');
    await expect(log).toContainText('focus stays'); // announced: the moment focus used to move
    const field = panel.locator('textarea');
    await expect(field).toBeFocused();

    harness('handoff');
    harness('agent-join');
    harness('staff-reply', '--text=[FIXTURE] reply while the visitor types');
    await expect(log).toContainText('reply while the visitor types', { timeout: 20000 });
    await expect(field).toBeFocused();

    const sendWithButton = async (text: string) => {
        await field.focus();
        await page.keyboard.type(`[FIXTURE] ${text}`);
        await panel.locator('.nlw-send').focus();
        await page.keyboard.press('Enter');
        await expect(panel.locator('.nlw-send')).toBeDisabled(); // the button that had focus
        await expect(log).toContainText(text);
        await expect(panel.locator(':focus')).toHaveCount(0); // the browser dropped it
    };
    await sendWithButton('first with the button');
    await page.keyboard.press('Shift+Tab');
    await expect(field, 'the control before the disabled button').toBeFocused();
    await sendWithButton('second with the button');
    await page.keyboard.press('Escape');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    harness('resolve');
});

for (const file of ['host.html', 'hostile.html'])
    test(`EC-05/N-17: on ${file}, a page field keeps the keyboard when the settings arrive`, async ({
        page,
    }) => {
        const settings = await holdSettings(page);
        await page.goto(hostPage(file));
        await panelMounted(page);
        await openByHost(page);
        await expect.poll(() => focusInside(page)).toBe(true); // opening has moved focus
        const { button, arrive } = await settings(page.frameLocator('iframe#nlw-panel'));
        await button.focus();
        await expect(button).toBeFocused();
        await page.locator('#host-input').focus(); // the visitor goes on typing on the page
        await arrive();
        await expectFieldKeepsKeyboard(page);
    });

test('EC-05/N-17: a page field keeps the keyboard when the host page opens the panel', async ({
    page,
}) => {
    await page.goto(hostPage('host.html'));
    await panelMounted(page);
    await page.locator('#host-input').focus();
    await openByHost(page);
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'false');
    await expectFieldKeepsKeyboard(page);
});

test('§13: a closed panel takes no keys — nothing typed after Esc is written or sent', async ({
    page,
}) => {
    const { panel } = await openWidget(page);
    await panel.locator('#nlw-tab-messages').click();
    await panel.locator('textarea').focus();
    await page.keyboard.press('Escape');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    expect(await panelFrame(page).evaluate(() => document.activeElement?.tagName)).toBe('BODY');
    await page.keyboard.type('closed'); // no space: on the launcher it would open the panel again
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    await expect(panel.locator('textarea')).toHaveValue('');
});

test('§13: a closed panel takes no keys also when the page hides the launcher, so focus cannot go there', async ({
    page,
}) => {
    const { panel } = await openWidget(page);
    await page.evaluate(() =>
        document.getElementById('nlw-launcher')!.style.setProperty('display', 'none', 'important'),
    );
    await expect(page.locator('iframe#nlw-launcher')).toBeHidden();
    await panel.locator('#nlw-tab-messages').click();
    await panel.locator('textarea').focus();
    await page.keyboard.press('Escape');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    await page.keyboard.type('closed');
    await expect(panel.locator('textarea')).toHaveValue('');
});

test('§13: closing with Esc or the close button returns focus to the launcher, and Enter opens the panel again', async ({
    page,
}) => {
    await page.goto(hostPage('host.html'));
    await panelMounted(page);
    const launcher = page.frameLocator('iframe#nlw-launcher').locator('button').first();
    const frame = page.locator('iframe#nlw-panel');
    await launcher.focus();
    for (const close of ['Escape', 'button', 'Escape']) {
        await page.keyboard.press('Enter');
        await expect.poll(() => focusInside(page)).toBe(true);
        if (close === 'button')
            await page.frameLocator('iframe#nlw-panel').locator('button[aria-label=Close]').focus();
        await page.keyboard.press(close === 'button' ? 'Enter' : 'Escape');
        await expect(frame).toHaveAttribute('aria-hidden', 'true');
        await expect(launcher, `closed with ${close}`).toBeFocused();
        expect(await hasKeyboard(page)).toBe(false);
    }
});

test('§13: closed with the launcher itself, the launcher keeps focus and its language', async ({
    page,
}) => {
    await page.goto(hostPage('host.html'));
    await panelMounted(page);
    const launcher = page.frameLocator('iframe#nlw-launcher');
    await openByHost(page);
    await expect.poll(() => settingsKnown(page)).toBe(true);
    await page.evaluate(() =>
        (
            window as unknown as { PlatformChat: { setLanguage(code: string): void } }
        ).PlatformChat.setLanguage('am'),
    );
    await expect(launcher.locator('html')).toHaveAttribute('lang', 'am');
    await expect(launcher.locator('button').first()).toHaveAttribute('data-open', 'true');
    await launcher.locator('button').first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    await page.waitForTimeout(500); // the frames' messages have run
    await expect(launcher.locator('button').first()).toBeFocused();
    await expect(launcher.locator('html')).toHaveAttribute('lang', 'am');
});

test('§13: opened with a button of the page, Esc returns focus to the launcher', async ({
    page,
}) => {
    await page.goto(hostPage('host.html'));
    await panelMounted(page);
    await page.evaluate(() => {
        const button = document.createElement('button');
        button.id = 'page-chat';
        button.textContent = 'Chat';
        button.onclick = () =>
            (window as unknown as { PlatformChat: { open(): void } }).PlatformChat.open();
        document.body.append(button);
    });
    await page.locator('#page-chat').focus();
    await page.keyboard.press('Enter');
    await expect.poll(() => focusInside(page)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    await expect(page.frameLocator('iframe#nlw-launcher').locator('button').first()).toBeFocused();
});

test('EC-05/N-17: a page that moves focus to its own field on `close` keeps the keyboard', async ({
    page,
}) => {
    await openWidget(page);
    await page.evaluate(() =>
        (
            window as unknown as { PlatformChat: { on(name: string, cb: () => void): void } }
        ).PlatformChat.on('close', () => document.getElementById('host-input')!.focus()),
    );
    await expect.poll(() => focusInside(page)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    expect(await panelFrame(page).evaluate(() => document.activeElement?.tagName)).toBe('BODY');
    await expectFieldKeepsKeyboard(page);
});

test('EC-05/N-17: a page field keeps the keyboard when the host page closes the panel', async ({
    page,
}) => {
    await openWidget(page);
    await page.locator('#host-input').focus();
    await page.evaluate(() =>
        (window as unknown as { PlatformChat: { close(): void } }).PlatformChat.close(),
    );
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('aria-hidden', 'true');
    await expectFieldKeepsKeyboard(page);
});

test('EC-05/N-17: a page field keeps the keyboard while the closed panel loads', async ({
    page,
}) => {
    let release: () => void = () => {};
    const gate = new Promise<void>((resolve) => (release = resolve));
    await page.route(/\/w\/panel\.[^/]+\.js$/, async (route) => {
        await gate;
        await route.continue();
    });
    await page.goto(hostPage('host.html'), { waitUntil: 'commit' });
    await page.locator('#host-input').focus();
    await expect(page.locator('iframe#nlw-panel')).toHaveCount(1);
    release();
    await panelMounted(page);
    await expectFieldKeepsKeyboard(page);
});

test('EC-05/N-17: a page field keeps the keyboard when a staff reply arrives', async ({ page }) => {
    const { panel } = await openWidget(page);
    await sendFromPanel(panel, 'typing on the page');
    harness('handoff');
    harness('agent-join');
    await page.locator('#host-input').focus();
    harness('staff-reply', '--text=[FIXTURE] reply while typing on the page');
    await expect(panel.locator('[role=log][aria-live=polite]')).toContainText(
        'reply while typing on the page',
        { timeout: 20000 },
    );
    await expectFieldKeepsKeyboard(page);
    harness('resolve');
});
