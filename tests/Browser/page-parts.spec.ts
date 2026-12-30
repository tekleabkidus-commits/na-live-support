import { expect, test } from '@playwright/test';
import { artisan } from './support/sms-screens';

/*
 * NFR (Doc 07 §13, BR-01): a page is made of parts that are loaded one after another. Without a STYLESHEET it still
 * works, so it comes up; without one of its scripts it cannot, and then it says so instead of staying empty.
 */

// Each test opens the sign-in page a few times; its limit per minute is not what they are about.
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

/** The parts the sign-in page asks for by itself, after the first script of the application. */
async function laterParts(
    page: import('@playwright/test').Page,
    kind: 'css' | 'js',
): Promise<string[]> {
    const asked: string[] = [];
    page.on('request', (request) => asked.push(new URL(request.url()).pathname));
    await page.goto('/login');
    await expect(page.locator('#login-email')).toBeVisible();
    const html = await (await page.request.get('/login')).text();

    return asked.filter((path) => path.endsWith(`.${kind}`) && !html.includes(path));
}

for (const [name, failures] of [
    ['once: the page comes up, and gets it at the second try', 1],
    ['at all: the page comes up without it, asks once more and not again', Infinity],
] as const) {
    test(`a stylesheet that does not load ${name}`, async ({ page }) => {
        const sheet = (await laterParts(page, 'css'))[0] ?? '';
        expect(sheet, 'the sign-in page has a stylesheet of its own').not.toBe('');
        let asked = 0;
        await page.route(`**${sheet}`, (route) =>
            ++asked <= failures ? route.abort() : route.continue(),
        );
        let arrived = 0;
        page.on('requestfinished', (request) => (arrived += Number(request.url().endsWith(sheet))));
        let loads = 0;
        page.on('load', () => loads++);
        await page.reload();
        await page.locator('#login-email').fill('written@fixture.example');
        await expect.poll(() => asked).toBe(2);
        await expect.poll(() => arrived).toBe(failures === 1 ? 1 : 0);
        await page.waitForTimeout(1_000);
        expect(
            [asked, arrived, loads],
            'requests for the sheet, how many arrived, loads of the page',
        ).toEqual([2, failures === 1 ? 1 : 0, 1]);
        await expect(page.locator('#login-email')).toHaveValue('written@fixture.example');
    });
}

test('a script that does not load: the page says so', async ({ page }) => {
    const scripts = await laterParts(page, 'js');
    for (const script of scripts) await page.route(`**${script}`, (route) => route.abort());
    await page.reload();
    await expect(page.locator('#app')).toHaveText(
        'Something went wrong. Refresh the page and try again.',
    );
});
