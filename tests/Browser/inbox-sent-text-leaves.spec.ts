import { expect, type Page, type Route, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';
import { artisan } from './support/sms-screens';

/*
 * Doc 04 FR-20 / T-03, Doc 07 FR-17 / FR-22 / EC-03 — A SENT REPLY IS GONE FROM EVERY PLACE THAT
 * HELD IT: the box, the saved draft, this tab's memory, the other tab. What the agent wrote
 * besides it stays, as the reply or the note it was.
 */

const RUN = Date.now().toString(36);
const THREAD = 'Fixture Filler 7';
const OTHER_THREAD = '#4801';
const DRAFT = /^\/inbox\/thread\/[^/]+\/draft$/;
const REPLY_DOOR = '**/inbox/thread/*/reply';

/**
 * A chat of its own: these tests send so many replies that they would push the seeded messages, which
 * other files look for, off the first page of a shared one. It is the agent's while they run, through
 * the program's own door, and nobody's again after them.
 */
function ownChat(mine: boolean): void {
    artisan(
        'tinker',
        '--execute',
        `$row = DB::connection("pgsql_platform")->table("tickets")
             ->join("customers", "customers.id", "=", "tickets.customer_id")
             ->where("customers.display_name", "${THREAD}")->first(["tickets.id", "tickets.tenant_id"]);
         app(App\\Support\\Tenancy\\TenantContext::class)->bind($row->tenant_id, App\\Support\\Tenancy\\ResolutionSource::Console);
         app(App\\Support\\Tenancy\\RlsSession::class)->set($row->tenant_id);
         $agent = App\\Models\\User::query()->where("email", "agent@fixture.example")->firstOrFail();
         $ticket = App\\Models\\Ticket::query()->findOrFail($row->id);
         $doors = app(App\\Domain\\Tickets\\Assignment\\AssignTicket::class);
         if (${mine ? '$ticket->assignee_id === null' : 'false'}) { $doors->assign($ticket, $agent, $agent); }
         if (${mine ? 'false' : '$ticket->assignee_id !== null'}) { $doors->unassign($ticket, $agent); }
         app(App\\Domain\\Inbox\\ReadModels\\ListProjector::class)->recomputeTicket($row->id);`,
    );
}
test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    ownChat(true);
});
test.afterAll(() => ownChat(false));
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

const problem = (route: Route, status: number, code: string): Promise<void> =>
    route.fulfill({
        status,
        contentType: 'application/problem+json',
        body: JSON.stringify({ type: 'about:blank', title: 'later', status, code }),
    });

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

for (const there of [false, true]) {
    test(`Doc 04 T-03: the answer comes when the reply box is back after a look into Note - only the new line stays (the server ${there ? 'has' : 'does not have'} the reply yet)`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const mark = `13 ${there} ${RUN}`;
        const [reply, thanks] = [`Your code is ${mark}`, `thanks for ${mark}`];
        let answer = (): void => undefined;
        const held = new Promise<void>((resolve) => (answer = resolve));
        let sends = 0;
        await page.route(REPLY_DOOR, async (route) => {
            sends += 1;
            if (!there) await held;
            const response = await route.fetch();
            await held;
            await route.fulfill({ response });
        });
        await input(page).fill(reply);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => sends).toBe(1);
        await input(page).fill(`${reply}\n${thanks}`);
        await page.waitForTimeout(1_200);
        await mode(page, 'note');
        await input(page).fill(`INTERNAL ${mark}`);
        await input(page).fill('');
        await mode(page, 'reply');
        await expect(input(page)).toHaveValue(there ? thanks : `${reply}\n${thanks}`);
        answer();
        await expect(input(page)).toHaveValue(thanks);
        await page.waitForTimeout(1_200);
        expect(await savedDraft(page, conversation)).toBe(thanks);
        await clean(page, conversation);
    });
}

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

// ── (g) what this tab keeps ──────────────────────────────────────────────────

test('Doc 07 SEC-03: a text kept under another sign-in is not put into the box', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    await mode(page, 'note');
    await input(page).fill(`INTERNAL of somebody else ${RUN}`);
    await openRow(page, OTHER_THREAD);
    const kept = await page.evaluate((id) => {
        type Kept = { leftTexts?: Record<string, { owner: string }> };
        type Root = {
            _vnode: {
                appContext: {
                    config: {
                        globalProperties: { $pinia: { state: { value: Record<string, Kept> } } };
                    };
                };
            };
        };
        const root = document.querySelector('#app') as unknown as Root;
        const stores = root._vnode.appContext.config.globalProperties.$pinia.state.value;
        const left = Object.values(stores).find((one) => one.leftTexts?.[id] !== undefined)
            ?.leftTexts?.[id];
        if (left === undefined) return false;
        left.owner = `${crypto.randomUUID()}|another sign-in`;
        return true;
    }, conversation);
    expect(kept).toBe(true);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');
    await page.waitForTimeout(800);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

test('Doc 04 FR-20 / Doc 07 FR-29: back online, a saved reply that could not be read before comes above the words typed meanwhile', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [saved, typed] = [`saved before ${RUN}`, `typed without it ${RUN}`];
    await input(page).fill(saved);
    await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
    const hook = (what: 'drop' | 'up'): Promise<void> =>
        page.evaluate((name) => {
            const offline = (
                window as unknown as {
                    __inboxOffline: {
                        setJitterMax: (ms: number) => void;
                        drop: () => void;
                        up: () => void;
                    };
                }
            ).__inboxOffline;
            offline.setJitterMax(0);
            offline[name]();
        }, what);
    await page.reload();
    const cut = (route: Route): Promise<void> => route.abort();
    await page.route('**/inbox/thread/*/draft', cut);
    await page.route('**/inbox/sync**', cut); // it does not come back by itself
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
    await hook('drop');
    await input(page).fill(typed);
    await page.waitForTimeout(1_500);
    await expect(input(page)).toHaveValue(typed);
    await page.unroute('**/inbox/thread/*/draft', cut);
    await page.unroute('**/inbox/sync**', cut);
    await hook('up');
    await expect(input(page)).toHaveValue(`${saved}\n\n${typed}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${saved}\n\n${typed}`);
    await clean(page, conversation);
});

// ── (h) every order of send, note, leave and return ──────────────────────────

test('Doc 04 FR-20: a letter typed in Note and taken back - the line below the sent reply is saved without that reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, thanks] = [`Your code is 21, ${RUN}`, `thanks for 21, ${RUN}`];
    const { sent, answer } = await answersHeld(page);
    await input(page).fill(reply);
    await press(page, sent);
    await input(page).fill(`${reply}\n${thanks}`);
    await page.waitForTimeout(1_200);
    await mode(page, 'note');
    await input(page).fill(`${reply}\n${thanks}x`);
    await input(page).fill(`${reply}\n${thanks}`);
    await mode(page, 'reply');
    await answer();
    await expect(input(page)).toHaveValue(thanks);
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBe(thanks);
    await mode(page, 'note');
    await input(page).fill(`INTERNAL 21 ${RUN}`);
    await input(page).fill('');
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue(thanks);
    await clean(page, conversation);
});

