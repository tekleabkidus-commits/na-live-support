import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import {
    clearScene,
    inTenant,
    openTicket,
    seedScene,
    ticketColumn,
    V375,
    type Scene,
} from './support/ticket-scene';

/*
 * Doc 06 FR-22 / FR-23 where the agent does it: the panel's department row
 * (B2-S03), the transfer dialog (B1-S04) and the department in the
 * escalation dialog.
 */

let scene: Scene;
test.beforeEach(() => {
    scene = seedScene();
});
test.afterAll(clearScene);

const department = (slug: string): string =>
    inTenant(`echo PHP_EOL.DB::table("departments")->where("slug", "${slug}")->value("id");`);

async function openTransfer(page: Page): Promise<void> {
    await page.getByTestId('op-transfer').click();
    await expect(page.getByTestId('transfer-dialog')).toContainText(`#${scene.open.number}`);
}

test('FR-22: the row names the department; the dialog says what happens to the assignee BEFORE the press; the note lands as a note', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await expect(page.getByTestId('panel-department')).toContainText('Fixture Routing');
    await openTransfer(page);
    await expect(page.getByTestId('transfer-confirm')).toBeDisabled();
    await page.getByTestId('place-department').selectOption({ label: 'Fixture Secondary' });
    await expect(page.getByTestId('transfer-sla')).toHaveText('SLA keeps its original targets');

    const promised = (await page.getByTestId('transfer-consequence').textContent()) ?? '';
    expect(promised).toMatch(/keeps the ticket|returns to the queue/);

    const axe = await new AxeBuilder({ page })
        .include('[data-testid="transfer-dialog"]')
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);

    await page.getByTestId('transfer-note').fill('The customer needs the cards team.');
    const answer = page.waitForResponse(
        (r) => r.url().endsWith('/transfer') && r.request().method() === 'POST',
    );
    await page.getByTestId('transfer-confirm').click();
    const done = (await (await answer).json()) as { assignee_kept: boolean };

    expect(done.assignee_kept).toBe(promised.includes('keeps the ticket'));
    await expect(page.getByTestId('action-toast')).toContainText('Fixture Secondary');
    await expect(page.getByTestId('panel-department')).toContainText('Fixture Secondary');
    await expect(page.getByTestId('thread-pane')).toContainText(
        'The customer needs the cards team.',
    );
    await expect(page.locator('[data-role="note-banner"]').last()).toBeVisible();
    expect(ticketColumn(scene.open.ticket, 'department_id')).toBe(department('fixture-secondary'));
});

test('N-11: a move the server refuses is said in its own calm words, and the dialog stays with what was written', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await openTransfer(page);
    await page.getByTestId('place-department').selectOption({ label: 'Fixture Secondary' });
    await page.getByTestId('transfer-note').fill('kept words');
    await page.route('**/transfer', (route) =>
        route.fulfill({
            status: 409,
            contentType: 'application/problem+json',
            body: JSON.stringify({
                type: 'about:blank',
                title: 'the calm sentence',
                status: 409,
                code: 'operation_refused',
            }),
        }),
    );
    await page.getByTestId('transfer-confirm').click();
    await expect(page.getByTestId('transfer-refusal')).toHaveText('the calm sentence');
    await expect(page.getByTestId('transfer-note')).toHaveValue('kept words');
    expect(ticketColumn(scene.open.ticket, 'department_id')).toBe(department('fixture-routing'));
});

test('no answer from the server is said as such, never as "nothing was changed"; one more press moves the ticket once', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await openTransfer(page);
    await page.getByTestId('place-department').selectOption({ label: 'Fixture Secondary' });
    let cut = true;
    await page.route('**/transfer', async (route) => {
        if (!cut) return route.continue();
        cut = false;
        await route.fetch(); // it arrives; only the answer is lost
        return route.abort();
    });
    await page.getByTestId('transfer-confirm').click();
    await expect(page.getByTestId('transfer-refusal')).toContainText('No answer');
    await page.getByTestId('transfer-confirm').click();
    await expect(page.getByTestId('transfer-dialog')).toHaveCount(0);
    expect(ticketColumn(scene.open.ticket, 'department_id')).toBe(department('fixture-secondary'));
    expect(
        inTenant(
            `echo PHP_EOL.DB::table("audit_log")->where("action_key", "ticket.transferred")->where("entity_id", "${scene.open.ticket}")->count();`,
        ),
    ).toBe('1');
});

test('B2-S01 at 375: transfer is in the context sheet, and its dialog has the whole screen', async ({
    page,
}) => {
    await openTicket(page, scene.open, V375);
    await page.getByTestId('mobile-context-trigger').click();
    await expect(page.getByTestId('mobile-context-sheet')).toBeVisible();
    await openTransfer(page);
    const box = await page.getByTestId('transfer-dialog').boundingBox();
    expect(box).toEqual({ x: 0, y: 0, width: V375.width, height: V375.height });
    const verb = await page.getByTestId('transfer-confirm').boundingBox();
    expect(verb?.height ?? 0).toBeGreaterThanOrEqual(44);
});

test('FR-23: an escalation names a department; the banner says which, and the ticket stays where it is', async ({
    page,
}) => {
    await openTicket(page, scene.open);
    await page.getByTestId('op-escalate').click();
    await page.getByTestId('path-department').check();
    await page.getByTestId('operation-reason').fill('needs the second team to look at it');
    await expect(page.getByTestId('operation-confirm')).toBeDisabled(); // which department?
    await page.getByTestId('escalate-target').selectOption({ label: 'Fixture Secondary' });
    await page.getByTestId('operation-confirm').click();
    await expect(page.getByTestId('ticket-state-banner')).toContainText('Escalated');
    await expect(page.getByTestId('ticket-state-banner')).toContainText('Fixture Secondary');
    expect(ticketColumn(scene.open.ticket, 'department_id')).toBe(department('fixture-routing'));
});
