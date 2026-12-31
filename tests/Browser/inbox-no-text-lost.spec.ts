import { type BrowserContext, expect, type Page, type Route, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import { artisan } from './support/sms-screens';

/*
 * Doc 04 FR-20, Doc 07 FR-17 / FR-22 / FR-29 — WHAT AN AGENT WROTE IS NOT LOST.
 *
 * A reply is a draft on the server. The documents know no draft of an internal note, and the
 * server never gets one (N-04): this tab keeps it while the agent is in another conversation,
 * and puts it back AS A NOTE. The same memory keeps a reply whose save was never confirmed.
 */

const RUN = Date.now().toString(36);
const THREAD = 'Yonas Tesfaye';
const OTHER_THREAD = '#4801';
const DRAFT = /^\/inbox\/thread\/[^/]+\/draft$/;
const REPLY_DOOR = '**/inbox/thread/*/reply';
const SYNC = '**/inbox/sync**';

type Hook = {
    recover: () => void;
    clearStore: () => Promise<void>;
    drop: () => void;
    up: () => void;
    setJitterMax: (ms: number) => void;
};
type Seam = { __inboxOffline: Hook };

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));

const input = (page: Page) => page.getByTestId('composer-input');
const inNoteMode = (page: Page) =>
    expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');
const inReplyMode = (page: Page) =>
    expect(page.getByTestId('mode-reply')).toHaveAttribute('aria-selected', 'true');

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

/** The saves of a draft do not reach the server until the test says so. */
async function draftSavesCut(page: Page): Promise<() => Promise<void>> {
    const cut = (route: Route): Promise<void> =>
        route.request().method() === 'PATCH' ? route.abort() : route.fallback();
    await page.route('**/inbox/thread/*/draft', cut);
    return () => page.unroute('**/inbox/thread/*/draft', cut);
}

const problem = (route: Route, status: number, code: string): Promise<void> =>
    route.fulfill({
        status,
        contentType: 'application/problem+json',
        body: JSON.stringify({ type: 'about:blank', title: 'later', status, code }),
    });

// ── (b) begun as a note, then it is a reply ──────────────────────────────────

test('N-04, Doc 04 FR-20: a text begun in Note and switched to Reply is a reply draft once the agent types on, not before', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `begun as a note, now a reply ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(text);
    const asked = draftsAsked(page);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_500); // longer than the page waits before it saves a draft
    expect(asked).toEqual([]);
    await input(page).press('End');
    await type(page, '!');
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${text}!`);

    // Typed on and left at once, before the page has saved it: it is a reply then too.
    await type(page, ' and left');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inReplyMode(page);
    await expect(input(page)).toHaveValue(`${text}! and left`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${text}! and left`);
    await clean(page, conversation);
});

for (const [way, saved] of [
    ['another chat', null],
    ['another chat, with a saved reply that is its beginning', 'Dear customer'],
    ['another page', null],
    ['a reload', null],
] as const) {
    test(`N-04: a note switched to Reply, nothing typed since, and the agent leaves (${way}) - no reply draft of it is saved`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const before = saved === null ? null : `${saved} ${RUN}`;
        if (before !== null) {
            await input(page).fill(before);
            await expect.poll(() => savedDraft(page, conversation)).toBe(before);
        }
        const note = `${before ?? 'INTERNAL'} - only for us, never sent ${RUN}`;
        await page.getByTestId('mode-note').click();
        if (before === null) await type(page, note);
        else {
            await input(page).press('End');
            await type(page, note.slice(before.length));
        }
        const asked = draftsAsked(page);
        await page.getByTestId('mode-reply').click();
        await page.waitForTimeout(1_000);

        if (way === 'another page' || way === 'a reload') {
            // The browser asks first, as for every long text (Doc 07 FR-22); the agent goes.
            const questions: string[] = [];
            page.on('dialog', (dialog) => {
                questions.push(dialog.type());
                void dialog.accept();
            });
            await (way === 'a reload' ? page.reload() : page.goto('/admin/staff'));
            expect(questions).toEqual(['beforeunload']);
            await page.goto('/inbox');
            await openRow(page, THREAD);
            await inReplyMode(page);
            await page.waitForTimeout(1_000);
            await expect(input(page)).toHaveValue('');
        } else {
            await openRow(page, OTHER_THREAD);
            await page.waitForTimeout(1_000);
            // It is there again, as the note it was; behind it the saved reply.
            await openRow(page, THREAD);
            await inNoteMode(page);
            await expect(input(page)).toHaveValue(note);
            await expect(page.getByTestId('draft-chip')).toContainText('Draft');
            await input(page).fill('');
            await page.getByTestId('mode-reply').click();
            await expect(input(page)).toHaveValue(before ?? '');
        }
        expect(asked.filter((one) => one?.includes('never sent'))).toEqual([]);
        expect(await savedDraft(page, conversation)).toBe(before);
        await clean(page, conversation);
    });
}

test('N-04: switched to Reply by mistake and back to Note - no customer-reply draft of the note stays', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL, never a reply ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    const asked = draftsAsked(page);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_500); // longer than the page waits before it saves a draft
    // The connection goes and comes back: that saves no draft of it either.
    await page.context().setOffline(true);
    await page.waitForTimeout(1_000);
    await page.context().setOffline(false);
    await page.waitForTimeout(3_000);
    await page.getByTestId('mode-note').click();
    await page.waitForTimeout(1_200);
    expect(asked).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();

    // … and at once.
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('mode-note').click();
    await page.waitForTimeout(1_200); // longer than the page waits before it saves a draft
    expect(asked).toEqual([]);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 EC-06: a reply saved in the other tab does not write over a text that was a note until the switch', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [note, other] = [`begun as a note ${RUN}`, `saved in the other tab ${RUN}`];
    const saves = page.waitForRequest((one) => one.method() === 'PATCH');
    await input(page).fill('who am I');
    const { queued_by: by } = (await saves).postDataJSON() as { queued_by: string };
    await clean(page, conversation);
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_000);
    await savedElsewhere(page, conversation, other);
    await page.evaluate(
        (news) => {
            new BroadcastChannel('inbox-draft-sync').postMessage(news);
        },
        { conversationId: conversation, by, body: other },
    );
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue(note);
    expect(await savedDraft(page, conversation)).toBe(other);
    // Typed on as a reply: both stand there.
    await input(page).press('End');
    await type(page, '!');
    await expect(input(page)).toHaveValue(`${other}\n\n${note}!`);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a mere switch to Reply does not replace the saved reply, and an empty box shows it', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, note] = [`Dear customer, half written ${RUN}`, `ask the finance team ${RUN}`];
    await input(page).fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD); // in Note mode: the page has not read the saved reply
    await expect(input(page)).toHaveValue(note);

    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(reply);

    // Left like this: the text is the note it was, and the saved reply is still there.
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(note);
    expect(await savedDraft(page, conversation)).toBe(reply);

    await input(page).fill('');
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toHaveValue(reply);
    await clean(page, conversation);
});

test('Doc 04 FR-20: looking into Note and back, twice, does not take the saved reply away', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `a saved reply ${RUN}`;
    await input(page).fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    for (const mode of ['note', 'reply', 'note', 'reply']) {
        await page.getByTestId(`mode-${mode}`).click();
    }
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(reply);
    await clean(page, conversation);
});

test('Doc 04 FR-20: leaving an empty reply box before the saved reply is shown in it does not delete that reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `behind the note ${RUN}`;
    await input(page).fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.getByTestId('mode-note').click();
    await input(page).fill('');
    const asked = draftsAsked(page);
    const held: Route[] = [];
    await page.route(`**/inbox/thread/${conversation}/draft`, (route) => void held.push(route));
    await page.getByTestId('mode-reply').click();
    await expect.poll(() => held.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    expect(asked).toEqual([]);
    await page.unroute(`**/inbox/thread/${conversation}/draft`);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(reply);
    await clean(page, conversation);
});

// ── (c) a half-written note ──────────────────────────────────────────────────

test('N-04 / Doc 07 FR-17: a half-written note is there again, as a note and marked as a draft, when the agent comes back', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const asked = draftsAsked(page);
    const note = `INTERNAL half a note ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);

    const other = await openRow(page, OTHER_THREAD);
    await inReplyMode(page);
    await expect(input(page)).toHaveValue('');

    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(note);
    await expect(page.getByTestId('draft-chip')).toContainText('Draft');

    // It was never a customer-reply draft, of either conversation.
    await page.waitForTimeout(1_200);
    expect(asked.filter((body) => (body ?? '').includes('INTERNAL'))).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();
    expect(await savedDraft(page, other)).toBeNull();

    // Given up by hand: it does not come back.
    await input(page).fill('');
    await expect(page.getByTestId('draft-chip')).toHaveCount(0);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