test('Doc 07 BR-01: a reply that fails while a note stands in the box goes on the waiting list, and what follows it stays', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, thanks] = [`Your code is 22, ${RUN}`, `thanks for 22, ${RUN}`];
    const bodies: string[] = [];
    let fail = (): void => undefined;
    const failed = new Promise<void>((resolve) => (fail = resolve));
    await page.route(REPLY_DOOR, async (route) => {
        bodies.push((route.request().postDataJSON() as { body: string }).body);
        if (bodies.length > 1) return route.fallback();
        await failed;
        await problem(route, 503, 'server_error');
    });
    await input(page).fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await input(page).fill(`${reply}\n${thanks}`);
    await mode(page, 'note');
    await input(page).fill(`INTERNAL 22 ${RUN}`);
    fail();
    await expect.poll(() => bodies, { timeout: 20_000 }).toEqual([reply, reply]);
    await expect(input(page)).toHaveValue(`INTERNAL 22 ${RUN}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(thanks);
    await input(page).fill('');
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue(thanks);
    await expect(page.locator('[data-message]', { hasText: reply })).toHaveCount(1);
    await clean(page, conversation);
});

for (const how of ['arrives', 'fails first'] as const) {
    for (const box of ['reply', 'a look into Note', 'note'] as const) {
        test(`Doc 04 T-03: the chat is left with a line below what is on its way (${box}, it ${how}) - only that line is there again`, async ({
            page,
        }) => {
            await openInbox(page);
            const conversation = await openRow(page, THREAD);
            const mark = `${box} ${how} ${RUN}`;
            const [first, below] = [`first ${mark}`, `below ${mark}`];
            const door = box === 'note' ? 'note' : 'reply';
            const bodies: string[] = [];
            let answer = (): void => undefined;
            const held = new Promise<void>((resolve) => (answer = resolve));
            await page.route(`**/inbox/thread/*/${door}`, async (route) => {
                bodies.push((route.request().postDataJSON() as { body: string }).body);
                if (bodies.length > 1) return route.fallback();
                await held;
                if (how === 'arrives') return route.fallback();
                await problem(route, 503, 'server_error');
            });
            await mode(page, door);
            await input(page).fill(first);
            await page.getByTestId('composer-send').click();
            await expect.poll(() => bodies.length).toBe(1);
            await input(page).fill(`${first}\n${below}`);
            await page.waitForTimeout(1_200);
            if (box === 'a look into Note') await mode(page, 'note');
            await openRow(page, OTHER_THREAD);
            answer();
            if (how === 'fails first') {
                await expect.poll(() => bodies, { timeout: 20_000 }).toEqual([first, first]);
            }
            await page.waitForTimeout(1_200);
            await openRow(page, THREAD);
            // (A reply that was only looked at in Note is a reply.)
            if (box === 'a look into Note') await mode(page, 'reply');
            await expect(input(page)).toHaveValue(below);
            await expect(page.locator('[data-message]', { hasText: first })).toHaveCount(1);
            await page.waitForTimeout(1_000);
            await expect(input(page)).toHaveValue(below);
            if (box === 'note') await input(page).fill('');
            expect(bodies.every((one) => one === first)).toBe(true);
            await clean(page, conversation);
        });
    }
}

for (const then of ['presses Note', 'leaves the chat'] as const) {
    for (const goesOn of ['', 'the server has the reply', 'the reply is still on its way']) {
        test(`Doc 07 EC-03: the other tab lets go of a sent reply also when the agent ${then} before the answer${goesOn === '' ? '' : `, and keeps the line below it (${goesOn})`}`, async ({
            page,
        }) => {
            await openInbox(page);
            const conversation = await openRow(page, THREAD);
            const other = await page.context().newPage();
            await other.setViewportSize({ width: 1440, height: 900 });
            await other.goto('/inbox');
            await openRow(other, THREAD);
            const [reply, below] = [`in both tabs ${then} ${RUN}`, `goes on ${then} ${RUN}`];
            await input(page).fill(reply);
            await expect(input(other)).toHaveValue(reply);
            let answer: () => unknown;
            if (goesOn === 'the reply is still on its way') {
                const way = await onItsWay(page, 'reply');
                await page.getByTestId('composer-send').click();
                await expect.poll(() => way.bodies.length).toBe(1);
                answer = () => way.answer();
            } else {
                const held = await answersHeld(page);
                await press(page, held.sent);
                answer = held.answer;
            }
            if (goesOn !== '') {
                await input(page).fill(`${reply}\n${below}`);
                // What the server has already, the other tab lets go of at once.
                await expect(input(other)).toHaveValue(
                    goesOn === 'the server has the reply' ? below : `${reply}\n${below}`,
                );
            }
            if (then === 'presses Note') await mode(page, 'note');
            else await openRow(page, OTHER_THREAD);
            await answer();
            await expect(input(other)).toHaveValue(goesOn !== '' ? below : '');
            await other.waitForTimeout(1_200);
            await expect(input(other)).toHaveValue(goesOn !== '' ? below : '');
            expect(await savedDraft(other, conversation)).toBe(goesOn !== '' ? below : null);
            await page.close();
            await clean(other, conversation);
        });
    }
}

test('Doc 07 EC-03: the last words before the chat is left reach the other tab', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await page.context().newPage();
    await other.setViewportSize({ width: 1440, height: 900 });
    await other.goto('/inbox');
    await openRow(other, THREAD);
    await input(page).fill(`half ${RUN}`);
    await expect(input(other)).toHaveValue(`half ${RUN}`);
    await input(page).fill(`half ${RUN}, and the end`);
    await openRow(page, OTHER_THREAD);
    await expect(input(other)).toHaveValue(`half ${RUN}, and the end`);
    await page.close();
    await clean(other, conversation);
});

test('Doc 04 T-03: a reply sent before the saved one was shown does not come back between the two when the chat is left', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [older, reply, below] = [`older ${RUN}`, `sent early ${RUN}`, `below it ${RUN}`];
    await input(page).fill(older);
    await expect.poll(() => savedDraft(page, conversation)).toBe(older);
    await page.reload();
    let show = (): void => undefined;
    const shown = new Promise<void>((resolve) => (show = resolve));
    const slow = async (route: Route): Promise<void> => {
        if (route.request().method() === 'GET') await shown;
        await route.fallback();
    };
    await page.route('**/inbox/thread/*/draft', slow);
    const { sent, answer } = await answersHeld(page);
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
    await input(page).fill(reply);
    await press(page, sent);
    show();
    await page.waitForTimeout(500);
    await input(page).fill(`${reply}\n${below}`);
    await openRow(page, OTHER_THREAD);
    await page.unroute('**/inbox/thread/*/draft', slow);
    await answer();
    await page.waitForTimeout(1_000);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(`${older}\n\n${below}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${older}\n\n${below}`);
    await clean(page, conversation);
});

test('N-04: a note that is in the reply box by the switch alone is no reply draft, also when an earlier note with its words is answered', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const drafts = draftsAsked(page);
    const note = `INTERNAL twice ${RUN}`;
    const { sent, answer } = await answersHeld(page, '**/inbox/thread/*/note');
    await mode(page, 'note');
    await input(page).fill(note);
    await press(page, sent);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await input(page).fill(note);
    await mode(page, 'reply');
    await answer();
    await page.waitForTimeout(1_200);
    expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();
    await clean(page, conversation);
});

for (const what of ['a deleted reply', 'a reply behind a note'] as const) {
    test(`Doc 07 FR-22: the save of ${what} fails while the box is in Note - it is as the agent left it all the same`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `${what} ${RUN}`;
        const cut = (route: Route): Promise<void> =>
            route.request().method() === 'PATCH' ? route.abort() : route.fallback();
        if (what === 'a deleted reply') {
            await input(page).fill(text);
            await expect.poll(() => savedDraft(page, conversation)).toBe(text);
            await page.route('**/inbox/thread/*/draft', cut);
            await input(page).fill('');
        } else {
            await page.route('**/inbox/thread/*/draft', cut);
            await input(page).fill(text);
        }
        await mode(page, 'note');
        await input(page).fill(`INTERNAL beside ${what} ${RUN}`);
        await page.waitForTimeout(1_200);
        await page.unroute('**/inbox/thread/*/draft', cut);
        await page.getByTestId('composer-send').click();
        await expect(input(page)).toHaveValue('');
        await mode(page, 'reply');
        await page.waitForTimeout(800);
        const wanted = what === 'a deleted reply' ? '' : text;
        await expect(input(page)).toHaveValue(wanted);
        await expect.poll(() => savedDraft(page, conversation)).toBe(wanted || null);
        await clean(page, conversation);
    });
}

// ── (i) the same, with the box that was left and the one that came after it ───

/** A send is on its way: nothing of it has reached the server until `answer` is called. */
async function onItsWay(
    page: Page,
    door: 'reply' | 'note',
): Promise<{ bodies: string[]; answer: (how?: 'fails') => void }> {
    const bodies: string[] = [];
    let go: (how?: 'fails') => void = () => undefined;
    const held = new Promise<'fails' | undefined>((resolve) => (go = resolve));
    await page.route(`**/inbox/thread/*/${door}`, async (route) => {
        bodies.push((route.request().postDataJSON() as { body: string }).body);
        if (bodies.length === 1 && (await held) === 'fails') {
            return problem(route, 503, 'server_error');
        }
        await route.fallback();
    });
    return { bodies, answer: (how) => go(how) };
}
/** Opened again; what the box shows is up to the test. */
async function secondPage(page: Page): Promise<Page> {
    const other = await page.context().newPage();
    await other.setViewportSize({ width: 1440, height: 900 });
    await other.goto('/inbox');
    await openRow(other, THREAD);
    return other;
}

for (const way of ['the whole reply', 'its saved half'] as const) {
    test(`Doc 04 T-03: left and opened again before the answer, the box shows ${way} - it leaves with the answer`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const reply = `Your order ${way} ${RUN} is ready`;
        const saved = way === 'the whole reply' ? reply : `Your order ${way}`;
        const { bodies, answer } = await onItsWay(page, 'reply');
        await input(page).fill(saved);
        await expect.poll(() => savedDraft(page, conversation)).toBe(saved);
        await input(page).fill(reply);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => bodies.length).toBe(1);
        await openRow(page, OTHER_THREAD);
        await openRow(page, THREAD);
        await expect(input(page)).toHaveValue(saved);
        if (way === 'the whole reply') await mode(page, 'note'); // only a look
        answer();
        await expect(input(page)).toHaveValue('');
        await mode(page, 'reply');
        await page.waitForTimeout(1_200);
        await expect(input(page)).toHaveValue('');
        expect(await savedDraft(page, conversation)).toBeNull();
        await clean(page, conversation);
    });
}

