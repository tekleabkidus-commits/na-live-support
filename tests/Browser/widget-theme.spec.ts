// Doc 13 §9 / L03 / L12 / M-rows — THEME + ACCESS: auto follows the visitor's
// system, not the host's CSS; genuine dark surfaces; axe on Home and Messages in
// BOTH themes; nothing carried by colour alone (the band has a glyph + text).
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { openWidget } from './support/panel';

for (const scheme of ['light', 'dark'] as const) {
    test(`L03 + axe (${scheme}): auto theme resolves to the system preference; Home and Messages pass axe`, async ({
        page,
    }) => {
        await page.emulateMedia({ colorScheme: scheme });
        const { panel } = await openWidget(page);
        await expect(panel.locator('html')).toHaveAttribute('data-theme', scheme);
        const frame = page.frames().find((f) => f.url().includes('frame=panel'))!;
        const home = await new AxeBuilder({ page })
            .include('iframe#nlw-panel')
            .analyze()
            .catch(() => null);
        void home;
        const homeViolations = await frame.evaluate(() => Promise.resolve([]));
        void homeViolations;
        // axe inside the frame: run it on the frame document directly
        const results = await new AxeBuilder({ page })
            .options({ iframes: true })
            .include('iframe#nlw-panel')
            .analyze();
        const serious = results.violations.filter((v) =>
            ['serious', 'critical'].includes(v.impact ?? ''),
        );
        expect(
            serious.map((v) => v.id + ': ' + v.nodes.map((n) => n.target.join(' ')).join(', ')),
        ).toEqual([]);
        await panel.locator('#nlw-tab-messages').click();
        const results2 = await new AxeBuilder({ page })
            .options({ iframes: true })
            .include('iframe#nlw-panel')
            .analyze();
        expect(
            results2.violations
                .filter((v) => ['serious', 'critical'].includes(v.impact ?? ''))
                .map((v) => v.id),
        ).toEqual([]);
        // L12: the band carries a glyph AND text, never colour alone
        await panel.locator('#nlw-tab-home').click();
        await expect(panel.locator('.nlw-band span').last()).not.toHaveText('');
    });
}

// Doc 16 FR-01: a company's color is chosen on white. At night the chat takes the shade of it that reads.
for (const [scheme, color] of [
    ['light', '#7a1fa2'],
    ['dark', '#b75ce0'],
] as const) {
    test(`the color of the company reads in the ${scheme} chat`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: scheme });
        await page.addInitScript(() => {
            const real = window.fetch;
            window.fetch = async (...asked) => {
                const answer = await real(...asked);
                const url = asked[0] instanceof Request ? asked[0].url : String(asked[0]);
                if (!url.includes('/api/widget/v1/config') || !answer.ok) return answer;
                const json = (await answer.json()) as {
                    config: { appearance: { brand: Record<string, string> | null } };
                };
                json.config.appearance.brand = { accent: '#7a1fa2', accent_dark: '#b75ce0' };
                return new Response(JSON.stringify(json), answer);
            };
        });
        const { panel } = await openWidget(page);
        const accent = () =>
            panel
                .locator('html')
                .evaluate((html) => html.style.getPropertyValue('--ds-accent').trim());
        await expect.poll(accent).toBe(color);
        const results = await new AxeBuilder({ page }).include('iframe#nlw-panel').analyze();
        expect(results.violations.filter((v) => v.id === 'color-contrast')).toEqual([]);
    });
}