test('Doc 07 FR-22: words typed while the conversation is still loading do not cost the kept note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL kept over a slow line ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await openRow(page, OTHER_THREAD);
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    await page.route(`**/inbox/thread/${conversation}`, async (route) => {
        await slow;
        await route.fallback();
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await input(page).fill('typed meanwhile');
    release();
    await expect(input(page)).toHaveValue(`${note}\n\ntyped meanwhile`);
    await input(page).fill('');
    await clean(page, conversation);
});

test('N-04 / Doc 07 FS-05: a note that was left stays a note when the page rebuilds its session store', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [left, open] = [`INTERNAL left behind ${RUN}`, `INTERNAL on the screen ${RUN}`];
    await page.getByTestId('mode-note').click();
    await input(page).fill(left);
    await openRow(page, OTHER_THREAD);
    await page.getByTestId('mode-note').click();
    await input(page).fill(open);

    // The store is reset: which box was in which mode is forgotten.
    await page.evaluate(() => (window as unknown as Seam).__inboxOffline.recover());
    await expect(page.getByTestId('store-rebuilt-banner')).toBeVisible();
    await expect(input(page)).toHaveValue(open);
    await inNoteMode(page);

    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(left);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 07 SEC-03: the kept note is gone after a sign-out, and is not put back in a conversation the agent may no longer see', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL for this sign-in only ${RUN}`;
    const leaveIt = async (): Promise<void> => {
        await page.getByTestId('mode-note').click();
        await input(page).fill(note);
        await openRow(page, OTHER_THREAD);
    };

    // No longer theirs: the thread is a 404 (C-10). The text is never on the screen.
    await leaveIt();
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => (release = resolve));
    const gone = async (route: Route): Promise<void> => {
        await held;
        await problem(route, 404, 'not_found');
    };
    await page.route(`**/inbox/thread/${conversation}`, gone);
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await page.waitForTimeout(800); // the box is there while the thread is asked for
    await expect(input(page)).toHaveValue('');
    release();
    await expect(page.getByTestId('composer')).toHaveCount(0);
    await page.unroute(`**/inbox/thread/${conversation}`, gone);

    // What the sign-out calls before it signs out.
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');
    await leaveIt();
    await page.evaluate(() => (window as unknown as Seam).__inboxOffline.clearStore());
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');

    // Signed out by the server: the page goes, and the note with it.
    await page.reload();
    await openRow(page, THREAD);
    await leaveIt();
    const context: BrowserContext = page.context();
    await context.clearCookies();
    await page.evaluate(() => {
        const hook = (window as unknown as Seam).__inboxOffline;
        hook.setJitterMax(0);
        hook.drop();
        hook.up();
    });
    await page.waitForURL(/\/login/);
    await openInbox(page);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

// ── (a) a reply nobody has confirmed ─────────────────────────────────────────

test('Doc 04 FR-20 / Doc 07 FR-29: a reply whose send and whose save both failed is there again when the agent comes back', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `sent at once, on a bad line ${RUN}`;
    const back = await draftSavesCut(page);
    await page.route(REPLY_DOOR, (route) => problem(route, 503, 'server_error'));
    const failedSave = page.waitForEvent('requestfailed', (request) =>
        DRAFT.test(new URL(request.url()).pathname),
    );
    await input(page).fill(text);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await failedSave;

    // The line is good again: leaving saves it.
    await back();
    await openRow(page, OTHER_THREAD);
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(text);

    // The line is bad all the time until the agent is back: this tab still has it.
    const more = `${text} - and more`;
    const again = await draftSavesCut(page);
    await input(page).fill(more);
    await openRow(page, OTHER_THREAD);
    expect(await savedDraft(page, conversation)).toBe(text);
    await again();
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(more);
    await expect.poll(() => savedDraft(page, conversation)).toBe(more);
    await clean(page, conversation);
});

/** The conversation is opened, and its thread is not answered before the test says so. */
async function openSlowly(page: Page, conversation: string): Promise<() => Promise<void>> {
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    const door = `**/inbox/thread/${conversation}`;
    await page.route(door, async (route) => {
        await slow;
        await route.fallback();
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
    return async () => {
        release();
        await page.unroute(door);
    };
}

test('Doc 04 FR-20: words typed and saved while the conversation is still loading do not cost the kept reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `kept over a slow line ${RUN}`;
    const back = await draftSavesCut(page);
    await input(page).fill(reply);
    await openRow(page, OTHER_THREAD);
    await back();
    const answer = await openSlowly(page, conversation);
    await input(page).fill('typed meanwhile');
    await expect.poll(() => savedDraft(page, conversation)).toBe('typed meanwhile');
    await answer();
    await expect(input(page)).toHaveValue(`${reply}\n\ntyped meanwhile`);
    await clean(page, conversation);
});

for (const kind of ['note', 'reply'] as const) {
    test(`Doc 07 FR-22: leaving again before the conversation has loaded does not cost the kept ${kind}`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `kept, left again ${kind} ${RUN}`;
        const back = await draftSavesCut(page);
        await page.getByTestId(`mode-${kind}`).click();
        await input(page).fill(text);
        await openRow(page, OTHER_THREAD);
        await back();
        const answer = await openSlowly(page, conversation);
        await input(page).fill('typed meanwhile');
        await openRow(page, OTHER_THREAD);
        await answer();
        await openRow(page, THREAD);
        await expect(page.getByTestId(`mode-${kind}`)).toHaveAttribute('aria-selected', 'true');
        await expect(input(page)).toHaveValue(`${text}\n\ntyped meanwhile`);
        await input(page).fill('');
        await clean(page, conversation);
    });
}

