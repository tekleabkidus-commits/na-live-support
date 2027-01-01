import { expect, type Page } from '@playwright/test';

/**
 * The page cannot be pushed sideways. Asked until it is so, not once: right after a change of the
 * width the first look can still see the page as it was laid out for the old one.
 */
export async function noSidewaysScroll(page: Page, context: string): Promise<void> {
    await expect
        .poll(
            () =>
                page.evaluate(
                    () =>
                        document.documentElement.scrollWidth - document.documentElement.clientWidth,
                ),
            { message: context },
        )
        .toBeLessThanOrEqual(0);
}
