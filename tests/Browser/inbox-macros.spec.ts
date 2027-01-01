import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';
import {
    clearScene,
    inTenant,
    openTicket,
    seedScene,
    ticketColumn,
    V375,
    type Row,
    type Scene,
} from './support/ticket-scene';

/*
 * Doc 07 FR-19, Doc 12 FR-14..FR-16 and BR-04, frame B12-S03: the ready
 * answers in the reply box. "/" on an empty line opens them, an insertion
 * NEVER sends, an open placeholder holds the send, and what a macro does
 * beside its words goes with the reply — said before and after.
 */

let scene: Scene;
test.beforeEach(() => {
    scene = seedScene();
});
test.afterAll(clearScene);

const input = (page: Page) => page.getByTestId('composer-input');

/** Every reply this page tries to send. */
function repliesOf(page: Page): Record<string, unknown>[] {
    const sent: Record<string, unknown>[] = [];
    page.on('request', (request) => {
        if (request.method() === 'POST' && /\/inbox\/thread\/[^/]+\/reply$/.test(request.url())) {
            sent.push(request.postDataJSON() as Record<string, unknown>);
        }
    });
    return sent;
}

/** An open chat with an empty reply box. */
async function open(page: Page, row: Row, viewport?: { width: number; height: number }) {
    await openTicket(page, row, viewport);
    await expect(page.getByTestId('composer')).toBeVisible();
    await input(page).click();
}

const usage = (name: string): number =>
    Number(
        inTenant(
            `echo PHP_EOL.DB::table("macros")->where("active", true)->where("name", "${name}")->value("usage_count");`,
        ),
    );

test('FR-16, keyboard only: "/" opens, personal first, letters match anywhere, the preview is of THIS ticket, Enter inserts once and sends nothing', async ({
    page,
}) => {
    await open(page, scene.open);
    const sent = repliesOf(page);
    await page.keyboard.type('/');
    await expect(page.getByTestId('macro-palette')).toBeVisible();
    await expect(page.getByTestId('macro-search')).toBeFocused();
    await expect(input(page)).toHaveValue(''); // the slash is the palette's

    await expect(page.getByTestId('macro-group').first()).toHaveText('Yours');
    await expect(page.getByTestId('macro-row').first()).toHaveAttribute('data-scope', 'personal');

    const axe = await new AxeBuilder({ page })
        .include('[data-testid="macro-palette"]')
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);

    await page.keyboard.type('zqbnt'); // letters of "ZQ BoNus Terms", in order
    await expect(page.getByTestId('macro-row')).toHaveCount(1);
    const words = `Hello Marta Buttons, the terms for #${scene.open.number} are here.`;
    await expect(page.getByTestId('macro-preview-text')).toHaveText(words);
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('macro-palette')).toHaveCount(0);
    await expect(input(page)).toHaveValue(words);
    await expect(input(page)).toBeFocused();
    await expect.poll(() => usage('ZQ Bonus terms')).toBe(1);
    await page.waitForTimeout(500);
    expect(sent).toEqual([]);
});

test('BR-04: a value this ticket does not have comes as a selected placeholder; the send stays off until it is typed over', async ({
    page,
}) => {
    await open(page, scene.nameless);
    const sent = repliesOf(page);
    await page.keyboard.type('/');
    await page.keyboard.type('ZQ Bonus');
    await expect(page.getByTestId('macro-missing')).toContainText('customer.name');
    await expect(page.getByTestId('macro-insert')).toHaveText('Insert and fill');
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('macro-unfilled')).toBeVisible();
    await expect(page.getByTestId('macro-unfilled-pill')).toHaveText('customer.name');
    const selected = () =>
        input(page).evaluate((el: HTMLTextAreaElement) =>
            el.value.slice(el.selectionStart, el.selectionEnd),
        );
    await expect.poll(selected).toBe('{{customer.name}}');

    // The press of Send goes back to the placeholder, and sends nothing.
    await input(page).press('End');
    // It says "disabled" to a screen reader and still takes the press; the driver would wait for it forever.
    await page.getByTestId('composer-send').click({ force: true });
    await expect.poll(selected).toBe('{{customer.name}}');
    expect(sent).toEqual([]);

    await page.keyboard.type('friend');
    await expect(page.getByTestId('macro-unfilled')).toHaveCount(0);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0]?.body).toBe(`Hello friend, the terms for #${scene.nameless.number} are here.`);
});