test('Doc 07 FR-22: a kept note waits until a letter is composed (Amharic keyboards), and is not lost', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL kept while a letter is composed ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await openRow(page, OTHER_THREAD);
    const answer = await openSlowly(page, conversation);
    await input(page).focus();
    const keyboard = await page.context().newCDPSession(page);
    await keyboard.send('Input.imeSetComposition', {
        text: 'ሰላ',
        selectionStart: 2,
        selectionEnd: 2,
    });
    const answered = page.waitForResponse(`**/inbox/thread/${conversation}`);
    await answer();
    await answered;
    await page.waitForTimeout(500);
    await keyboard.send('Input.insertText', { text: 'ሰላም' });
    await expect(input(page)).toHaveValue(`${note}\n\nሰላም`);
    await input(page).fill('');
    await clean(page, conversation);
});

test('N-04 / Doc 04 FR-20: a text that was sent as a reply, and failed, comes back as a reply and not as a note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `begun as a note, sent as a reply ${RUN}`;
    await input(page).fill(`the older reply ${RUN}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`the older reply ${RUN}`);
    await page.getByTestId('mode-note').click();
    await input(page).fill(text);
    await page.getByTestId('mode-reply').click();
    await page.route(REPLY_DOOR, (route) => problem(route, 503, 'server_error'));
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inReplyMode(page);
    await expect(input(page)).toHaveValue(text);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a reply that is not saved yet stays a reply when the agent looks into Note twice', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `not saved yet ${RUN}`;
    await input(page).fill(reply);
    // Faster than the page saves (0.8 s).
    await page.evaluate(async () => {
        for (const mode of ['note', 'reply', 'note']) {
            document.querySelector<HTMLElement>(`[data-testid="mode-${mode}"]`)?.click();
            await new Promise((later) => setTimeout(later, 100));
        }
    });
    await inNoteMode(page);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await clean(page, conversation);
});

test('N-04: a reply draft from the other tab does not replace a text that is still a note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL still a note ${RUN}`;
    const saves = page.waitForRequest((one) => one.method() === 'PATCH');
    await input(page).fill(`the reply behind it ${RUN}`);
    const { queued_by: by } = (await saves).postDataJSON() as { queued_by: string };
    await expect.poll(() => savedDraft(page, conversation)).toBe(`the reply behind it ${RUN}`);
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await page.getByTestId('mode-reply').click();
    await page.evaluate(
        (from) => {
            new BroadcastChannel('inbox-draft-sync').postMessage({ ...from, body: 'from tab 2' });
        },
        { conversationId: conversation, by },
    );
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue(note);
    await page.getByTestId('mode-note').click();
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 FR-20: a kept reply that came back and was then sent does not come back a second time', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `kept, back, sent ${RUN}`;
    const lineGood = await draftSavesCut(page);
    await page.route(REPLY_DOOR, (route) =>
        route.fulfill({
            status: 201,
            contentType: 'application/json',
            body: JSON.stringify({ message_id: crypto.randomUUID(), transition: null }),
        }),
    );
    await input(page).fill(text);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(text); // and its save fails again
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue('');
    await lineGood();
    await clean(page, conversation);
});

test('Doc 07 FR-22: the browser asks before the page goes while this tab alone holds a long note - and not for one of a conversation that is gone', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const asks = (): Promise<boolean> =>
        page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
    expect(await asks()).toBe(false);
    await page.getByTestId('mode-note').click();
    await input(page).fill(`INTERNAL more than twenty characters ${RUN}`);
    expect(await asks()).toBe(true);
    await openRow(page, OTHER_THREAD);
    expect(await asks()).toBe(true);

    await page.route(`**/inbox/thread/${conversation}`, (route) =>
        problem(route, 404, 'not_found'),
    );
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toHaveCount(0);
    await expect.poll(asks).toBe(false);
    await page.unroute(`**/inbox/thread/${conversation}`);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await clean(page, conversation);
});

test('Doc 04 EC-06: a later text from another device wins over the one this tab could not save, and the agent is told', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const cut = await draftSavesCut(page);
    await input(page).fill(`never saved ${RUN}`);
    await openRow(page, OTHER_THREAD);
    await cut();
    const later = `written on the phone since ${RUN}`;
    await page.evaluate(
        async ([id, body]) => {
            const xsrf = /XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '';
            await fetch(`/inbox/thread/${id}/draft`, {
                method: 'PATCH',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': decodeURIComponent(xsrf),
                },
                body: JSON.stringify({ body }),
            });
        },
        [conversation, later],
    );
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(later);
    await expect(page.getByTestId('draft-synced-toast')).toBeVisible();
    await clean(page, conversation);
});

// ── (f) behind Doc 06 EC-08's question ───────────────────────────────────────

test('Doc 06 EC-08 / Doc 04 FR-20: the next text, typed behind the reopen question, is saved when the question is answered at once', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, next] = [`into a resolved ticket ${RUN}`, `the next thing to say ${RUN}`];
    await page.route(REPLY_DOOR, (route) =>
        (route.request().postDataJSON() as { confirm_reopen?: boolean }).confirm_reopen === true
            ? route.fulfill({
                  status: 201,
                  contentType: 'application/json',
                  body: JSON.stringify({ message_id: crypto.randomUUID(), transition: null }),
              })
            : problem(route, 409, 'reopen_confirmation_required'),
    );
    await input(page).fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('reopen-dialog')).toBeVisible();
    // Typed, and answered well before the page would have saved it (0.8 s).
    await input(page).evaluate(async (box, text) => {
        (box as HTMLTextAreaElement).value = text;
        box.dispatchEvent(new Event('input', { bubbles: true }));
        await new Promise((later) => setTimeout(later, 100));
        document.querySelector<HTMLElement>('[data-testid="reopen-confirm"]')?.click();
    }, next);
    await expect(page.getByTestId('reopen-dialog')).toHaveCount(0);
    await expect(input(page)).toHaveValue(next);
    await expect.poll(() => savedDraft(page, conversation)).toBe(next);
    await clean(page, conversation);
});

// ── (h) nobody knows whether it arrived ──────────────────────────────────────