test('N-04: what is typed in Reply below a note that is on its way is saved without that note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const drafts = draftsAsked(page);
    const [note, reply] = [`INTERNAL on its way ${RUN}`, `for the customer ${RUN}`];
    const { bodies, answer } = await onItsWay(page, 'note');
    await mode(page, 'note');
    await input(page).fill(note);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue('');
    await input(page).fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await openRow(page, OTHER_THREAD);
    answer();
    await page.waitForTimeout(1_000);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(reply);
    expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    await clean(page, conversation);
});

test('N-04: what is typed in Note below a reply that is on its way stays a note without that reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, note] = [`goes to the customer ${RUN}`, `INTERNAL below it ${RUN}`];
    const { bodies, answer } = await onItsWay(page, 'reply');
    await input(page).fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await mode(page, 'note');
    await input(page).fill(`${reply}\n${note}`);
    await openRow(page, OTHER_THREAD);
    answer();
    await page.waitForTimeout(1_000);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(note);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 FR-20: the same words again below a reply on its way are not lost when the chat is left', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    for (const below of [`ok ${RUN}`, `ok ${RUN}\nthanks`]) {
        let answer = (): void => undefined;
        const held = new Promise<void>((resolve) => (answer = resolve));
        let sends = 0;
        const slow = async (route: Route): Promise<void> => {
            sends += 1;
            await held;
            await route.fallback();
        };
        await page.route(REPLY_DOOR, slow);
        await input(page).fill(`ok ${RUN}`);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => sends).toBe(1);
        await input(page).fill(`ok ${RUN}\n${below}`);
        await openRow(page, OTHER_THREAD);
        answer();
        await page.waitForTimeout(1_000);
        await openRow(page, THREAD);
        await expect(input(page)).toHaveValue(below);
        await page.unroute(REPLY_DOOR, slow);
        await clean(page, conversation);
    }
});

for (const late of [false, true]) {
    test(`Doc 07 FR-22: a reply that could not be ${late ? 'sent' : 'saved'} is kept when a note is typed over it`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const reply = `only in the box ${late} ${RUN}`;
        const cut = (route: Route): Promise<void> =>
            route.request().method() === 'PATCH' ? route.abort() : route.fallback();
        const { bodies, answer } = await onItsWay(page, 'reply');
        if (late) {
            await input(page).fill(reply);
            await page.getByTestId('composer-send').click();
            await expect.poll(() => bodies.length).toBe(1);
            await mode(page, 'note');
            answer('fails');
            await expect(page.getByTestId('send-failed-line')).toBeVisible();
        } else {
            await page.route('**/inbox/thread/*/draft', cut);
            const failed = page.waitForEvent('requestfailed', (one) =>
                DRAFT.test(new URL(one.url()).pathname),
            );
            await input(page).fill(reply);
            await failed;
            await page.unroute('**/inbox/thread/*/draft', cut);
            await mode(page, 'note');
        }
        await input(page).fill(`INTERNAL over it ${RUN}`);
        await input(page).fill('');
        await mode(page, 'reply');
        await expect(input(page)).toHaveValue(reply);
        await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
        await clean(page, conversation);
    });
}