test('FR-14: the other steps of a macro are shown, go with the reply and are done after it; taken out, they are not done', async ({
    page,
}) => {
    await open(page, scene.open);
    const sent = repliesOf(page);
    const insert = async (): Promise<void> => {
        await input(page).click();
        await page.keyboard.type('/');
        await page.keyboard.type('ZQ With');
        await expect(page.getByTestId('macro-actions')).toContainText(/priority/i);
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('macro-going')).toContainText(/priority/i);
    };
    await insert();
    expect(ticketColumn(scene.open.ticket, 'priority')).toBe('normal'); // not at the insertion
    await page.getByTestId('macro-going-drop').click();
    await expect(page.getByTestId('macro-going')).toHaveCount(0);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => sent.length).toBe(1);
    expect(sent[0]).not.toHaveProperty('macros');
    await expect(input(page)).toHaveValue('');
    expect(ticketColumn(scene.open.ticket, 'priority')).toBe('normal');

    await insert();
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await expect.poll(() => ticketColumn(scene.open.ticket, 'priority')).toBe('high');
    await expect(page.getByTestId('macro-going')).toHaveCount(0);
});

test('EC-09: a step that was not done is said under the box', async ({ page }) => {
    await open(page, scene.open);
    await page.route('**/inbox/thread/*/reply', async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as Record<string, unknown>;
        await route.fulfill({
            response,
            json: {
                ...body,
                macro_actions: [{ label: 'Status: resolved', outcome: 'not_permitted' }],
            },
        });
    });
    await input(page).fill('Done for you.');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('macro-outcomes')).toContainText('Status: resolved');
    await page.getByTestId('macro-outcomes-close').click();
    await expect(page.getByTestId('macro-outcomes')).toHaveCount(0);
});

test('FR-29, Doc 06 EC-08: a reply that waited keeps the steps of its macro when the agent says "reopen and send"', async ({
    page,
    context,
}) => {
    await open(page, scene.open);
    const sent = repliesOf(page);
    // "Resolved meanwhile" once; what comes after is accepted.
    let asked = false;
    await page.route('**/inbox/thread/*/reply', async (route) => {
        if (asked) {
            await route.fulfill({ status: 201, json: { message_id: 'm-1', macro_actions: [] } });
            return;
        }
        asked = true;
        await route.fulfill({
            status: 409,
            json: { status: 409, code: 'reopen_confirmation_required' },
        });
    });
    await page.keyboard.type('/');
    await page.keyboard.type('ZQ With');
    await expect(page.getByTestId('macro-actions')).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('macro-going')).toBeVisible();

    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible();
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await expect(page.getByTestId('macro-going')).toHaveCount(0); // they wait with the reply
    await context.setOffline(false);

    await expect(page.getByTestId('held-send-dialog')).toBeVisible({ timeout: 30_000 });
    await page.getByTestId('held-send-confirm').click();
    await expect.poll(() => sent.length, { timeout: 30_000 }).toBe(2);
    expect(sent[0]?.macros).toHaveLength(1);
    expect(sent[1]?.macros).toEqual(sent[0]?.macros);
    expect(sent[1]?.confirm_reopen).toBe(true);
    await expect(page.getByTestId('held-send-dialog')).toHaveCount(0);
});