test('Doc 07 BR-01: a reply that may have arrived is not called "not sent" later - a note or a reload in between changes nothing', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `may have arrived ${RUN}`;
    const MAYBE =
        'No answer from the server. Your reply may have been sent: look in the conversation.';
    const line = page.getByTestId('send-failed-line');
    let clear = false;
    await page.route(REPLY_DOOR, (route) =>
        clear ? problem(route, 503, 'server_error') : route.fulfill({ status: 504, body: '' }),
    );
    await page.route('**/inbox/thread/*/note', (route) => route.fulfill({ status: 504, body: '' }));
    await input(page).fill(text);
    await page.getByTestId('composer-send').click();
    await expect(line).toHaveText(MAYBE);

    // A note goes unanswered in between.
    await page.getByTestId('mode-note').click();
    await input(page).fill(`a note in between ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(line).toHaveText(/note may have been saved/);
    await input(page).fill(text);
    await page.getByTestId('mode-reply').click();
    clear = true;
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(line).toHaveText(MAYBE);

    // … and a reload.
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await page.reload();
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(text);
    await page.getByTestId('composer-send').click();
    await expect(line).toHaveText(MAYBE);
    await clean(page, conversation);
});

// ── (i) the saved reply comes late ───────────────────────────────────────────

const type = (page: Page, text: string): Promise<void> =>
    input(page).pressSequentially(text, { delay: 5 });

/** The page's question "which reply is saved?" is answered when the test says so. */
async function savedReplyHeld(page: Page): Promise<() => Promise<void>> {
    let open = (): void => undefined;
    const opened = new Promise<void>((resolve) => (open = resolve));
    const hold = async (route: Route): Promise<void> => {
        if (route.request().method() === 'GET') await opened;
        await route.fallback();
    };
    await page.route('**/inbox/thread/*/draft', hold);
    return async () => {
        open();
        await page.unroute('**/inbox/thread/*/draft', hold);
    };
}

/** Writes a reply of this conversation, saves it, and goes to another conversation. */
async function leaveSaved(page: Page, text: string): Promise<string> {
    const conversation = await openRow(page, THREAD);
    await input(page).fill(text);
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await openRow(page, OTHER_THREAD);
    return conversation;
}
const clickRow = (page: Page, rowText: string): Promise<void> =>
    page.locator('[data-ticket]', { hasText: rowText }).locator('[data-role="row-open"]').click();

/** A save of this person from another device. */
const savedElsewhere = (page: Page, conversation: string, body: string): Promise<void> =>
    page.evaluate(
        async ([id, text]) => {
            const xsrf = /XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '';
            await fetch(`/inbox/thread/${id}/draft`, {
                method: 'PATCH',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': decodeURIComponent(xsrf),
                },
                body: JSON.stringify({ body: text }),
            });
        },
        [conversation, body],
    );

for (const wait of [300, 1_500]) {
    test(`Doc 04 FR-20: words typed before the saved reply has come (${wait} ms) stand below it, and both are saved`, async ({
        page,
    }) => {
        await openInbox(page);
        const saved = `the saved half ${wait} ${RUN}`;
        const conversation = await leaveSaved(page, saved);
        const asked = draftsAsked(page);
        const letCome = await savedReplyHeld(page);
        await clickRow(page, THREAD);
        await type(page, 'typed at once');
        await page.waitForTimeout(wait);
        expect(asked).toEqual([]); // nothing is written over a reply the page has not seen
        await letCome();
        await expect(input(page)).toHaveValue(`${saved}\n\ntyped at once`);
        await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\ntyped at once`);
        await clean(page, conversation);
    });
}

test('Doc 04 FR-20: … and also when the agent leaves before the saved reply has come', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved half, left again ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'typed and left');
    await clickRow(page, OTHER_THREAD);
    await letCome();
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\ntyped and left`);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(`${saved}\n\ntyped and left`);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a reply sent before the saved one has come takes nothing with it', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved half, still to come ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const letCome = await savedReplyHeld(page);
    let answer = (): void => undefined;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    await page.route(REPLY_DOOR, async (route) => {
        await answered;
        await route.fulfill({
            status: 201,
            contentType: 'application/json',
            body: JSON.stringify({ message_id: crypto.randomUUID(), transition: null }),
        });
    });
    await clickRow(page, THREAD);
    await type(page, 'sent at once');
    await page.getByTestId('composer-send').click();
    await letCome(); // while the reply is on its way
    await page.waitForTimeout(300);
    await expect(input(page)).toHaveValue('sent at once');
    answer();
    await expect(input(page)).toHaveValue(saved);
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clean(page, conversation);
});

// ── (j) whose text it is ─────────────────────────────────────────────────────

test("Doc 07 SEC-03: every save of a reply draft says whose it is, and the page does not show another person's saved reply", async ({
    page,
}) => {
    await openInbox(page);
    const named: boolean[] = [];
    page.on('request', (request) => {
        if (request.method() !== 'PATCH' || !DRAFT.test(new URL(request.url()).pathname)) return;
        named.push(Boolean((request.postDataJSON() as { queued_by?: string }).queued_by));
    });
    const conversation = await openRow(page, THREAD);
    await input(page).fill(`whose text ${RUN}`);
    await expect.poll(() => named).toEqual([true]);
    await clean(page, conversation);
    await openRow(page, OTHER_THREAD);

    await page.route('**/inbox/thread/*/draft', (route) =>
        route.request().method() === 'GET'
            ? route.fulfill({
                  json: { body: 'a reply of the next person', user_id: crypto.randomUUID() },
              })
            : route.fallback(),
    );
    await openRow(page, THREAD);
    await page.waitForTimeout(300);
    await expect(input(page)).toHaveValue('');
});

test('Doc 07 SEC-03: the reply draft of an old tab does not become the draft of the next person', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await page.context().newPage();
    await other.goto('/inbox'); // the same browser, another tab
    await dismissCoachMarks(other);
    await openRow(other, THREAD);

    // The server's word for "another person is signed in on this browser now".
    await page.route('**/inbox/thread/*/draft', (route) =>
        problem(route, 409, 'queued_send_owner_mismatch'),
    );
    await input(page).fill(`written by the first person ${RUN}`);
    await page.waitForTimeout(1_500);
    await expect(input(other)).toHaveValue('');
    await expect(input(page)).toHaveValue(`written by the first person ${RUN}`); // still theirs
    await page.unroute('**/inbox/thread/*/draft');
    await other.close();
    await clean(page, conversation);
});

// ── (k) back online ──────────────────────────────────────────────────────────

test('Doc 04 EC-06 / Doc 07 FR-29: back online, the page saves only what the server has not confirmed', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `saved here ${RUN}`;
    await input(page).fill(text);
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    const later = `written on the phone since ${RUN}`;
    await savedElsewhere(page, conversation, later);
    const hook = (what: 'drop' | 'up'): Promise<void> =>
        page.evaluate((name) => {
            const offline = (window as unknown as Seam).__inboxOffline;
            offline.setJitterMax(0);
            offline[name]();
        }, what);
    await hook('drop');
    await expect(page.getByTestId('composer-send')).toBeVisible();
    await hook('up');
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(later);

    // What was typed while the connection was away is saved when it is back.
    const cut = await draftSavesCut(page);
    await page.route(SYNC, (route) => route.abort()); // it does not come back by itself
    await hook('drop');
    const failed = page.waitForEvent('requestfailed', (one) =>
        DRAFT.test(new URL(one.url()).pathname),
    );
    await input(page).fill(`${text} and more`);
    await failed;
    await cut();
    await page.unroute(SYNC);
    await hook('up');
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${text} and more`);
    await clean(page, conversation);
});

