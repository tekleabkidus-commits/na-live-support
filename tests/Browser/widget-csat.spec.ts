// Doc 13 §8 / Doc 12 FR-25 / BR-04 / D16–D17 — CSAT inline, then the thread
// simply carries on: the resolve arms the survey (Doc 12's consumer), the star
// row renders as a radiogroup, a star posts the score, the composer still works.
import { expect, test } from '@playwright/test';
import { harness, openWidget, sendFromPanel } from './support/panel';

test('D16/D17: the star row arrives after resolve; a star scores; the visitor keeps typing in the same thread — no reset, no wall', async ({
    page,
}) => {
    let csat = 0;
    page.on('response', (r) => {
        if (r.url().includes('/api/widget/v1/csat') && r.status() < 300) csat++;
    });
    const { panel } = await openWidget(page);
    await sendFromPanel(panel, 'csat: thanks, it arrived');
    harness('handoff');
    harness('agent-join');
    harness('staff-reply', '--text=Glad it arrived — anything else?');
    await expect(panel.locator('[data-message][data-author=agent]')).toHaveCount(1, {
        timeout: 15000,
    });
    harness('resolve');
    const stars = panel.locator('[data-role=csat] [role=radio]');
    await expect(stars).toHaveCount(5, { timeout: 20000 });
    await expect(panel.locator('[data-role=csat]')).toContainText('How did we do?');
    await stars.nth(4).click();
    await expect.poll(() => csat, { timeout: 10000 }).toBe(1);
    // BR-04: the same conversation continues — no "start a new chat", the composer sends
    await sendFromPanel(panel, 'one more thing — can I change my method?');
    await expect(panel.locator('[data-message][data-author=customer]')).toHaveCount(2);
    expect(await panel.locator('[role=dialog]').textContent()).not.toMatch(
        /new chat|chat has ended|start over/i,
    );
});

test('D16: a rating the server could not take is not lost in silence — the same star, pressed again, is sent', async ({
    page,
}) => {
    const { panel } = await openWidget(page);
    await sendFromPanel(panel, 'csat: the line was busy');
    harness('handoff');
    harness('agent-join');
    harness('staff-reply', '--text=Done — anything else?');
    harness('resolve');
    const stars = panel.locator('[data-role=csat] [role=radio]');
    await expect(stars).toHaveCount(5, { timeout: 20000 });

    const answers: number[] = [];
    let sent = 0;
    page.on('request', (r) => {
        if (r.method() === 'POST' && r.url().includes('/api/widget/v1/csat')) sent++;
    });
    page.on('response', (r) => {
        if (r.url().includes('/api/widget/v1/csat')) answers.push(r.status());
    });
    let refuse = true;
    await page.route('**/api/widget/v1/csat', async (route) => {
        if (!refuse) return route.continue();
        await route.fulfill({
            status: 429,
            contentType: 'application/problem+json',
            body: '{}',
            headers: { 'Access-Control-Allow-Origin': '*' },
        });
    });
    await stars.nth(4).press('Enter');
    await expect.poll(() => answers, { timeout: 10000 }).toEqual([429]);
    await expect(panel.getByRole('log')).toContainText('Something on our side is down');
    // the refusal comes back while the button is still held down: one press is still one request
    await stars.nth(4).hover();
    await page.mouse.down();
    await expect.poll(() => answers, { timeout: 10000 }).toEqual([429, 429]);
    await page.waitForTimeout(300);
    await page.mouse.up();
    await page.waitForTimeout(1000);
    expect(sent).toBe(2);

    refuse = false;
    await stars.nth(4).click();
    await expect.poll(() => answers.length, { timeout: 10000 }).toBe(3);
    expect(answers[2]).toBeLessThan(300);
    // taken now: one more press on the same star sends nothing
    await stars.nth(4).click();
    await page.waitForTimeout(1000);
    expect(sent).toBe(3);
    expect(answers).toHaveLength(3);
});
