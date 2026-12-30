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
    await input(page).fill('x');
    await input(page).fill('');
    await expect.poll(() => savedDraft(page, conversation)).toBeNull();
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

test('Doc 04 FR-20: a text begun in Note and switched to Reply is a draft like any other reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `begun as a note, now a reply ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(text);
    await page.getByTestId('mode-reply').click();
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);

    // Also when the agent leaves before the page has saved it.
    const next = `${text} - and left at once`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(next);
    await page.getByTestId('mode-reply').click();
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inReplyMode(page);
    await expect(input(page)).toHaveValue(next);
    await expect.poll(() => savedDraft(page, conversation)).toBe(next);
    await clean(page, conversation);
});

test('N-04: switched to Reply by mistake and back to Note - no customer-reply draft of the note stays', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const note = `INTERNAL, never a reply ${RUN}`;
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await page.getByTestId('mode-reply').click();
    await expect.poll(() => savedDraft(page, conversation)).toBe(note);
    await page.getByTestId('mode-note').click();
    await expect.poll(() => savedDraft(page, conversation)).toBeNull();

    // … and at once: nothing is saved in the first place.
    const asked = draftsAsked(page);
    await page.getByTestId('mode-reply').click();
    await page.getByTestId('mode-note').click();
    await page.waitForTimeout(1_200); // longer than the page waits before it saves a draft
    expect(asked).toEqual([]);
    await input(page).fill('');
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
    await input(page).fill(`the reply behind it ${RUN}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`the reply behind it ${RUN}`);
    await page.getByTestId('mode-note').click();
    await input(page).fill(note);
    await page.getByTestId('mode-reply').click();
    await page.evaluate((conversationId) => {
        new BroadcastChannel('inbox-draft-sync').postMessage({
            conversationId,
            body: 'from tab 2',
        });
    }, conversation);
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
