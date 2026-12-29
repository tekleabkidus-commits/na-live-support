import { BrowserContext, expect } from '@playwright/test';

/**
 * The browser loses its sign-in: every cookie is gone.
 *
 * A signed-in answer renews the sign-in cookies (Doc 02 FR-10, FR-11), so an
 * answer that was already on its way when the cookies were cleared puts them
 * back. The step therefore repeats until they stay away.
 */
export async function forgetSignIn(context: BrowserContext): Promise<void> {
    const signedIn = async (): Promise<boolean> =>
        (await context.cookies()).some((cookie) => cookie.name === 'na_tenant_hint');

    await expect(async () => {
        await context.clearCookies();
        await new Promise((resolve) => setTimeout(resolve, 400));
        expect(await signedIn()).toBe(false);
        await new Promise((resolve) => setTimeout(resolve, 400));
        expect(await signedIn()).toBe(false);
    }).toPass({ timeout: 15_000 });
}