// ── (l) the saved reply has not been shown yet, and the agent goes on ─────────

const sentNow = (route: Route): Promise<void> =>
    route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({ message_id: crypto.randomUUID(), transition: null }),
    });

test('Doc 04 FR-20: a new line typed while the first reply of a chat is on its way stands alone in the box afterwards', async ({
    page,
}) => {
    await openInbox(page);
    const letCome = await savedReplyHeld(page);
    let answer = (): void => undefined;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    await page.route(REPLY_DOOR, async (route) => {
        await answered;
        await sentNow(route);
    });
    await clickRow(page, THREAD);
    await type(page, 'first');
    await page.getByTestId('composer-send').click();
    await letCome(); // there is none
    await input(page).fill('first\nsecond');
    await page.waitForTimeout(1_200); // saved like this
    answer();
    await expect(input(page)).toHaveValue('second');
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue('second');
    await input(page).fill('');
    await page.waitForTimeout(1_200);
});

test('Doc 04 FR-20: the agent is in Note when the saved reply comes - both halves are in the reply box when they switch back', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved half, note in between ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    let letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'typed at once');
    await page.getByTestId('mode-note').click();
    await letCome();
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(saved); // not written over
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toHaveValue(`${saved}\n\ntyped at once`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\ntyped at once`);

    // … also when a note was written and added in between.
    await input(page).fill(saved);
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    await openRow(page, OTHER_THREAD);
    await page.route('**/inbox/thread/*/note', sentNow);
    letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'and the rest');
    await page.waitForTimeout(1_000);
    await page.getByTestId('mode-note').click();
    await input(page).fill('a note in between');
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await page.getByTestId('mode-reply').click();
    await letCome();
    await expect(input(page)).toHaveValue(`${saved}\n\nand the rest`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\nand the rest`);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a note switched to Reply and typed on does not write over the saved reply - they stand together', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const saved = `the saved reply behind the note ${RUN}`;
    await input(page).fill(saved);
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    await page.getByTestId('mode-note').click();
    await input(page).fill('begun as a note');
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(300);
    await input(page).press('End');
    await type(page, ', now more');
    const both = `${saved}\n\nbegun as a note, now more`;
    await expect(input(page)).toHaveValue(both);
    await expect.poll(() => savedDraft(page, conversation)).toBe(both);
    await clean(page, conversation);
});

test('Doc 04 FR-20: the saved reply could not be read and the send failed - the text is still there when the agent comes back', async ({
    page,
}) => {
    await openInbox(page);
    const text = `not read, not sent, not lost ${RUN}`;
    await page.route('**/inbox/thread/*/draft', (route) =>
        route.request().method() === 'GET' ? problem(route, 500, 'server_error') : route.fallback(),
    );
    await page.route(REPLY_DOOR, (route) => problem(route, 503, 'server_error'));
    const conversation = await openRow(page, THREAD);
    await input(page).fill(text);
    await page.getByTestId('composer-send').click();
    await page.getByTestId('mode-note').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await page.getByTestId('mode-reply').click();
    await openRow(page, OTHER_THREAD);
    await page.unroute('**/inbox/thread/*/draft');
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(text);
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await clean(page, conversation);
});

test('Doc 04 T-03: the same words typed anew before the saved reply has come are a new reply, with a key of its own', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const keys: string[] = [];
    let good = false;
    await page.route(REPLY_DOOR, (route) => {
        keys.push((route.request().postDataJSON() as { idempotency_key: string }).idempotency_key);
        return good ? sentNow(route) : route.fulfill({ status: 504, body: '' });
    });
    const text = `the same words ${RUN}`;
    await input(page).fill(text);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    // It had arrived: the server keeps no draft of it.
    await openRow(page, OTHER_THREAD);
    await savedElsewhere(page, conversation, '');
    await page.reload();
    await dismissCoachMarks(page);
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, text);
    await clickRow(page, OTHER_THREAD);
    await letCome();
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(text);
    good = true;
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    expect(new Set(keys).size).toBe(2);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a reply that was looked at in Note before the saved one was known is saved all the same', async ({
    page,
}) => {
    await openInbox(page);
    const text = `typed, a look into Note, back ${RUN}`;
    const letCome = await savedReplyHeld(page);
    const conversation = page.waitForRequest((one) => DRAFT.test(new URL(one.url()).pathname));
    await clickRow(page, THREAD);
    await type(page, text);
    await page.getByTestId('mode-note').click();
    await letCome(); // there is none
    await page.waitForTimeout(500);
    await page.getByTestId('mode-reply').click();
    const id = new URL((await conversation).url()).pathname.split('/')[3] ?? '';
    await expect.poll(() => savedDraft(page, id)).toBe(text);
    await clean(page, id);
});

test('N-04: a text begun in Reply and added as a note never becomes a reply draft, and the beginning of a sent reply does not come back', async ({
    page,
}) => {
    await openInbox(page);
    const asked = draftsAsked(page);
    await page.route('**/inbox/thread/*/note', sentNow);
    await page.route(REPLY_DOOR, sentNow);
    let letCome = await savedReplyHeld(page);
    const secret = `INTERNAL begun in the wrong box ${RUN}`;
    await clickRow(page, THREAD);
    await type(page, secret);
    await page.getByTestId('mode-note').click();
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await letCome();
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_200);
    await expect(input(page)).toHaveValue('');
    await openRow(page, OTHER_THREAD);
    await page.waitForTimeout(500);
    expect(asked.filter((one) => one?.includes('INTERNAL'))).toEqual([]);

    // Begun as a reply, typed on in Note, sent as a reply.
    letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'one half');
    await page.getByTestId('mode-note').click();
    await input(page).press('End');
    await type(page, ' and the other');
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('composer-send').click();
    await letCome();
    await page.waitForTimeout(1_200);
    await expect(input(page)).toHaveValue('');
});

test('Doc 04 EC-06: a corrected reply is not joined with the version it replaces, also when the page asks twice for the saved one', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [wrong, right] = [`Helo, your ticket ${RUN}`, `Hello, your ticket ${RUN}`];
    await input(page).fill(wrong);
    await expect.poll(() => savedDraft(page, conversation)).toBe(wrong);
    const cutOver = await draftSavesCut(page);
    await input(page).fill(right);
    await page.waitForTimeout(1_200);
    await openRow(page, OTHER_THREAD);
    await cutOver();
    let questions = 0;
    await page.route('**/inbox/thread/*/draft', (route) => {
        if (route.request().method() !== 'GET') return route.fallback();
        questions += 1;
        return questions === 1 ? problem(route, 500, 'server_error') : route.fallback();
    });
    await openRow(page, THREAD);
    await expect.poll(() => savedDraft(page, conversation)).toBe(right);
    await expect(input(page)).toHaveValue(right);
    await clean(page, conversation);
});