test('Doc 07 EC-03: the other tab does not write into the line the agent types on after a sent reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const saves = draftsAsked(other);
    const [reply, next] = [`first line ${RUN}`, `next line ${RUN}`];
    await input(page).fill(reply);
    await expect(input(other)).toHaveValue(reply);
    const { bodies, answer } = await onItsWay(page, 'reply');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await input(page).fill(`${reply}\n${next}`);
    await expect(input(other)).toHaveValue(`${reply}\n${next}`);
    answer();
    await expect(input(page)).toHaveValue(next);
    await input(page).focus();
    await input(page).press('End');
    await page.keyboard.type(' and more and more and more and more', { delay: 60 });
    const whole = `${next} and more and more and more and more`;
    await expect(input(page)).toHaveValue(whole);
    await expect(input(other)).toHaveValue(whole);
    expect(saves).toEqual([]);
    expect(await savedDraft(page, conversation)).toBe(whole);
    await other.close();
    await clean(page, conversation);
});

test('Doc 07 EC-03: the send fails while the save of what stands below it is open - nothing is lost in the other tab', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const [reply, next] = [`not sent yet ${RUN}`, `below it ${RUN}`];
    await input(page).fill(reply);
    await expect(input(other)).toHaveValue(reply);
    const { bodies, answer } = await onItsWay(page, 'reply');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let held = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++held === 1) await stored;
        await route.fallback();
    });
    await input(page).fill(`${reply}\n${next}`);
    await expect.poll(() => held).toBe(1);
    answer('fails');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    store();
    await expect(input(other)).toHaveValue(`${reply}\n${next}`);
    await expect(input(page)).toHaveValue(`${reply}\n${next}`);
    expect(await savedDraft(page, conversation)).toBe(`${reply}\n${next}`);
    await other.close();
    await clean(page, conversation);
});

for (const half of ['Your order', 'Yuor odrer'] as const) {
    test(`Doc 07 EC-03: the other tab shows the half that was saved ("${half}") - it leaves with the sent reply`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        await input(page).fill(`${half} ${RUN}`);
        await expect(input(other)).toHaveValue(`${half} ${RUN}`);
        const { bodies, answer } = await onItsWay(page, 'reply');
        await input(page).fill(`Your order ${RUN} is ready`);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => bodies.length).toBe(1);
        await openRow(page, OTHER_THREAD);
        answer();
        await expect(input(other)).toHaveValue('');
        await openRow(other, OTHER_THREAD);
        await page.waitForTimeout(1_200);
        await openRow(page, THREAD);
        await expect(input(page)).toHaveValue('');
        expect(await savedDraft(page, conversation)).toBeNull();
        await other.close();
        await clean(page, conversation);
    });
}

for (const back of ['goes back to Reply', 'leaves the chat'] as const) {
    test(`Doc 07 EC-03: Note is pressed while the save is slow, the other tab sends the reply, the agent ${back} - it is no draft again`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const text = `slow save, ${back} ${RUN}`;
        let store = (): void => undefined;
        const stored = new Promise<void>((resolve) => (store = resolve));
        let held = 0;
        await page.route('**/inbox/thread/*/draft', async (route) => {
            if (route.request().method() === 'PATCH' && ++held === 1) await stored;
            await route.fallback();
        });
        await input(page).fill(text);
        await expect.poll(() => held).toBe(1);
        await mode(page, 'note');
        store();
        await expect(input(other)).toHaveValue(text);
        const answered = other.waitForResponse(REPLY_DOOR);
        await other.getByTestId('composer-send').click();
        await answered;
        await expect(input(other)).toHaveValue('');
        if (back === 'goes back to Reply') await mode(page, 'reply');
        else await openRow(page, OTHER_THREAD);
        await other.waitForTimeout(1_500);
        await expect(input(other)).toHaveValue('');
        expect(await savedDraft(other, conversation)).toBeNull();
        await page.close();
        await clean(other, conversation);
    });
}

