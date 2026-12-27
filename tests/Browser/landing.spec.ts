import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

/*
 * The front door `/` (owner ruling 2026-12-27). It replaced the Session 0
 * placeholder page this file used to test: a guest gets the login card, a
 * signed-in person their first page, and nobody the old page.
 */

const PASSWORD = 'browser-fixture-password';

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

async function expectAxeClean(page: Page): Promise<void> {
    const results = await new AxeBuilder({ page })
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'])
        .analyze();
    expect(results.violations, JSON.stringify(results.violations, null, 2)).toEqual([]);
}

test('a guest at the front door gets the login card, rendered via Inertia and axe-clean', async ({
    page,
}) => {
    await page.goto('/');
    expect(new URL(page.url()).pathname).toBe('/login');
    await expect(page.getByTestId('auth-card')).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Session 0');
    await expectAxeClean(page);
});

test.describe('signing in', () => {
    test.beforeAll(() => {
        artisan('db:seed', '--class=Database\\Seeders\\LandingBrowserSeeder', '--force');
    });
    test.beforeEach(() => {
        artisan('auth:session-inspect', 'clear-throttle');
    });

    for (const [who, email, landing, sign] of [
        ['may open the inbox', 'landing-inbox@fixture.example', '/inbox', 'inbox-workspace'],
        ['may only manage staff', 'landing-staff@fixture.example', '/admin/staff', 'staff-add'],
        ['may open nothing', 'landing-nothing@fixture.example', '/security', 'devices-table'],
    ] as const) {
        test(`a person who ${who} lands on ${landing}, again from the front door and from the login card`, async ({
            page,
        }) => {
            await page.goto('/login');
            await page.locator('#login-email').fill(email);
            await page.locator('#login-password').fill(PASSWORD);
            await page.getByTestId('login-submit').click();
            await page.waitForURL((url) => !['/login', '/'].includes(url.pathname));

            for (const again of [null, '/', '/login']) {
                if (again !== null) await page.goto(again);
                expect(new URL(page.url()).pathname).toBe(landing);
                await expect(page.getByTestId(sign)).toBeVisible();
                await expect(page.locator('body')).not.toContainText('Session 0');
            }
        });
    }
});