test('Doc 04 FR-20: words typed below a kept reply stand there once, also after a look into Note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const kept = `kept, its save failed ${RUN}`;
    const cutOver = await draftSavesCut(page);
    await input(page).fill(kept);
    await page.waitForTimeout(1_200);
    await openRow(page, OTHER_THREAD);
    await cutOver();
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'typed below');
    await page.getByTestId('mode-note').click();
    await page.getByTestId('mode-reply').click();
    await letCome();
    await expect(input(page)).toHaveValue(`${kept}\n\ntyped below`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${kept}\n\ntyped below`);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a send never names a saved reply that the agent has not seen as its old draft', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `saved and not seen yet ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const named: unknown[] = [];
    await page.route(REPLY_DOOR, (route) => {
        named.push((route.request().postDataJSON() as { stale_draft: unknown }).stale_draft);
        return sentNow(route);
    });
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'a quick answer');
    await page.getByTestId('mode-note').click();
    await letCome();
    await page.waitForTimeout(500);
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('composer-send').click();
    await expect.poll(() => named).toEqual([null]);
    await expect(input(page)).toHaveValue(saved); // it was waiting behind the quick answer
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clean(page, conversation);
});

test('Doc 04 FR-20: a kept reply put back from an empty note box does not write over the saved reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [kept, saved] = [`waits for a decision ${RUN}`, `another reply, saved ${RUN}`];
    let answer = (): void => undefined;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    await page.route(REPLY_DOOR, async (route) => {
        await answered;
        await problem(route, 409, 'reopen_confirmation_required');
    });
    await input(page).fill(kept);
    await page.getByTestId('composer-send').click();
    await input(page).fill(saved);
    answer();
    await expect(page.getByTestId('held-send-dialog')).toBeVisible();
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    await page.getByTestId('held-send-later').click();
    await page.getByTestId('mode-note').click();
    await input(page).fill('');
    await page.getByTestId('held-send-decide').click();
    await page.getByTestId('held-send-restore').click();
    await inReplyMode(page);
    await expect(input(page)).toHaveValue(`${saved}\n\n${kept}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\n${kept}`);
    await clean(page, conversation);
});

test('N-04: a half-written note, switched to Reply by mistake and straight back, is never saved as a reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const saved = `Hello there ${RUN}`;
    await input(page).fill(saved);
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    await page.getByTestId('mode-note').click();
    await input(page).press('End');
    await type(page, ' INTERNAL: is this fraud?');
    await openRow(page, OTHER_THREAD);
    await clickRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(`${saved} INTERNAL: is this fraud?`);
    const asked = draftsAsked(page);
    const read = page.waitForResponse((one) => DRAFT.test(new URL(one.url()).pathname));
    await page.getByTestId('mode-reply').click();
    await read;
    await page.waitForTimeout(200); // faster than the page saves (0.8 s)
    await page.getByTestId('mode-note').click();
    await openRow(page, OTHER_THREAD);
    await page.waitForTimeout(1_200);
    expect(asked.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clickRow(page, THREAD);
    await inNoteMode(page);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 T-03: nothing is joined to a reply that may have arrived - sent again it is the same reply, and then the saved one comes', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved one waits ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const keys: string[] = [];
    await page.route(REPLY_DOOR, (route) => {
        keys.push((route.request().postDataJSON() as { idempotency_key: string }).idempotency_key);
        return keys.length === 1 ? route.fulfill({ status: 504, body: '' }) : sentNow(route);
    });
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'may have arrived');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await letCome();
    await page.waitForTimeout(1_500);
    await expect(input(page)).toHaveValue('may have arrived');
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue(saved);
    expect(keys).toHaveLength(2);
    expect(new Set(keys).size).toBe(1);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clean(page, conversation);
});

for (const [what, later] of [
    ['has gone on with it', ' - and more'],
    ['has sent it', null],
] as const) {
    test(`Doc 04 EC-06: a reply is only looked at in Note while the other tab ${what} - back in Reply the box shows what that tab left`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `looked at in Note ${RUN}`;
        const saves = page.waitForRequest((one) => one.method() === 'PATCH');
        await input(page).fill(text);
        const { queued_by: by } = (await saves).postDataJSON() as { queued_by: string };
        await expect.poll(() => savedDraft(page, conversation)).toBe(text);
        await page.waitForTimeout(300);
        await page.getByTestId('mode-note').click();
        const now = later === null ? '' : text + later;
        await savedElsewhere(page, conversation, now);
        await page.evaluate(
            (news) => {
                new BroadcastChannel('inbox-draft-sync').postMessage(news);
            },
            { conversationId: conversation, by, body: now },
        );
        await page.waitForTimeout(300);
        await expect(input(page)).toHaveValue(text); // nothing happens in a note box
        await page.getByTestId('mode-reply').click();
        await expect(input(page)).toHaveValue(now);
        await page.waitForTimeout(1_200);
        await expect(input(page)).toHaveValue(now);
        expect((await savedDraft(page, conversation)) ?? '').toBe(now);
        await clean(page, conversation);
    });
}

test('Doc 04 FR-20: a saved reply that is corrected while the box is in Note replaces its old version, it does not stand below it', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const wrong = `Helo there, your ticket ${RUN}`;
    await input(page).fill(wrong);
    await expect.poll(() => savedDraft(page, conversation)).toBe(wrong);
    await page.getByTestId('mode-note').click();
    await input(page).press('Home');
    for (let i = 0; i < 3; i += 1) await input(page).press('ArrowRight');
    await type(page, 'l');
    await page.getByTestId('mode-reply').click();
    await input(page).press('End');
    await type(page, '!');
    const right = `Hello there, your ticket ${RUN}!`;
    await expect.poll(() => savedDraft(page, conversation)).toBe(right);
    await expect(input(page)).toHaveValue(right);
    await clean(page, conversation);
});

test('Doc 04 T-03: a reply that may have arrived is not joined to the saved one, also after a note was written in between', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved one waits ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const keys: string[] = [];
    await page.route(REPLY_DOOR, (route) => {
        keys.push((route.request().postDataJSON() as { idempotency_key: string }).idempotency_key);
        return keys.length === 1 ? route.fulfill({ status: 504, body: '' }) : sentNow(route);
    });
    await page.route('**/inbox/thread/*/note', sentNow);
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'may have arrived');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await letCome();
    await page.waitForTimeout(1_500);
    await page.getByTestId('mode-note').click();
    await input(page).fill('');
    await type(page, 'a note in between');
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toHaveValue('may have arrived');
    await page.waitForTimeout(1_200);
    await expect(input(page)).toHaveValue('may have arrived');
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue(saved);
    expect(keys).toHaveLength(2);
    expect(new Set(keys).size).toBe(1);
    await clean(page, conversation);
});

