import type { Browser, BrowserContext } from '@playwright/test';

type Seat = Awaited<ReturnType<BrowserContext['storageState']>>;

/** Signs in once for a whole file: the limit of the sign-in page holds for tests too. */
export async function seatOf(browser: Browser, email: string): Promise<Seat> {
    const page = await browser.newPage({ ignoreHTTPSErrors: true });
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    const seat = await page.context().storageState();
    await page.close();
    return seat;
}