test('FR-19: who types on without looking gets the macro of the last letter, not the first one of the list, and no letter in the reply', async ({
    page,
}) => {
    await open(page, scene.open);
    // The palette comes late, and so does the answer to the search.
    await page.route(/MacroPalette/, async (route) => {
        await new Promise((done) => setTimeout(done, 600));
        await route.continue();
    });
    await page.route(/\/macros\?q=/, async (route) => {
        await new Promise((done) => setTimeout(done, 300));
        await route.continue();
    });
    await page.keyboard.type('/ZQ Bon', { delay: 20 });
    await expect(page.getByTestId('macro-search')).toBeFocused();
    await expect(page.getByTestId('macro-search')).toHaveValue('ZQ Bon');
    await expect(input(page)).toHaveValue('');
    await page.keyboard.type('us');
    await page.keyboard.press('Enter');
    await expect(input(page)).toHaveValue(
        `Hello Marta Buttons, the terms for #${scene.open.number} are here.`,
    );
});

test('a slash inside a text is a slash; Escape keeps what was typed as ordinary words; text already in the box is not lost', async ({
    page,
}) => {
    await open(page, scene.open);
    await page.keyboard.type('open 24/7');
    await expect(page.getByTestId('macro-palette')).toHaveCount(0);
    await expect(input(page)).toHaveValue('open 24/7');

    await page.keyboard.press('Shift+Enter');
    await page.keyboard.type('/');
    await expect(page.getByTestId('macro-search')).toBeFocused();
    await page.keyboard.type('zznothing');
    await expect(page.getByTestId('macro-no-match')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(input(page)).toHaveValue('open 24/7\n/zznothing');
    await expect(input(page)).toBeFocused();
});

test('Amharic: a slash of another key opens it too, and a letter still being composed is not an Enter', async ({
    page,
}) => {
    await open(page, scene.open);
    // The box is asked for the LETTER that arrives, whatever key made it.
    await input(page).evaluate((el) =>
        el.dispatchEvent(
            new InputEvent('beforeinput', {
                data: '/',
                inputType: 'insertText',
                bubbles: true,
                cancelable: true,
            }),
        ),
    );
    await expect(page.getByTestId('macro-search')).toBeFocused();
    await expect(page.getByTestId('macro-row').first()).toBeVisible();
    await page.getByTestId('macro-search').evaluate((el) =>
        el.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Enter',
                isComposing: true,
                bubbles: true,
                cancelable: true,
            }),
        ),
    );
    await page.waitForTimeout(500);
    await expect(page.getByTestId('macro-palette')).toBeVisible();
    await expect(input(page)).toHaveValue('');
});

test('N-04: in a note the words go in, the other steps do not, and it stays a note', async ({
    page,
}) => {
    await open(page, scene.open);
    const sent = repliesOf(page);
    await page.getByTestId('mode-note').click();
    await input(page).click();
    await page.keyboard.type('/');
    await page.keyboard.type('ZQ With');
    await expect(page.getByTestId('macro-actions')).toContainText('only with a reply');
    await page.keyboard.press('Enter');
    await expect(input(page)).toHaveValue(`We are looking at #${scene.open.number} now.`);
    await expect(page.getByTestId('macro-going')).toHaveCount(0);
    await page.getByTestId('composer-send').click();
    await expect(page.locator('[data-role="note-banner"]').last()).toBeVisible();
    expect(sent).toEqual([]);
    expect(ticketColumn(scene.open.ticket, 'priority')).toBe('normal');
});

test('B12-S03 at 375: a sheet at the bottom, the preview one tap away, 44 px targets', async ({
    page,
}) => {
    await open(page, scene.open, V375);
    await page.getByTestId('palette-trigger').click();
    const sheet = await page.getByTestId('macro-palette').boundingBox();
    expect(sheet?.width).toBe(V375.width);
    expect((sheet?.y ?? 0) + (sheet?.height ?? 0)).toBeCloseTo(V375.height, 0);

    await page.getByTestId('macro-search').fill('ZQ Bonus');
    await expect(page.getByTestId('macro-row')).toHaveCount(1);
    await expect(page.getByTestId('macro-preview')).toBeHidden();
    await page.getByTestId('macro-preview-open').click();
    await expect(page.getByTestId('macro-preview-text')).toContainText('Marta Buttons');
    await page.getByTestId('macro-preview-back').click();
    const button = page.getByTestId('macro-insert-sheet');
    expect((await button.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(44);
    await button.click();
    await expect(input(page)).toHaveValue(/Hello Marta Buttons/);
});