test('Doc 07 FS-05: the page rebuilds itself while a note is on its way - the next note stands there once', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [note, next] = [`INTERNAL on its way ${RUN}`, `INTERNAL next ${RUN}`];
    const { bodies, answer } = await onItsWay(page, 'note');
    await mode(page, 'note');
    await input(page).fill(note);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await input(page).fill(`${note}\n${next}`);
    await page.evaluate(() =>
        (window as unknown as { __inboxOffline: { recover: () => void } }).__inboxOffline.recover(),
    );
    await page.waitForTimeout(1_000);
    answer();
    await expect(input(page)).toHaveValue(next);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 FR-20: a reply that arrived without an answer, sent again with its next line - nothing of it is a draft', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [first, next] = [`arrived ${RUN}`, `and more ${RUN}`];
    let lose = (): void => undefined;
    const lost = new Promise<void>((resolve) => (lose = resolve));
    let arrived = 0;
    let sends = 0;
    await page.route(REPLY_DOOR, async (route) => {
        if (++sends > 1) {
            const response = await route.fetch();
            arrived += 1;
            await page.waitForTimeout(1_500);
            return route.fulfill({ response }).catch(() => undefined);
        }
        await route.fetch();
        arrived += 1;
        await lost;
        await route.abort();
    });
    await input(page).fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => arrived).toBe(1);
    await input(page).fill(`${first}\n${next}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(next);
    lose();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(input(page)).toHaveValue(`${first}\n${next}`);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => arrived).toBe(2);
    await openRow(page, OTHER_THREAD);
    await page.waitForTimeout(2_000);
    expect(await savedDraft(page, conversation)).toBeNull();
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

// ── (j) what the answers of saves and sends may not do ───────────────────────

for (const then of ['typed on in Reply', 'sent', 'emptied'] as const) {
    test(`Doc 04 FR-20: the save of a reply is answered after a note was typed over it, and that note is ${then} - the reply is not lost`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const [reply, other] = [`I will check ${then} ${RUN}`, `${RUN} please wait`];
        let store = (): void => undefined;
        const stored = new Promise<void>((resolve) => (store = resolve));
        let held = 0;
        await page.route('**/inbox/thread/*/draft', async (route) => {
            if (route.request().method() === 'PATCH' && ++held === 1) await stored;
            await route.fallback();
        });
        await input(page).fill(reply);
        await expect.poll(() => held).toBe(1);
        await mode(page, 'note');
        await input(page).fill(then === 'emptied' ? '' : other);
        const saved = page.waitForResponse(
            (one) => one.request().method() === 'PATCH' && DRAFT.test(new URL(one.url()).pathname),
        );
        if (then === 'emptied') await mode(page, 'reply');
        store();
        await saved;
        await page.waitForTimeout(300);
        if (then !== 'emptied') await mode(page, 'reply');
        if (then === 'typed on in Reply') {
            await input(page).fill(`${other}.`);
            await expect(input(page)).toHaveValue(`${reply}\n\n${other}.`);
            await expect.poll(() => savedDraft(page, conversation)).toBe(`${reply}\n\n${other}.`);
        } else {
            if (then === 'sent') await page.getByTestId('composer-send').click();
            await expect(input(page)).toHaveValue(reply);
            await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
        }
        await clean(page, conversation);
    });
}

test('Doc 07 EC-03: the next reply stays in the other tab when it begins like the sent one', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const [reply, next] = [`Hello ${RUN}, one moment please`, `Hello ${RUN}`];
    await input(page).fill(reply);
    await expect(input(other)).toHaveValue(reply);
    const { bodies, answer } = await onItsWay(page, 'reply');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    await input(other).fill(next);
    await expect.poll(() => savedDraft(other, conversation)).toBe(next);
    answer();
    await other.waitForTimeout(1_500);
    await expect(input(other)).toHaveValue(next);
    await other.close();
    await openRow(page, THREAD);
    await clean(page, conversation);
});

for (const slow of [false, true]) {
    test(`Doc 07 EC-03: the next reply is begun in the other tab right after the first one was sent - it stays there, and is saved (the save of the emptied box ${slow ? 'arrives late' : 'takes its usual time'})`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const [first, next] = [`sent from here ${slow} ${RUN}`, `begun there ${slow} ${RUN}`];
        await input(page).fill(first);
        await expect(input(other)).toHaveValue(first);
        let store = (): void => undefined;
        const stored = new Promise<void>((resolve) => (store = resolve));
        if (!slow) store();
        const asked: (string | null)[] = [];
        await page.route('**/inbox/thread/*/draft', async (route) => {
            if (route.request().method() !== 'PATCH') return route.fallback();
            asked.push((route.request().postDataJSON() as { body: string | null }).body);
            await stored;
            await route.fallback();
        });
        await page.getByTestId('composer-send').click();
        await expect(input(other)).toHaveValue('');
        await input(other).click();
        await other.keyboard.type(next, { delay: slow ? 0 : 60 });
        await expect.poll(() => asked).toContain(null);
        if (slow) await expect.poll(() => savedDraft(other, conversation)).toBe(next);
        store();
        await other.waitForTimeout(1_500);
        await expect(input(other)).toHaveValue(next);
        await expect.poll(() => savedDraft(other, conversation)).toBe(next);
        await page.close();
        await clean(other, conversation);
    });
}

test('Doc 07 EC-03: the save of a chat that was left arrives after newer words were saved in the other tab - both are there, the older ones above', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let asked = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++asked === 1) await stored;
        await route.fallback();
    });
    const [older, newer] = [`the older words ${RUN}`, `the newer words ${RUN}`];
    await input(page).fill(older);
    await openRow(page, OTHER_THREAD);
    await expect.poll(() => asked).toBe(1);
    await input(other).fill(newer);
    await expect.poll(() => savedDraft(other, conversation)).toBe(newer);
    const answered = page.waitForResponse((one) => one.request().method() === 'PATCH');
    store();
    await answered;
    await expect(input(other)).toHaveValue(`${older}\n\n${newer}`);
    await expect.poll(() => savedDraft(other, conversation)).toBe(`${older}\n\n${newer}`);
    await page.close();
    await clean(other, conversation);
});

test('Doc 07 EC-03: a reply that is deleted by hand leaves the other tab too', async ({ page }) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const text = `deleted again ${RUN}`;
    await input(page).fill(text);
    await expect(input(other)).toHaveValue(text);
    await input(page).fill('');
    await expect(input(other)).toHaveValue('');
    await other.waitForTimeout(1_200);
    expect(await savedDraft(other, conversation)).toBeNull();
    await other.close();
    await clean(page, conversation);
});

test('Doc 07 EC-03: the save of a box that was left is answered late - the words in the other tab stay', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let arrived = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback();
        const response = await route.fetch();
        arrived += 1;
        await stored;
        await route.fulfill({ response });
    });
    await input(page).fill(`older ${RUN}`);
    await openRow(page, OTHER_THREAD);
    await expect.poll(() => arrived).toBe(1);
    await input(other).fill(`newer ${RUN}`);
    await expect.poll(() => savedDraft(other, conversation)).toContain(`newer ${RUN}`);
    const shown = await input(other).inputValue();
    store();
    await other.waitForTimeout(1_200);
    await expect(input(other)).toHaveValue(shown);
    await page.close();
    await clean(other, conversation);
});

test('Doc 07 BR-01: a reply fails after the chat was left, and a note there begins with the same words - the reply goes on the waiting list', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `Ok ${RUN}`;
    const { bodies, answer } = await onItsWay(page, 'reply');
    await input(page).fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await mode(page, 'note');
    await input(page).fill(`${reply}, he has paid`);
    answer('fails');
    await expect.poll(() => bodies, { timeout: 20_000 }).toEqual([reply, reply]);
    await expect(input(page)).toHaveValue(`${reply}, he has paid`);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 07 EC-03: a saved reply that failed while it was looked at in Note does not come back below the words of the other tab', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const reply = `failed and saved ${RUN}`;
    await input(page).fill(reply);
    await expect(input(other)).toHaveValue(reply);
    const { bodies, answer } = await onItsWay(page, 'reply');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await mode(page, 'note');
    answer('fails');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await input(other).fill(`${reply}, and more`);
    await expect.poll(() => savedDraft(other, conversation)).toBe(`${reply}, and more`);
    await input(page).fill('');
    await openRow(page, OTHER_THREAD);
    await other.waitForTimeout(1_200);
    await expect(input(other)).toHaveValue(`${reply}, and more`);
    expect(await savedDraft(other, conversation)).toBe(`${reply}, and more`);
    await page.close();
    await clean(other, conversation);
});

for (const begun of [false, true]) {
    test(`Doc 07 EC-03: the save of the last words is answered after the chat was left - the other tab has them (${begun ? 'and what was begun there' : 'nothing begun there'})`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const [half, whole] = [`refund ${RUN}`, `refund ${RUN}, it is on its way`];
        await input(page).fill(half);
        await expect(input(other)).toHaveValue(half);
        let store = (): void => undefined;
        const stored = new Promise<void>((resolve) => (store = resolve));
        let arrived = 0;
        await page.route('**/inbox/thread/*/draft', async (route) => {
            if (route.request().method() !== 'PATCH') return route.fallback();
            const response = await route.fetch();
            arrived += 1;
            await stored;
            await route.fulfill({ response });
        });
        await input(page).fill(whole);
        await openRow(page, OTHER_THREAD);
        await expect.poll(() => arrived).toBe(1);
        if (begun) await input(other).pressSequentially('!');
        store();
        if (begun) {
            // Nothing is taken from under the agent's hands, and nothing is saved over.
            await expect(input(other)).toHaveValue(`${whole}\n\n${half}!`);
            await expect.poll(() => savedDraft(other, conversation)).toBe(`${whole}\n\n${half}!`);
        } else {
            await expect(input(other)).toHaveValue(whole);
        }
        await page.close();
        await clean(other, conversation);
    });
}

test('Doc 07 EC-03: the half of a reply typed in one tab leaves it when the other tab finishes and sends the reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const half = `Hello ${RUN}`;
    await input(page).fill(half);
    await expect(input(other)).toHaveValue(half);
    // (Its next save, which says "nothing" to this tab too, comes only later.)
    let next = (): void => undefined;
    const later = new Promise<void>((resolve) => (next = resolve));
    await other.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH') await later;
        await route.fallback();
    });
    await input(other).fill(`${half}, your money is on the way`);
    await other.getByTestId('composer-send').click();
    await expect(input(other)).toHaveValue('');
    await expect(input(page)).toHaveValue('');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await page.waitForTimeout(1_200);
    await expect(input(page)).toHaveValue('');
    expect(await savedDraft(page, conversation)).toBeNull();
    next();
    await other.close();
    await clean(page, conversation);
});

test('Doc 07 BR-01: a reply fails after the chat was left, and its longer text is looked at in Note - the customer gets it once', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `Good day ${RUN}`;
    await input(page).fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    const { bodies, answer } = await onItsWay(page, 'reply');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input(page)).toHaveValue(reply);
    await input(page).fill(`${reply}, one moment`);
    await mode(page, 'note');
    answer('fails');
    await page.waitForTimeout(3_000);
    expect(bodies).toEqual([reply]);
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue(`${reply}, one moment`);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 04 FR-20: a corrected reply fails while the save of its older words is on its way - the corrected one is kept', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [right, wrong] = [`Refund ${RUN}`, `Refund ${RUN} today`];
    await input(page).fill(right);
    await expect.poll(() => savedDraft(page, conversation)).toBe(right);
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let held = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++held === 1) await stored;
        await route.fallback();
    });
    const { bodies, answer } = await onItsWay(page, 'reply');
    await input(page).fill(wrong);
    await expect.poll(() => held).toBe(1);
    await input(page).fill(right);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await mode(page, 'note');
    answer('fails');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    store();
    await expect.poll(() => savedDraft(page, conversation)).toBe(wrong);
    await input(page).fill(`${RUN} a note`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(right);
    await input(page).fill('');
    await mode(page, 'reply');
    await expect(input(page)).toHaveValue(right);
    await clean(page, conversation);
});

test('Doc 07 BR-01: a reply waits on the list after the chat was left, and the save of its words is answered then - the other tab does not get it', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const reply = `Your refund ${RUN}`;
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let arrived = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback();
        const response = await route.fetch();
        arrived += 1;
        await stored;
        await route.fulfill({ response });
    });
    const { bodies, answer } = await onItsWay(page, 'reply');
    await input(page).fill(reply);
    await expect.poll(() => arrived).toBe(1);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => bodies.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    answer('fails');
    await expect.poll(() => bodies.length, { timeout: 20_000 }).toBeGreaterThan(1);
    store();
    await other.waitForTimeout(1_500);
    await expect(input(other)).toHaveValue('');
    await page.close();
    await clean(other, conversation);
});

// ── (i) a reply, a note, and the box they share ─────────────────────────────

const replyBox = async (page: Page): Promise<string> => {
    await mode(page, 'reply');
    await page.waitForTimeout(500);
    return input(page).inputValue();
};
const pressSend = (page: Page) => page.getByTestId('composer-send').click();

for (const back of ['before', 'after'] as const) {
    test(`Doc 04 T-03: a reply is only looked at in Note, the chat is left, the other tab sends it ${back === 'after' ? 'and then' : 'after'} the agent is back - nothing of it stands here again`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const reply = `sent by the other tab ${back} ${RUN}`;
        await input(page).fill(reply);
        await expect(input(other)).toHaveValue(reply);
        await mode(page, 'note');
        await openRow(page, OTHER_THREAD);
        const sends = async (): Promise<void> => {
            await pressSend(other);
            await expect(input(other)).toHaveValue('');
        };
        if (back === 'after') await sends();
        await openRow(page, THREAD);
        if (back === 'before') await sends();
        await page.waitForTimeout(500);
        await mode(page, 'note');
        await page.waitForTimeout(500);
        await expect(input(page)).toHaveValue('');
        expect(await replyBox(page)).toBe('');
        await page.waitForTimeout(1_000);
        expect(await savedDraft(page, conversation)).toBeNull();
        await other.close();
        await clean(page, conversation);
    });
}

test('Doc 04 FR-20: a reply that is only looked at in Note when the chat is left is there again as a reply', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const reply = `looked at and left ${RUN}`;
    await input(page).fill(reply);
    await mode(page, 'note'); // (not saved yet)
    await openRow(page, OTHER_THREAD);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await openRow(page, THREAD);
    expect(await replyBox(page)).toBe(reply);
    await mode(page, 'note');
    await page.waitForTimeout(300);
    expect(await replyBox(page)).toBe(reply);
    await clean(page, conversation);
});

test('Doc 04 T-03: a saved reply lands above the words just typed - Send in that moment sends nothing, a moment later it sends both', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [half, typed] = [`saved earlier ${RUN}`, `typed just now ${RUN}`];
    await input(page).fill(half);
    await expect.poll(() => savedDraft(page, conversation)).toBe(half);
    await openRow(page, OTHER_THREAD);
    let land = (): void => undefined;
    const landing = new Promise<void>((resolve) => (land = resolve));
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'GET') await landing;
        await route.fallback();
    });
    const sent: string[] = [];
    page.on('request', (one) => {
        if (one.url().endsWith('/reply')) sent.push((one.postDataJSON() as { body: string }).body);
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(input(page)).toBeEditable();
    await input(page).fill(typed);
    const both = `${half}\n\n${typed}`;
    // Pressed from inside the page, as soon as the two stand there, and a little later.
    const pressed = page.evaluate(
        (whole) =>
            new Promise<number>((resolve) => {
                const at = (id: string) => document.querySelector(`[data-testid="${id}"]`);
                const look = setInterval(() => {
                    if ((at('composer-input') as HTMLTextAreaElement).value !== whole) return;
                    clearInterval(look);
                    const send = at('composer-send') as HTMLButtonElement;
                    send.click();
                    setTimeout(() => {
                        send.click();
                        resolve(2);
                    }, 300);
                }, 5);
            }),
        both,
    );
    land();
    expect(await pressed).toBe(2);
    await page.waitForTimeout(1_200);
    expect(sent).toEqual([]);
    await expect(input(page)).toHaveValue(both);
    await pressSend(page);
    await expect.poll(() => sent).toEqual([both]);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

for (const end of ['is saved', 'fails', 'is refused'] as const) {
    test(`N-04: Reply is pressed while a note is on its way, and the agent types on - none of the note's words go to the customer (the note ${end})`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const drafts = draftsAsked(page);
        const [note, reply] = [`INTERNAL ${end} ${RUN}`, ` for the customer ${end} ${RUN}`];
        let answer = (): void => undefined;
        const held = new Promise<void>((resolve) => (answer = resolve));
        const notes: { body: string; idempotency_key: string }[] = [];
        const replies: string[] = [];
        await page.route(/\/inbox\/thread\/[^/]+\/(reply|note)$/, async (route) => {
            const asked = route.request().postDataJSON() as (typeof notes)[number];
            if (route.request().url().endsWith('/reply')) {
                replies.push(asked.body);
                return route.fallback();
            }
            notes.push(asked);
            if (notes.length > 1) return route.fallback();
            await held;
            if (end === 'fails') return problem(route, 503, 'server_error');
            if (end === 'is refused') return problem(route, 403, 'forbidden');
            await route.fallback();
        });
        await mode(page, 'note');
        await input(page).fill(note);
        await pressSend(page);
        await expect.poll(() => notes.length).toBe(1);
        await mode(page, 'reply');
        await input(page).press('Control+End');
        await page.keyboard.type(reply);
        await page.waitForTimeout(1_200);
        answer();
        await page.waitForTimeout(1_500);
        expect((await input(page).inputValue()).trim()).toBe(reply.trim());
        expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
        await expect(page.getByTestId('send-failed-line')).toHaveCount(end === 'is saved' ? 0 : 1);
        // The reply does not wait for the note.
        await pressSend(page);
        await expect.poll(() => replies.map((one) => one.trim())).toEqual([reply.trim()]);
        await expect(input(page)).toHaveValue('');
        if (end !== 'is saved') {
            // It is a note again, and added once more it is the same note.
            await mode(page, 'note');
            await expect(input(page)).toHaveValue(note);
            await page.waitForTimeout(1_100);
            await pressSend(page);
            await expect.poll(() => notes.length).toBe(2);
            expect(notes[1]).toMatchObject(notes[0] as Record<string, unknown>);
            await expect(input(page)).toHaveValue('');
        }
        await expect(page.locator('[data-message]', { hasText: note })).toHaveCount(1);
        await mode(page, 'reply');
        await clean(page, conversation);
    });
}

