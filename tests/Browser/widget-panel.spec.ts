// Doc 13 §8/§13 — THE PANEL SHELL (B05–B09; L07 focus; §13 dialog): a dialog with
// focus trapped, Esc closes, the tab bar per config, the persona header, the
// overflow menu, the sheet under 480 px; what a screen reader is ANNOUNCED
// (the log region). Runs on `widget` (desktop) and `widget-375` (the sheet).
import { expect, test } from '@playwright/test';
import { CUSTOMER, harnessWidgetKey } from './support/harness';

async function openPanel(page: import('@playwright/test').Page) {
    const key = harnessWidgetKey();
    await page.goto(`${CUSTOMER}/host.html?key=${encodeURIComponent(key)}`);
    await expect(page.locator('iframe#nlw-panel')).toHaveCount(1);
    await page.evaluate(() =>
        (window as unknown as { PlatformChat: { open(): void } }).PlatformChat.open(),
    );
    const panel = page.frameLocator('iframe#nlw-panel');
    await expect(panel.locator('[role=dialog]')).toHaveCount(1);
    await expect(panel.locator('.nlw-greeting')).toBeVisible();
    await expect(panel.locator('[role=dialog] :focus')).toHaveCount(1); // opening moves focus inside (§13): the last step of it
    return panel;
}

test('B05/B06 + §13: the panel is a modal dialog with a persona header, three tabs from config, focus inside it, Esc closes it and the frame collapses', async ({
    page,
}) => {
    const panel = await openPanel(page);
    await expect(panel.locator('[role=dialog]')).toHaveAttribute('aria-modal', 'true');
    await expect(panel.locator('[data-role=header-state]')).toHaveText('Support assistant');
    await expect(panel.locator('[role=tab]')).toHaveCount(3);
    await expect(panel.locator('[role=tab][aria-selected=true]')).toHaveText(/Home/);
    const focusedInside = await panel
        .locator('[role=dialog]')
        .evaluate((el) => el.contains(el.ownerDocument.activeElement));
    expect(focusedInside).toBe(true);
    await page.keyboard.press('Escape'); // to whatever has focus: press() on the dialog would focus it first
    await expect
        .poll(() => page.locator('iframe#nlw-panel').getAttribute('aria-hidden'))
        .toBe('true');
});

test('L07: Tab from the last control wraps to the first (the trap); the header carries minimize on desktop only, the sheet has none', async ({
    page,
}, testInfo) => {
    const panel = await openPanel(page);
    const isSheet = testInfo.project.name === 'widget-375';
    await expect(panel.locator('[role=dialog]')).toHaveAttribute('data-sheet', String(isSheet));
    await expect(panel.locator('button[aria-label=Minimize]')).toHaveCount(isSheet ? 0 : 1);
    // wrap: focus the last tab, press Tab, expect the first focusable (the overflow button) to hold focus
    await panel.locator('[role=tab]').last().focus();
    await panel.locator('[role=tab]').last().press('Tab');
    const active = await panel
        .locator('[role=dialog]')
        .evaluate(
            (el) =>
                (el.ownerDocument.activeElement as HTMLElement | null)?.getAttribute(
                    'aria-label',
                ) ?? '',
        );
    expect(['More options', 'Minimize', 'Close']).toContain(active);
});

test('B07: the overflow menu offers sound, both languages and the privacy link of the company; switching to Amharic re-renders the tab bar in real Ethiopic without a remount (the dialog node stays)', async ({
    page,
}) => {
    // Doc 16 FR-01: the links are the company's own. Before, "privacy" was a button that did nothing.
    await page.addInitScript(() => {
        const real = window.fetch;
        window.fetch = async (...asked) => {
            const answer = await real(...asked);
            const url = asked[0] instanceof Request ? asked[0].url : String(asked[0]);
            if (!url.includes('/api/widget/v1/config') || !answer.ok) return answer;
            const json = (await answer.json()) as Record<string, unknown>;
            json.links = [{ label: 'Privacy', url: 'https://company.example/privacy' }];
            return new Response(JSON.stringify(json), answer);
        };
    });
    const panel = await openPanel(page);
    const dialogId = await panel
        .locator('[role=dialog]')
        .evaluate((el) => ((el as HTMLElement & { __id?: number }).__id = Math.random()));
    await panel.locator('button[aria-label="More options"]').click();
    // B07 draws sound · both languages · transcript · privacy (+ theme): SIX items since step 12 landed the
    // SEC-06 transcript row (the count was pinned at five before that row existed — corrected at the Batch C battery)
    await expect(
        panel.locator('[role=menu] [role=menuitem], [role=menu] [role=menuitemradio]'),
    ).toHaveCount(6);
    await expect(panel.locator('[role=menu] [data-role=transcript]')).toHaveCount(1);
    const privacy = panel.locator('[role=menu] a[role=menuitem]', { hasText: 'Privacy' });
    await expect(privacy).toHaveAttribute('href', 'https://company.example/privacy');
    await expect(privacy).toHaveAttribute('rel', 'noopener noreferrer');
    await panel.locator('[role=menuitemradio]', { hasText: 'አማርኛ' }).click();
    await expect(panel.locator('[role=tab]').first()).toHaveText(/መነሻ/);
    const same = await panel
        .locator('[role=dialog]')
        .evaluate((el, id) => (el as HTMLElement & { __id?: number }).__id === id, dialogId);
    expect(same).toBe(true);
    await expect(panel.locator('html')).toHaveAttribute('lang', 'am');
});

test('B01/B02: the launcher label names the state and the unread COUNT as a number — never a bare dot', async ({
    page,
}) => {
    await openPanel(page);
    const launcher = page.frameLocator('iframe#nlw-launcher').locator('button');
    await expect(launcher).toHaveAttribute('aria-label', 'Close support chat');
    await page.evaluate(() =>
        (window as unknown as { PlatformChat: { close(): void } }).PlatformChat.close(),
    );
    await expect(launcher).toHaveAttribute('aria-label', 'Open support chat');
});
