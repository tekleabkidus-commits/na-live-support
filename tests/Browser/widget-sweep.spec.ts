import { expect, test } from '@playwright/test';
import { faults, TEST_LANGUAGE, values } from './support/hostile';
import { openWidget } from './support/panel';

/*
 * Doc 16 FR-05, T-08: the chat on a website in the made-up language, on both of its tabs. Its colors
 * are the widget's own theme and have their own tests (widget-theme.spec.ts); here it is about words
 * and room.
 */
test('the chat on a website shows no text that is in no language file, and has room for long ones', async ({
    page,
}) => {
    const data = new Set<string>();
    page.on('response', (r) => {
        if (!/json/.test(r.headers()['content-type'] ?? '')) return;
        void r.json().then(
            (json) => values(json, data),
            () => undefined,
        );
    });
    // Put in on the way out: as a header of the page itself the browser would ask the server first
    // whether the website may send it, and it may not.
    await page
        .context()
        .route(/\/api\/widget\/v1\//, (route) =>
            route.continue({ headers: { ...route.request().headers(), ...TEST_LANGUAGE } }),
        );
    const { panel } = await openWidget(page);
    const frame = page.frames().find((f) => /\/w\/panel\//.test(f.url()));
    expect(frame, 'the panel has its own frame').toBeTruthy();
    await expect(panel.locator('body')).toContainText('⟦');

    const problems: string[] = [];
    const look = async (where: string): Promise<void> => {
        problems.push(
            ...(await faults(frame!, data))
                .filter((p) => !p.startsWith('no token has it'))
                .map((p) => `${where}: ${p}`),
        );
    };
    await look('opened');
    const tabs = await panel.locator('[role=tab]').all();
    expect(tabs.length).toBeGreaterThan(1);
    for (const tab of tabs) {
        await tab.click();
        await page.waitForTimeout(300);
        await look((await tab.textContent()) ?? 'tab');
    }
    expect(problems).toEqual([]);
});