for (const [what, told] of [
    ['sent, and that was not told', ' - and more'],
    ['taken back', ''],
] as const) {
    test(`Doc 04 EC-06: words the other tab wrote and has ${what}, do not come into this box after a look into Note`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `the words of two tabs ${RUN}`;
        const saves = page.waitForRequest((one) => one.method() === 'PATCH');
        await input(page).fill(text);
        const { queued_by: by } = (await saves).postDataJSON() as { queued_by: string };
        await expect.poll(() => savedDraft(page, conversation)).toBe(text);
        await page.waitForTimeout(300);
        await page.getByTestId('mode-note').click();
        const news = (body: string): Promise<void> =>
            page.evaluate(
                (one) => {
                    new BroadcastChannel('inbox-draft-sync').postMessage(one);
                },
                { conversationId: conversation, by, body },
            );
        await news(`${text} - and more`);
        // What the server holds in the end: nothing after a send, the first words after an undo.
        const now = told === '' ? text : '';
        await savedElsewhere(page, conversation, now);
        if (told === '') await news(text);
        await page.waitForTimeout(300);
        await page.getByTestId('mode-reply').click();
        await page.waitForTimeout(1_500);
        await expect(input(page)).toHaveValue(now);
        expect((await savedDraft(page, conversation)) ?? '').toBe(now);
        await clean(page, conversation);
    });
}

test('Doc 07 FR-22: a letter typed and taken back before the saved reply came does not hide that reply after a look into Note', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `shown after Note ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'x');
    await input(page).press('Backspace');
    await page.getByTestId('mode-note').click();
    await letCome();
    await page.waitForTimeout(1_300);
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toHaveValue(saved);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clean(page, conversation);
});

/** Who writes here (the page says it with each save). */
let writer = '';
/** The other tab of the same person tells what it has saved. */
async function toldElsewhere(page: Page, conversation: string, body: string): Promise<void> {
    await page.evaluate(
        (one) => {
            new BroadcastChannel('inbox-draft-sync').postMessage(one);
        },
        { conversationId: conversation, by: writer, body },
    );
}
async function saveAsWriter(page: Page, conversation: string, text: string): Promise<void> {
    const saves = page.waitForRequest((one) => one.method() === 'PATCH');
    await input(page).fill(text);
    writer = ((await saves).postDataJSON() as { queued_by: string }).queued_by;
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await page.waitForTimeout(300);
}

test('Doc 04 T-03: a reply the other tab has sent cannot be sent from here again, also while the server has not answered what it holds', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `sent from the other tab ${RUN}`;
    await saveAsWriter(page, conversation, text);
    await page.getByTestId('mode-note').click();
    await savedElsewhere(page, conversation, '');
    await toldElsewhere(page, conversation, '');
    await page.waitForTimeout(300);
    const asked = draftsAsked(page);
    // The question what the server holds has no answer.
    const cut = (route: Route): Promise<void> =>
        route.request().method() === 'GET' ? route.abort() : route.fallback();
    await page.route('**/inbox/thread/*/draft', cut);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue('');
    const sent: string[] = [];
    await page.route(REPLY_DOOR, (route) => {
        sent.push(route.request().url());
        return route.abort();
    });
    await page.getByTestId('composer-send').click();
    await page.waitForTimeout(500);
    expect(sent).toEqual([]);
    await page.unroute('**/inbox/thread/*/draft', cut);
    await openRow(page, OTHER_THREAD);
    await page.waitForTimeout(1_000);
    expect(asked.filter((one) => one !== null)).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();
    await openRow(page, THREAD);
    await clean(page, conversation);
});

test('Doc 04 EC-06: a note sent as a reply without success does not write over the reply that the other tab saved meanwhile', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    await saveAsWriter(page, conversation, 'who writes');
    await clean(page, conversation);
    const [text, other] = [`sent from Note ${RUN}`, `saved in the other tab ${RUN}`];
    await page.getByTestId('mode-note').click();
    await input(page).fill(text);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_000);
    await savedElsewhere(page, conversation, other);
    await toldElsewhere(page, conversation, other);
    await page.waitForTimeout(300);
    await page.route(REPLY_DOOR, (route) => route.fulfill({ status: 504, body: '' }));
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await page.waitForTimeout(1_500);
    // It may have arrived: nothing is joined to it, and the other reply is still there.
    await expect(input(page)).toHaveValue(text);
    expect(await savedDraft(page, conversation)).toBe(other);
    await page.unroute(REPLY_DOOR);
    await page.route(REPLY_DOOR, sentNow);
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue(other);
    await clean(page, conversation);
});

test('Doc 04 T-03: a kept reply that may have arrived is not joined to the saved one when the agent leaves before it is back in the box', async ({
    page,
}) => {
    await openInbox(page);
    const saved = `the saved one stays alone ${RUN}`;
    const conversation = await leaveSaved(page, saved);
    await page.route(REPLY_DOOR, (route) => route.fulfill({ status: 504, body: '' }));
    await page.route('**/inbox/thread/*/note', sentNow);
    const letCome = await savedReplyHeld(page);
    await clickRow(page, THREAD);
    await type(page, 'perhaps arrived');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await letCome();
    await page.waitForTimeout(1_500);
    await page.getByTestId('mode-note').click();
    await input(page).fill('');
    await type(page, 'a note in between');
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue('');
    const letComeAgain = await savedReplyHeld(page);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(200);
    await clickRow(page, OTHER_THREAD);
    await letComeAgain();
    await page.waitForTimeout(1_500);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('perhaps arrived');
    await page.unroute(REPLY_DOOR);
    await page.route(REPLY_DOOR, sentNow);
    await page.getByTestId('composer-send').click();
    await expect(input(page)).toHaveValue(saved);
    await clean(page, conversation);
});

test('N-04 / Doc 07 FS-05: a note that stands in the reply box by the switch alone is a note after the page rebuilds itself', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL while the page rebuilds ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    const asked = draftsAsked(page);
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(500);
    await page.evaluate(() => (window as unknown as Seam).__inboxOffline.recover());
    await expect(page.getByTestId('store-rebuilt-banner')).toBeVisible();
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(note);
    await page.waitForTimeout(1_500);
    expect(asked.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 FR-20: a note that was begun in front of the saved reply, and is added after a look into Reply, does not take that reply away', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const saved = `Dear customer, still to be sent ${RUN}`;
    await input(page).fill(saved);
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    await page.getByTestId('mode-note').click();
    await input(page).press('Home');
    await type(page, 'INTERNAL: ');
    let answer = (): void => undefined;
    const added = new Promise<void>((resolve) => (answer = resolve));
    await page.route('**/inbox/thread/*/note', async (route) => {
        await added;
        await sentNow(route);
    });
    await page.getByTestId('composer-send').click();
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(300);
    answer();
    await expect(input(page)).toHaveValue(saved);
    await page.waitForTimeout(1_500);
    await expect(input(page)).toHaveValue(saved);
    expect(await savedDraft(page, conversation)).toBe(saved);

    // The same when the agent empties the box by hand.
    await page.getByTestId('mode-note').click();
    await input(page).press('Home');
    await type(page, 'INTERNAL: ');
    await page.getByTestId('mode-reply').click();
    await input(page).fill('');
    await expect(input(page)).toHaveValue(saved);
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(saved);
    await clean(page, conversation);
});

test('Doc 06 EC-08 / Doc 04 FR-20: "Cancel" under the reopen question - a reply that was begun in Note is saved too', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const older = `the older saved reply ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 409, 'reopen_confirmation_required'));
    for (const before of [null, older]) {
        if (before !== null) {
            await input(page).fill(before);
            await expect.poll(() => savedDraft(page, conversation)).toBe(before);
        }
        const text = `Begun in Note, sent as a reply${before === null ? '' : ', twice'} ${RUN}`;
        await page.getByTestId('mode-note').click();
        await input(page).fill(text);
        await page.getByTestId('mode-reply').click();
        await page.waitForTimeout(300);
        await page.getByTestId('composer-send').click();
        await expect(page.getByTestId('reopen-dialog')).toBeVisible();
        await page.waitForTimeout(1_000);
        // Under the question another saved reply is not replaced yet.
        if (before !== null) expect(await savedDraft(page, conversation)).toBe(before);
        await page.getByTestId('reopen-cancel').click();
        await expect.poll(() => savedDraft(page, conversation)).toBe(text);
        await expect(input(page)).toHaveValue(text);
    }
    await clean(page, conversation);
});

