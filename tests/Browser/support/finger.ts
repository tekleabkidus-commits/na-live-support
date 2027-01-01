import { type Page } from '@playwright/test';

type Point = { x: number; y: number };

/**
 * A real finger (touch events). A mouse is not the same: the browser takes a finger that goes up
 * or down for scrolling, unless the page keeps the movement for itself.
 */
export async function finger(page: Page): Promise<{
    press: (at: Point) => Promise<void>;
    slide: (to: Point, steps?: number) => Promise<void>;
    lift: () => Promise<void>;
    breakOff: () => Promise<void>;
}> {
    const cdp = await page.context().newCDPSession(page);
    let at: Point = { x: 0, y: 0 };
    return {
        press: async (point) => {
            at = point;
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [at] });
        },
        slide: async (to, steps = 10) => {
            const from = at;
            for (let step = 1; step <= steps; step++) {
                at = {
                    x: from.x + ((to.x - from.x) * step) / steps,
                    y: from.y + ((to.y - from.y) * step) / steps,
                };
                await cdp.send('Input.dispatchTouchEvent', {
                    type: 'touchMove',
                    touchPoints: [at],
                });
                await page.waitForTimeout(16); // one frame, as a screen reports a finger
            }
        },
        lift: async () => {
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
        },
        // The phone ends the touch itself (a call, a system gesture).
        breakOff: async () => {
            await cdp.send('Input.dispatchTouchEvent', { type: 'touchCancel', touchPoints: [] });
        },
    };
}