for (const goes of ['leaves the chat', 'reloads the page'] as const) {
    test(`N-04: Reply and a line there while a note is on its way, then Note again, and the agent ${goes} - the reply draft holds that line only`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const drafts = draftsAsked(page);
        const [note, reply] = [`INTERNAL ${goes} ${RUN}`, `the line ${goes} ${RUN}`];
        const { bodies, answer } = await onItsWay(page, 'note');
        await mode(page, 'note');
        await input(page).fill(note);
        await pressSend(page);
        await expect.poll(() => bodies.length).toBe(1);
        await mode(page, 'reply');
        await input(page).press('Control+End');
        await page.keyboard.press('Enter');
        await page.keyboard.type(reply);
        await page.waitForTimeout(1_200);
        await mode(page, 'note');
        await page.waitForTimeout(300);
        if (goes === 'leaves the chat') await openRow(page, OTHER_THREAD);
        else await page.reload();
        answer();
        await page.waitForTimeout(1_200);
        expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
        expect(await savedDraft(page, conversation)).toBe(reply);
        await openRow(page, THREAD);
        expect((await replyBox(page)).trim()).toBe(reply);
        await clean(page, conversation);
    });
}

test('N-04: a text begun in Reply becomes a note, and its save reaches the server after that note - it is no reply draft', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `INTERNAL after all ${RUN}`;
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let asked = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++asked === 1) await stored;
        await route.fallback();
    });
    await input(page).fill(text);
    await expect.poll(() => asked).toBe(1);
    await mode(page, 'note');
    await pressSend(page);
    await expect(input(page)).toHaveValue('');
    store();
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBeNull();
    expect(await replyBox(page)).toBe('');
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    expect(await replyBox(page)).toBe('');
    await clean(page, conversation);
});

