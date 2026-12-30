import { expect, type Page, type Route, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import { artisan } from './support/sms-screens';

/*
 * Doc 04 FR-20 / T-03, Doc 07 FR-17 / FR-22 / EC-03 — A SENT REPLY IS GONE FROM EVERY PLACE THAT
 * HELD IT: the box, the saved draft, this tab's memory, the other tab. What the agent wrote
 * besides it stays, as the reply or the note it was.
 */

const RUN = Date.now().toString(36);
const THREAD = 'Yonas Tesfaye';
const OTHER_THREAD = '#4801';
const DRAFT = /^\/inbox\/thread\/[^/]+\/draft$/;
const REPLY_DOOR = '**/inbox/thread/*/reply';

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

const input = (page: Page) => page.getByTestId('composer-input');
const inNoteMode = (page: Page) =>
    expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');

async function openInbox(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/inbox');
    await dismissCoachMarks(page);
}

/** Opens the row's conversation, waits for its thread (and its saved reply), says its id. */
async function openRow(page: Page, rowText: string): Promise<string> {
    const answered = (path: RegExp): Promise<string> =>
        page
            .waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    path.test(new URL(response.url()).pathname),
            )
            .then(
                (response) => new URL(response.url()).pathname,
                () => '',
            );
    const thread = answered(/^\/inbox\/thread\/[^/]+$/);
    const draft = answered(DRAFT);
    await page
        .locator('[data-ticket]', { hasText: rowText })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
    const id = (await thread).split('/').pop() ?? '';
    if ((await page.getByTestId('mode-reply').getAttribute('aria-selected')) === 'true') {
        await draft;
    }
    return id;
}

const savedDraft = (page: Page, conversation: string): Promise<string | null> =>
    page.evaluate(async (id) => {
        const response = await fetch(`/inbox/thread/${id}/draft`, {
            headers: { Accept: 'application/json' },
        });
        return ((await response.json()) as { body?: string | null }).body ?? null;
    }, conversation);

/** The seeded conversation is shared by the tests: nothing of this one stays. */
async function clean(page: Page, conversation: string): Promise<void> {
    await page.getByTestId('mode-reply').click();
    await expect(async () => {
        await input(page).fill('x'); // (the saved reply may still be on its way into the box)
        await input(page).fill('');
        await page.waitForTimeout(1_000);
        expect(await savedDraft(page, conversation)).toBeNull();
    }).toPass({ timeout: 15_000 });
}

/** Every text this page asked the server to save as a reply draft. */
function draftsAsked(page: Page): (string | null)[] {
    const asked: (string | null)[] = [];
    page.on('request', (request) => {
        if (request.method() === 'PATCH' && DRAFT.test(new URL(request.url()).pathname)) {
            asked.push((request.postDataJSON() as { body: string | null }).body);
        }
    });
    return asked;
}

/** The server takes every reply at once; its ANSWERS wait until the test lets them go. */
async function answersHeld(
    page: Page,
    door = REPLY_DOOR,
): Promise<{ sent: string[]; answer: () => Promise<void> }> {
    const sent: string[] = [];
    let held: (() => Promise<void>)[] = [];
    let open = false;
    await page.route(door, async (route: Route) => {
        const response = await route.fetch();
        sent.push((route.request().postDataJSON() as { body: string }).body);
        const go = (): Promise<void> => route.fulfill({ response }).catch(() => undefined);
        if (open) await go();
        else held.push(go);
    });
    return {
        sent,
        answer: async () => {
            open = true;
            const waiting = held;
            held = [];
            await Promise.all(waiting.map((go) => go()));
        },
    };
}
async function press(page: Page, sent: string[]): Promise<void> {
    const before = sent.length;
    await page.getByTestId('composer-send').click();
    await expect.poll(() => sent.length).toBe(before + 1);
}
const mode = (page: Page, to: 'reply' | 'note') => page.getByTestId(`mode-${to}`).click();

// ── (a) the next line of a sent reply, and the Note box in between ───────────

