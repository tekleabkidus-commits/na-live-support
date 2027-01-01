import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import {
    clearScene,
    inTenant,
    login,
    openTicket,
    seedScene,
    ticketColumn,
    V1440,
    V375,
    type Scene,
} from './support/ticket-scene';

/*
 * Doc 07 FR-03 / Doc 06 FR-12: "+ New ticket", and the frame B1-S04 "New
 * ticket — blocked by an open one". And FR-03/FR-23: the ways to the other
 * staff pages, in the profile menu and in ⌘K.
 */

let scene: Scene;
test.beforeEach(() => {
    scene = seedScene();
});
test.afterAll(clearScene);

test('FR-12: about the open chat, with every field; the new ticket opens, and the first note is internal', async ({
    page,
}) => {
    await openTicket(page, scene.ended);
    await page.getByTestId('new-ticket').click();
    await expect(page.getByTestId('new-ticket-dialog')).toContainText('Marta Buttons');
    await expect(page.getByTestId('new-ticket-subject')).toBeFocused();

    const axe = await new AxeBuilder({ page })
        .include('[data-testid="new-ticket-dialog"]')
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);

    await page.getByTestId('new-ticket-subject').fill('Card not accepted');
    await page.getByTestId('place-department').selectOption({ label: 'Fixture Secondary' });
    await page.getByTestId('new-ticket-priority').selectOption('high');
    await page.getByTestId('new-ticket-tags').fill('cards፣ vip');
    await page.getByTestId('new-ticket-note').fill('Called twice today.');

    const answer = page.waitForResponse(
        (r) => r.url().endsWith('/inbox/new-ticket') && r.request().method() === 'POST',
    );
    await page.getByTestId('new-ticket-create').click();
    const made = (await (await answer).json()) as { ticket_id: string; number: number };

    await expect(page.getByTestId('new-ticket-dialog')).toHaveCount(0);
    await expect(page.getByTestId('action-toast')).toContainText(`#${made.number}`);
    await expect(page.getByTestId('thread-pane')).toContainText('Called twice today.');
    await expect(page.locator('[data-role="note-banner"]').last()).toBeVisible();
    expect(ticketColumn(made.ticket_id, 'priority')).toBe('high');
    expect(ticketColumn(made.ticket_id, 'subject')).toBe('Card not accepted');
    expect(
        inTenant(
            `echo PHP_EOL.DB::table("tickets")->where("conversation_id", "${scene.ended.conversation}")->where("status", "!=", "closed")->count();`,
        ),
    ).toBe('1');
});

test('FR-10, B1-S04: a chat with an open ticket says so, offers that ticket and makes nothing', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await page.getByTestId('new-ticket').click();
    const card = page.getByTestId('new-ticket-blocked');
    await expect(card).toContainText('This conversation already has an open ticket');
    await expect(card).toContainText(`#${scene.open.number}`);
    await expect(page.getByTestId('new-ticket-create')).toHaveCount(0);
    await page.getByTestId('new-ticket-go').click();
    await expect(page.getByTestId('new-ticket-dialog')).toHaveCount(0);
    await expect(page.getByTestId('thread-pane')).toBeVisible();
});

test('with no chat open the customer is looked up first; no answer from the server is said, and one more press is the same ticket', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    // The search service is not what is tested here: it answers with this scene's customer.
    const customer = inTenant(
        'echo PHP_EOL.DB::table("customers")->where("username", "@fixture_buttons")->value("id");',
    );
    await page.route('**/inbox/search?q=*', (route) =>
        route.fulfill({
            json: {
                unavailable: false,
                customers: [
                    { id: customer, display_name: 'Marta Buttons', username: 'fixture_buttons' },
                ],
                tickets: [],
                messages: [],
            },
        }),
    );
    await page.getByTestId('new-ticket').click();
    await expect(page.getByTestId('new-ticket-search')).toBeFocused();
    await page.getByTestId('new-ticket-search').fill('marta');
    await page.getByTestId('new-ticket-customer').click();

    // Several chats: the one with an open ticket says so.
    const chats = page.getByTestId('new-ticket-chats');
    await expect(chats).toContainText('has an open ticket');
    await chats.locator(`input[value="${scene.ended.conversation}"]`).check();

    const keys: string[] = [];
    let cut = true;
    await page.route('**/inbox/new-ticket', async (route) => {
        keys.push((route.request().postDataJSON() as { key: string }).key);
        if (!cut) return route.continue();
        cut = false;
        await route.fetch(); // it arrives; only the answer is lost
        return route.abort();
    });
    await page.getByTestId('new-ticket-create').click();
    await expect(page.getByTestId('new-ticket-refusal')).toContainText('still one ticket');
    await page.getByTestId('new-ticket-create').click();
    await expect(page.getByTestId('new-ticket-dialog')).toHaveCount(0);
    expect(new Set(keys).size).toBe(1);
    expect(
        inTenant(
            `echo PHP_EOL.DB::table("tickets")->where("conversation_id", "${scene.ended.conversation}")->count();`,
        ),
    ).toBe('2'); // the closed one and one new one
});

test('Doc 06 §13: the keyboard stays inside, the inbox shortcuts do not run, Escape closes and gives the focus back; on a phone the dialog has the whole screen', async ({
    page,
}) => {
    await openTicket(page, scene.ended);
    await page.getByTestId('new-ticket').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('new-ticket-subject')).toBeFocused();
    for (let i = 0; i < 12; i++) {
        await page.keyboard.press('Tab');
        expect(
            await page.evaluate(
                () => document.activeElement?.closest('[data-testid="new-ticket-dialog"]') !== null,
            ),
        ).toBe(true);
    }
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('new-ticket-dialog')).toHaveCount(0);
    await expect(page.getByTestId('new-ticket')).toBeFocused();

    await page.setViewportSize(V375);
    await page.getByTestId('new-ticket').click();
    const box = await page.getByTestId('new-ticket-dialog').boundingBox();
    expect(box).toEqual({ x: 0, y: 0, width: V375.width, height: V375.height });
});

test('FR-03/FR-23: the profile menu and ⌘K lead to the other staff pages, and to a new ticket', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await page.getByTestId('profile-menu').click();
    const links = page.getByTestId('page-links').locator('a');
    expect(await links.count()).toBeGreaterThan(5);
    await expect(page.getByTestId('page-link-customers')).toBeVisible();

    await page.keyboard.press('ControlOrMeta+k');
    await page.getByTestId('palette-input').fill('new ticket');
    await page.locator('[data-action="new-ticket"]').click();
    await expect(page.getByTestId('new-ticket-dialog')).toBeVisible();
    await page.keyboard.press('Escape');

    await page.keyboard.press('ControlOrMeta+k');
    await page.getByTestId('palette-input').fill('macros');
    await page.locator('[data-action="open-macros"]').click();
    await page.waitForURL((url) => url.pathname === '/admin/workflow/macros');
});