for (const below of ['', 'their own next line'] as const) {
    test(`N-04: a text begun in Reply becomes a note - it leaves the reply box of the other tab${below === '' ? '' : ', and what was typed below it there stays'}`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const text = `INTERNAL now ${below} ${RUN}`;
        await input(page).fill(text);
        await expect(input(other)).toHaveValue(text);
        await mode(page, 'note');
        if (below !== '') await input(other).fill(`${text}\n${below}`);
        await pressSend(page);
        await expect(input(page)).toHaveValue('');
        await expect(input(other)).toHaveValue(below);
        await other.waitForTimeout(1_500);
        await expect(input(other)).toHaveValue(below);
        expect(await savedDraft(other, conversation)).toBe(below === '' ? null : below);
        await page.close();
        await clean(other, conversation);
    });
}

for (const where of ['stays in the chat', 'leaves and comes back'] as const) {
    test(`N-04: a saved reply becomes a note, and the agent ${where} and presses Reply before the answer - its words do not stay in the reply box`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const text = `INTERNAL was a reply, ${where} ${RUN}`;
        await input(page).fill(text);
        await expect.poll(() => savedDraft(page, conversation)).toBe(text);
        const { bodies, answer } = await onItsWay(page, 'note');
        await mode(page, 'note');
        await pressSend(page);
        await expect.poll(() => bodies.length).toBe(1);
        if (where === 'leaves and comes back') {
            await openRow(page, OTHER_THREAD);
            await openRow(page, THREAD);
        }
        await mode(page, 'reply');
        await page.waitForTimeout(1_000);
        if (where === 'stays in the chat') await expect(input(page)).toHaveValue('');
        answer();
        await expect(page.locator('[data-message]', { hasText: text })).toHaveCount(1);
        await expect(input(page)).toHaveValue('');
        await page.waitForTimeout(1_200);
        expect(await savedDraft(page, conversation)).toBeNull();
        await clean(page, conversation);
    });
}