for (const pause of [0, 1_200]) {
    for (const between of ['a look', 'a note is added', 'the chat is left'] as const) {
        test(`Doc 04 FR-20, T-03: a sent reply does not come back with the line written below it (${between}, Note after ${pause} ms)`, async ({
            page,
        }) => {
            await openInbox(page);
            const conversation = await openRow(page, THREAD);
            const mark = `${between} ${pause} ${RUN}`;
            const [reply, thanks] = [`Your code is 12, ${mark}`, `thanks, ${mark}`];
            const { sent, answer } = await answersHeld(page);
            await input(page).fill(reply);
            await press(page, sent);
            await input(page).fill(`${reply}\n${thanks}`);
            await page.waitForTimeout(pause);
            await mode(page, 'note');
            if (between === 'a note is added') {
                await input(page).fill(`INTERNAL ${mark}`);
                await answer();
                await page.waitForTimeout(300);
                await page.getByTestId('composer-send').click();
                await expect(input(page)).toHaveValue('');
            } else if (between === 'the chat is left') {
                await input(page).fill(`INTERNAL ${mark}`);
                await openRow(page, OTHER_THREAD);
                await answer();
                await page.waitForTimeout(300);
                await openRow(page, THREAD);
                await inNoteMode(page);
                await input(page).fill('');
            } else {
                await answer();
            }
            await page.waitForTimeout(1_200);
            await mode(page, 'reply');
            await expect(input(page)).toHaveValue(thanks);
            await expect.poll(() => savedDraft(page, conversation)).toBe(thanks);
            await press(page, sent);
            await page.waitForTimeout(1_200);
            await expect(input(page)).toHaveValue('');
            await input(page).fill('the next');
            await page.waitForTimeout(1_200);
            await expect(input(page)).toHaveValue('the next');
            expect(await savedDraft(page, conversation)).toBe('the next');
            await clean(page, conversation);
        });
    }
}

test('Doc 04 T-03: the answer comes when the reply box is back after an added note - only the new line stays', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, thanks] = [`Your code is 13, ${RUN}`, `thanks for 13, ${RUN}`];
    const { sent, answer } = await answersHeld(page);
    await input(page).fill(reply);
    await press(page, sent);
    await input(page).fill(`${reply}\n${thanks}`);
    await page.waitForTimeout(1_200);
    await mode(page, 'note');
    await input(page).fill(`INTERNAL 13 ${RUN}`);
    await input(page).fill('');
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue(`${reply}\n${thanks}`);
    await answer();
    await expect(input(page)).toHaveValue(thanks);
    await expect.poll(() => savedDraft(page, conversation)).toBe(thanks);
    await clean(page, conversation);
});

test('N-04: what was written below a sent note stays a note, also when the answer comes after the switch to Reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [note, more] = [`INTERNAL first ${RUN}`, `INTERNAL second ${RUN}`];
    const drafts = draftsAsked(page);
    const { sent, answer } = await answersHeld(page, '**/inbox/thread/*/note');
    await mode(page, 'note');
    await input(page).fill(note);
    await press(page, sent);
    await input(page).fill(`${note}\n${more}`);
    await mode(page, 'reply');
    await answer();
    await expect(input(page)).toHaveValue(more);
    await page.waitForTimeout(1_200);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(more);
    expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    await input(page).fill('');
    await clean(page, conversation);
});

// ── (b) the page does not change the mode by itself ──────────────────────────

