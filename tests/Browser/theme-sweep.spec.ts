import { BrowserContext, expect, Page, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { faults, TEST_LANGUAGE, values } from './support/hostile';

/*
 * Doc 16 FR-05, T-08, NFR-05, AC-01: every page under a look nobody planned for (a loud color, a
 * company name of 59 letters) and in a language nobody has (every text a third longer, with accents
 * and a word that runs from right to left). It finds what a person would have to stumble over:
 *
 *   a text that came from no language file    it has no ⟦ ⟧ around it and is no data either
 *   a color that came from no theme           a strong color that no token has
 *   a page that has no room                   it can be pushed sideways, or a text is cut off
 *
 * One look for the whole file; the last step puts the fixture company's own look back.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT = 'agent@fixture.example';
const NAME = 'Lotterie- und Wettgesellschaft Donaudampfschifffahrt Süd-Ost';
const COLOR = '#C4007A';

interface Surface {
    path: string;
    from?: string;
    find?: string;
    guest?: boolean;
    looks?: string;
    optional?: boolean;
}
const PAGES = Object.entries(
    (
        JSON.parse(readFileSync('tests/Browser/support/surfaces.json', 'utf8')) as {
            pages: Record<string, Surface>;
        }
    ).pages,
);

async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}
async function api(page: Page, method: string, path: string, data?: unknown): Promise<unknown> {
    const cookies = await page.context().cookies();
    const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '');
    const r = await page.request.fetch('/admin/settings/branding' + path, {
        method,
        data,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token },
    });
    expect(r.ok(), `${method} ${path} answered ${r.status()} ${await r.text()}`).toBe(true);
    return r.json();
}
interface Branding {
    live: { version: number };
    draft: { theme: { product_name: string }; desk: { revision: number } };
}
async function branding(page: Page): Promise<Branding> {
    await page.goto('/admin/settings/branding');
    return (await inertia(page)).props as Branding;
}
async function inertia(page: Page): Promise<{ component: string; props: unknown }> {
    return page.evaluate(() =>
        JSON.parse(
            document.querySelector('script[data-page]')?.textContent ??
                document.querySelector('[data-page]')?.getAttribute('data-page') ??
                '{}',
        ),
    );
}

test.describe.configure({ mode: 'default' });

let own = { version: 0, name: '' };
let seat: Awaited<ReturnType<BrowserContext['storageState']>>;
test.beforeAll(async ({ browser }) => {
    const page = await browser.newPage({ ignoreHTTPSErrors: true });
    await signIn(page); // once: the limit of the sign-in page holds for tests too
    seat = await page.context().storageState();
    await branding(page);
    await api(page, 'POST', '/draft/take-over');
    await api(page, 'DELETE', '/draft');
    const before = await branding(page);
    own = { version: before.live.version, name: before.draft.theme.product_name };
    if (own.name === NAME) {
        // A run that was killed left its look behind: the one before it is the company's own.
        own = { version: own.version - 1, name: '' };
        return;
    }
    await api(page, 'PUT', '/draft', { changes: { product_name: NAME, 'colors.primary': COLOR } });
    const { revision } = (await branding(page)).draft.desk;
    await api(page, 'POST', '/publish', { revision, typed: NAME });
    await page.close();
});
test.afterAll(async ({ browser }) => {
    const page = await browser.newPage({ ignoreHTTPSErrors: true, storageState: seat });
    // The name that is live now is the one to type (B6-S06).
    await api(page, 'POST', `/versions/${own.version}/publish`, { typed: NAME });
    expect((await branding(page)).draft.theme.product_name).not.toBe(NAME);
    await page.close();
});

// SS-02: the sweep is worth what it catches, so it is shown one of each.
test('a word, a color and a width that do not belong are all three found', async ({ browser }) => {
    const context = await browser.newContext({
        ignoreHTTPSErrors: true,
        storageState: seat,
        extraHTTPHeaders: TEST_LANGUAGE,
    });
    const page = await context.newPage();
    await page.goto('/admin/workflow', { waitUntil: 'networkidle' });
    await page.evaluate(() => {
        const e = document.createElement('div');
        e.textContent = 'Submit';
        e.style.cssText = 'background: #0d6efd; width: 3000px; height: 20px';
        document.querySelector('main, body')!.append(e);
    });
    const { props } = await inertia(page);
    const data = new Set<string>();
    values(props, data);
    const found = await faults(page, data);
    expect(found.join()).toContain('from no language file: "Submit"');
    expect(found.join()).toContain('no token has it: background rgb(13, 110, 253)');
    expect(found.join()).toContain('pushed sideways');
    await context.close();
});

// One test for each area, so a failure lists everything there is to repair in it at once.
const area = (component: string): string =>
    component.startsWith('Admin/')
        ? component.split('/').slice(0, 2).join('/')
        : (component.split('/')[0] ?? '');
for (const name of new Set(PAGES.map(([component]) => area(component)))) {
    test(`${name}: every page holds in the hostile look`, async ({ browser }) => {
        const pages = PAGES.filter(([component]) => area(component) === name);
        test.setTimeout(30_000 * pages.length);
        const context = await browser.newContext({
            ignoreHTTPSErrors: true,
            storageState: name === 'Auth' ? undefined : seat,
        });
        const page = await context.newPage();
        const data = new Set<string>();
        page.on('response', (r) => {
            if (!/json/.test(r.headers()['content-type'] ?? '')) return;
            void r.json().then(
                (json) => values(json, data),
                () => undefined,
            );
        });
        const problems: string[] = [];
        for (const [component, surface] of pages) {
            await test.step(component, async () => {
                let path = surface.path;
                if (surface.from && surface.find) {
                    const answer = await (await page.request.get(surface.from)).text();
                    const id = new RegExp(surface.find).exec(answer)?.[1];
                    if (!id && surface.optional) return;
                    expect(id, `an id for ${component} in ${surface.from}`).toBeTruthy();
                    path = path.replace('{id}', id!);
                }
                data.clear();
                await context.setExtraHTTPHeaders(TEST_LANGUAGE);
                for (const width of [1440, 375]) {
                    await page.setViewportSize({ width, height: 900 });
                    await page.goto(path, { waitUntil: 'networkidle' });
                    const shown = await inertia(page);
                    expect(shown.component).toBe(component);
                    values(shown.props, data);
                    problems.push(
                        ...(await faults(page, data))
                            .filter((p) => !surface.looks || !p.startsWith('no token has it'))
                            .map((p) => `${component} ${width} px: ${p}`),
                    );
                }
                await context.setExtraHTTPHeaders({});
            });
        }
        expect(problems).toEqual([]);
        await context.close();
    });
}