// From the press of "Add note" on, whenever the answer comes.
for (const then of ['no answer at all', 'it fails'] as const) {
    test(`N-04: a saved reply is added as a note (${then}) - from the press on it is no reply draft, not in the other tab either, and a note again here`, async ({
        page,
    }) => {
        await openInbox(page);
        const conversation = await openRow(page, THREAD);
        const other = await secondPage(page);
        const text = `INTERNAL from the press, ${then} ${RUN}`;
        await input(page).fill(text);
        await expect(input(other)).toHaveValue(text);
        const { bodies, answer } = await onItsWay(page, 'note');
        await mode(page, 'note');
        await pressSend(page);
        await expect.poll(() => bodies.length).toBe(1);
        // (Nothing has answered yet.)
        await expect(input(other)).toHaveValue('');
        await expect.poll(() => savedDraft(page, conversation)).toBeNull();
        if (then === 'it fails') {
            answer('fails');
            await expect(page.getByTestId('composer-send')).toBeEnabled();
            await inNoteMode(page);
            await expect(input(page)).toHaveValue(text);
            await page.waitForTimeout(1_000);
            await openRow(page, OTHER_THREAD);
            await openRow(page, THREAD);
            await inNoteMode(page);
            await expect(input(page)).toHaveValue(text);
        } else {
            await page.reload();
            await openRow(page, THREAD);
        }
        expect(await savedDraft(page, conversation)).toBeNull();
        if (then === 'it fails') await input(page).fill('');
        expect(await replyBox(page)).toBe('');
        await expect(input(other)).toHaveValue('');
        await other.close();
        await clean(page, conversation);
    });
}

test('N-04: a text begun in Reply is added as a note while its save is on the way, and the note has no answer - it is no reply draft', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `INTERNAL save under way ${RUN}`;
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let asked = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++asked === 1) await stored;
        await route.fallback();
    });
    const { bodies, answer } = await onItsWay(page, 'note');
    await input(page).fill(text);
    await expect.poll(() => asked).toBe(1);
    await mode(page, 'note');
    await pressSend(page);
    await expect.poll(() => bodies.length).toBe(1);
    await page.waitForTimeout(500);
    store();
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBeNull();
    expect(await replyBox(page)).toBe('');
    answer();
    await expect(page.locator('[data-message]', { hasText: text })).toHaveCount(1);
    await clean(page, conversation);
});

test('N-04: the line is slow for everything - the chat is opened again while a saved reply is on its way as a note, and its words are not in the reply box', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `INTERNAL slow for all ${RUN}`;
    await input(page).fill(text);
    await expect.poll(() => savedDraft(page, conversation)).toBe(text);
    let go = (): void => undefined;
    const held = new Promise<void>((resolve) => (go = resolve));
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH') await held;
        await route.fallback();
    });
    const { bodies, answer } = await onItsWay(page, 'note');
    await mode(page, 'note');
    await pressSend(page);
    await expect.poll(() => bodies.length).toBe(1);
    await openRow(page, OTHER_THREAD);
    await openRow(page, THREAD);
    expect(await replyBox(page)).toBe('');
    await page.waitForTimeout(1_000);
    await expect(input(page)).toHaveValue('');
    go();
    answer();
    await expect(page.locator('[data-message]', { hasText: text })).toHaveCount(1);
    await page.waitForTimeout(800);
    await expect(input(page)).toHaveValue('');
    expect(await savedDraft(page, conversation)).toBeNull();
    await clean(page, conversation);
});

test('N-04: a note on its way is corrected in the box, and Reply is pressed - the corrected note stays a note', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const drafts = draftsAsked(page);
    const text = `INTERNAL corrected ${RUN}`;
    const { bodies, answer } = await onItsWay(page, 'note');
    await mode(page, 'note');
    await input(page).fill(`${text}!`);
    await pressSend(page);
    await expect.poll(() => bodies.length).toBe(1);
    await input(page).fill(text);
    expect(await replyBox(page)).toBe('');
    await input(page).fill(`for the customer ${RUN}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`for the customer ${RUN}`);
    answer();
    await expect(page.locator('[data-message]', { hasText: text })).toHaveCount(1);
    expect(drafts.filter((one) => one?.includes('INTERNAL'))).toEqual([]);
    await input(page).fill('');
    await mode(page, 'note');
    await expect(input(page)).toHaveValue(text);
    await input(page).fill('');
    await clean(page, conversation);
});

test('N-04: a note does not take away the same words that the agent typed in the reply box of the other tab', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    const text = `the same words ${RUN}`;
    await mode(page, 'note');
    await input(page).fill(text);
    await input(other).fill(text);
    await pressSend(page);
    await expect(input(page)).toHaveValue('');
    await other.waitForTimeout(1_500);
    await expect(input(other)).toHaveValue(text);
    await page.close();
    await clean(other, conversation);
});

test('Doc 04 FR-20: the save of a reply reaches the server after that reply, and the chat was left before the answer - it is no draft again', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const text = `overtaken and left ${RUN}`;
    let store = (): void => undefined;
    const stored = new Promise<void>((resolve) => (store = resolve));
    let asked = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH' && ++asked === 1) await stored;
        await route.fallback();
    });
    const { sent, answer } = await answersHeld(page);
    await input(page).fill(text);
    await expect.poll(() => asked).toBe(1);
    await press(page, sent);
    await openRow(page, OTHER_THREAD);
    store();
    await page.waitForTimeout(800);
    await answer();
    await page.waitForTimeout(1_200);
    expect(await savedDraft(page, conversation)).toBeNull();
    await page.reload();
    await openRow(page, THREAD);
    await page.waitForTimeout(500);
    await expect(input(page)).toHaveValue('');
    await clean(page, conversation);
});

test('N-04: a remark below a sent reply is written in Note, Reply is pressed, and the chat is left before the answer - the note has the remark only', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const [reply, remark] = [`the sent one ${RUN}`, `INTERNAL remark ${RUN}`];
    const { sent, answer } = await answersHeld(page);
    await input(page).fill(reply);
    await press(page, sent);
    await mode(page, 'note');
    await input(page).fill(`${reply}\n${remark}`);
    await mode(page, 'reply');
    await openRow(page, OTHER_THREAD);
    await answer();
    await page.waitForTimeout(500);
    await openRow(page, THREAD);
    await inNoteMode(page);
    await expect(input(page)).toHaveValue(remark);
    await input(page).fill('');
    await clean(page, conversation);
});

test('Doc 07 FR-22: the answers to two saves come in the other order - the other tab keeps the later words', async ({
    page,
}) => {
    await openInbox(page);
    const conversation = await openRow(page, THREAD);
    const other = await secondPage(page);
    let answer = (): void => undefined;
    const held = new Promise<void>((resolve) => (answer = resolve));
    let stored = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() !== 'PATCH') return route.fallback();
        const mine = ++stored;
        const response = await route.fetch();
        if (mine === 1) await held;
        await route.fulfill({ response });
    });
    const [first, second] = [`one ${RUN}`, `one ${RUN} and two`];
    await input(page).fill(first);
    await expect.poll(() => savedDraft(page, conversation)).toBe(first);
    await input(page).fill(second);
    await expect(input(other)).toHaveValue(second);
    answer();
    await other.waitForTimeout(1_000);
    await expect(input(other)).toHaveValue(second);
    await page.close();
    await clean(other, conversation);
});