test('N-04, Doc 07 FR-17: after a kept note came back and was added, the chat opens in Note again', async ({
    page,
}) => {
    await openInbox(page);
    await openRow(page, THREAD);
    await mode(page, 'note');
    await input(page).fill(`INTERNAL kept ${RUN}`);
    await mode(page, 'reply');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(`INTERNAL kept ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await mode(page, 'reply');
});

// ── (c) a deleted reply stays deleted ────────────────────────────────────────

for (const then of ['waits', 'adds a note', 'leaves', 'writes and leaves', 'comes back'] as const) {
    for (const pause of [0, 400]) {
        test(`Doc 07 FR-22: a deleted reply stays deleted when Note is pressed right after it (${then}, ${pause} ms)`, async ({
            page,
        }) => {
            await openInbox(page);
            const conversation = await openRow(page, THREAD);
            await mode(page, 'reply');
            await input(page).fill(`to be deleted ${then} ${pause} ${RUN}`);
            await expect
                .poll(() => savedDraft(page, conversation))
                .toBe(`to be deleted ${then} ${pause} ${RUN}`);
            await page.waitForTimeout(300);
            await input(page).fill('');
            await page.waitForTimeout(pause);
            await mode(page, 'note');
            if (then === 'adds a note') {
                await input(page).fill(`INTERNAL quick ${RUN}`);
                await page.getByTestId('composer-send').click();
                await expect(input(page)).toHaveValue('');
            } else if (then === 'leaves') {
                await openRow(page, OTHER_THREAD);
            } else if (then === 'writes and leaves') {
                await input(page).fill(`INTERNAL half ${RUN}`);
                await openRow(page, OTHER_THREAD);
            } else if (then === 'comes back') {
                await input(page).fill('x');
                await input(page).fill('');
                await mode(page, 'reply');
            }
            await page.waitForTimeout(1_500);
            expect(await savedDraft(page, conversation)).toBeNull();
            if (then.includes('leaves')) await openRow(page, THREAD);
            if (then === 'writes and leaves') await input(page).fill('');
            await mode(page, 'reply');
            await page.waitForTimeout(500);
            await expect(input(page)).toHaveValue('');
            await clean(page, conversation);
        });
    }
}

// ── (d) the other tab hears of it also when the chat was left ────────────────

test('Doc 07 EC-03: a reply is sent while its save is on the way and the chat is left - no error, and the other tab lets go of it', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await page.context().newPage();
    await other.setViewportSize({ width: 1440, height: 900 });
    await other.goto('/inbox');
    await openRow(other, THREAD);
    const text = `both tabs show it ${RUN}`;
    await input(page).fill(text);
    await expect(input(other)).toHaveValue(text);
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let held = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++held === 1) await stored;
        await route.fallback();
    });
    await input(page).fill(`${text}!`);
    await expect.poll(() => held).toBe(1);
    await input(page).fill(text);
    const { sent, answer } = await answersHeld(page);
    await press(page, sent);
    await openRow(page, OTHER_THREAD);
    await answer();
    store();
    await expect(input(other)).toHaveValue('');
    expect(errors).toEqual([]);
    await page.close();
    await clean(other, conversation);
});

// ── (e) the last words win, however slow the save before them is ─────────────

test('Doc 07 FR-22: the last words before the chat is left are saved, also when the save before them is slower', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const first = `the first words ${RUN}`;
    let saves = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++saves === 1) {
            await new Promise((resolve) => setTimeout(resolve, 2_000));
        }
        await route.fallback();
    });
    await input(page).fill(first);
    await expect.poll(() => saves).toBe(1);
    await input(page).fill(`${first}, and the last`);
    await openRow(page, OTHER_THREAD);
    await page.waitForTimeout(3_000);
    expect(await savedDraft(page, conversation)).toBe(`${first}, and the last`);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(`${first}, and the last`);
    await clean(page, conversation);
});

test('Doc 07 FR-22: words that wait behind a slow save go out when the page goes', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    let saves = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++saves === 1) return; // no answer at all
        await route.fallback();
    });
    await input(page).fill('one');
    await expect.poll(() => saves).toBe(1);
    await input(page).fill(`short ${RUN}`);
    await page.waitForTimeout(1_200);
    await page.reload();
    await expect(page.locator('[data-ticket]').first()).toBeVisible();
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(`short ${RUN}`);
    await clean(page, conversation);
});

// ── (f) the answer comes in the middle of a composed word ────────────────────

for (const box of ['reply', 'note'] as const) {
    test(`Doc 04 T-03: the answer comes while an Amharic word is being composed below the sent ${box}`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `ሰላም ${box} ${RUN}`;
        const { sent, answer } = await answersHeld(page, `**/inbox/thread/*/${box}`);
        const keyboard = await page.context().newCDPSession(page);
        await mode(page, box);
        await input(page).fill(text);
        await press(page, sent);
        await input(page).press('End');
        await input(page).press('Enter');
        await keyboard.send('Input.imeSetComposition', {
            text: 'አመሰ',
            selectionStart: 3,
            selectionEnd: 3,
        });
        await answer();
        await page.waitForTimeout(500);
        await keyboard.send('Input.imeSetComposition', {
            text: 'አመሰግ',
            selectionStart: 4,
            selectionEnd: 4,
        });
        await keyboard.send('Input.insertText', { text: 'አመሰግናለሁ' });
        await expect(input(page)).toHaveValue('አመሰግናለሁ');
        await press(page, sent);
        expect(sent).toEqual([text, 'አመሰግናለሁ']);
        await expect(input(page)).toHaveValue('');
        await mode(page, 'reply');
        await clean(page, conversation);
    });
}