for (const [what, late] of [
    ['on its way', true],
    ['without an answer', false],
] as const) {
    test(`Doc 06 EC-08 / Doc 04 FR-20: "Cancel" while the confirmed reply is ${what} does not take the other saved reply away`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const older = `the older reply waits ${RUN}`;
        await input(page).fill(older);
        await expect.poll(() => savedDraft(page, conversation)).toBe(older);
        let answer = (): void => undefined;
        const confirmed = new Promise<void>((resolve) => (answer = resolve));
        const keys: string[] = [];
        await page.route(REPLY_DOOR, async (route) => {
            const sent = route.request().postDataJSON() as {
                confirm_reopen?: boolean;
                idempotency_key: string;
            };
            if (sent.confirm_reopen !== true && keys.length === 0) {
                return problem(route, 409, 'reopen_confirmation_required');
            }
            keys.push(sent.idempotency_key);
            if (!late && keys.length === 1) return route.fulfill({ status: 504, body: '' });
            if (late) await confirmed;
            return sentNow(route);
        });
        const text = `Begun in Note, confirmed ${what} ${RUN}`;
        await page.getByTestId('mode-note').click();
        await input(page).fill(text);
        await page.getByTestId('mode-reply').click();
        await page.waitForTimeout(300);
        await page.getByTestId('composer-send').click();
        await page.getByTestId('reopen-confirm').click();
        await expect.poll(() => keys.length).toBe(1);
        await page.waitForTimeout(300);
        await page.getByTestId('reopen-cancel').click();
        await page.waitForTimeout(1_200);
        expect(await savedDraft(page, conversation)).toBe(older);
        if (late) {
            answer();
        } else {
            await expect(input(page)).toHaveValue(text);
            await page.getByTestId('composer-send').click();
            await expect.poll(() => keys.length).toBe(2);
            expect(new Set(keys).size).toBe(1); // the same send
        }
        await expect(input(page)).toHaveValue(older);
        await page.waitForTimeout(1_200);
        expect(await savedDraft(page, conversation)).toBe(older);
        await clean(page, conversation);
    });
}

test('Doc 04 T-03: a reply begun in Note, sent by the other tab after the reopen question, cannot be sent from here again', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    await saveAsWriter(page, conversation, 'who writes');
    await clean(page, conversation);
    await page.route(REPLY_DOOR, (route) => problem(route, 409, 'reopen_confirmation_required'));
    const text = `begun in Note, two tabs ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(text);
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('reopen-dialog')).toBeVisible();
    await page.getByTestId('reopen-cancel').click();
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    await page.waitForTimeout(300);
    await page.getByTestId('mode-note').click();
    await savedElsewhere(page, conversation, '');
    await toldElsewhere(page, conversation, '');
    await page.waitForTimeout(300);
    await page.getByTestId('mode-reply').click();
    await expect(input(page)).toHaveValue('');
    await page.waitForTimeout(1_000);
    expect(await savedDraft(page, conversation)).toBeNull();
    await clean(page, conversation);
});

test('N-04: a kept reply is not put into the box to a text that is a note until the switch', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, note] = [`a reply that waits ${RUN}`, `INTERNAL beside a waiting reply ${RUN}`];
    let answer = (): void => undefined;
    const first = new Promise<void>((resolve) => (answer = resolve));
    await page.route(REPLY_DOOR, async (route) => {
        await first;
        await problem(route, 409, 'reopen_confirmation_required');
    });
    await input(page).fill(reply);
    await page.getByTestId('composer-send').click();
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    answer();
    await expect(page.getByTestId('held-send-dialog')).toBeVisible();
    await page.getByTestId('held-send-later').click();
    const asked = draftsAsked(page);
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('held-send-decide').click();
    await expect(page.getByTestId('held-send-wrong-mode')).toBeVisible();
    await expect(page.getByTestId('held-send-restore')).toBeDisabled();
    await expect(input(page)).toHaveValue(note);
    await page.waitForTimeout(1_200);
    expect(asked.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    await page.getByTestId('held-send-discard').click();
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 07 BR-01: a text that failed as a note stays in the box when the other tab has changed the reply meanwhile', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [text, other] = [`looked at, then a note ${RUN}`, `written in the other tab ${RUN}`];
    await saveAsWriter(page, conversation, text);
    await page.getByTestId('mode-note').click();
    await savedElsewhere(page, conversation, other);
    await toldElsewhere(page, conversation, other);
    await page.waitForTimeout(300);
    await page.route('**/inbox/thread/*/note', (route) => problem(route, 503, 'server_error'));
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await page.getByTestId('mode-reply').click();
    await page.waitForTimeout(1_500);
    await expect(input(page)).toHaveValue(text);
    expect(await savedDraft(page, conversation)).toBe(other);
    await input(page).fill('');
    await expect(input(page)).toHaveValue(other);
    await clean(page, conversation);
});

// ── (m) a reply on its way, and its last save is behind it ───────────────────

for (const then of ['reply', 'note'] as const) {
    test(`Doc 04 FR-20: a sent reply is not a draft any more, also when its last save arrives after it (the box is a ${then} box by then)`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `sent, its save comes late, ${then} ${RUN}`;
        let store = (): void => undefined;
        const stored = new Promise<void>((resolve) => (store = resolve));
        let onItsWay = false;
        await page.route('**/inbox/thread/*/draft', async (route) => {
            if (route.request().method() === 'PATCH' && !onItsWay) {
                onItsWay = true;
                await stored;
            }
            await route.fallback();
        });
        await input(page).fill(text);
        await expect.poll(() => onItsWay).toBe(true);
        const answered = page.waitForResponse((one) => one.url().endsWith('/reply'));
        await page.getByTestId('composer-send').click();
        await page.getByTestId(`mode-${then}`).click();
        expect((await answered).status()).toBe(201);
        await expect(input(page)).toHaveValue('');
        await page.waitForTimeout(1_200);
        store();
        await page.waitForTimeout(1_200);
        expect(await savedDraft(page, conversation)).toBeNull();
        await page.getByTestId('mode-reply').click();
        await page.waitForTimeout(500);
        await expect(input(page)).toHaveValue('');
        await clean(page, conversation);
    });
}
