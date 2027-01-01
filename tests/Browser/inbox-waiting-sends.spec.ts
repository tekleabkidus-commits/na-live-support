import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import {
    type BrowserContext,
    expect,
    type Locator,
    type Page,
    type Route,
    test,
} from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 07 FR-29 / FR-21 / BR-01 / FS-05 / SEC-03, Doc 04 T-03, Doc 06 EC-08 — WAITING SENDS.
 *
 * What an agent wrote and pressed "send" on is sent ONCE, under their own name, or it is
 * still on the device where they can see it. The owner's rulings of 2026-12-29, each as a
 * browser journey:
 *
 *   C  a note is a send too: it carries a key, and the same note sent again is one note.
 *   D  the key belongs to the exact text: a changed text is a new message that names the
 *      one it replaces, and the agent is told when the customer now has both.
 *   E  a server that does not answer (5xx, 429, no clear answer) loses nothing: the send
 *      waits, the sends behind it wait in order, the page tries again after 2, 4, 8, 16
 *      and then every 30 seconds (or when the server says), and after ten minutes the send
 *      is set aside WITH its text while the others go on.
 *   F  meanwhile the inbox stays usable and says "waiting to send".
 *   G  a waiting reply whose ticket was resolved meanwhile is neither sent nor deleted:
 *      the agent gets Doc 06 EC-08's question.
 *   H  a repeated "Send & Resolve" changes nothing by itself; when the ticket is not in
 *      the asked status the strip says so and offers the one-tap retry.
 *   I  a waiting send belongs to the person who wrote it and to their sign-in: sign-out
 *      deletes their kept texts and says how many (I.1), another person on the same
 *      browser never sees or sends them (I.2), the writer is asked after a new sign-in
 *      (I.3), and the server refuses a send queued by somebody else (I.4).
 *   Also ruled: a refused text can be put back, and one tab at a time sends.
 *   NOT ruled, a provisional choice reported to the owner: rows stored before this repair
 *   have no owner, so they are never sent — counted, deleted and reported (W-14).
 *   Sign-out (I.1): the two functions the sign-out control must call are proven here
 *   (W-15, W-18, W-25); the control itself is built elsewhere and is not part of this file.
 *
 * W-.. tests fix the server's answer with page.route; E-.. tests run against the real doors.
 * Retries are driven through window.__inboxOffline (forced flush, the injected clock), never
 * by waiting for the page's timers — except W-16, whose point is that the page does it alone.
 *
 * "Away" here is: the live connection drops and the server takes its time to answer the
 * page's "what did I miss" (T-07). The page then STAYS reconnecting with its network
 * intact, and comes back the moment the test lets that answer through.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const V1440 = { width: 1440, height: 900 };
const STAMP = Date.now();
const RUN = STAMP.toString(36);
const THREAD = 'Yonas Tesfaye';
const OTHER_THREAD = 'Paused Conn Player';
const COMPANY = 'Fixture Live A';
// A new ticket waits for the list's 5 s batch (FR-11), behind the relay and the projector.
const ARRIVES = { timeout: 20_000 };
// A page that comes back asks the server first; its own retries come after 4, 8, 16 s.
const RETURNS = { timeout: 30_000 };
const REPLY_DOOR = '**/inbox/thread/*/reply';
const NOTE_DOOR = '**/inbox/thread/*/note';
const SYNC = '**/inbox/sync**';

type WaitingState = {
    state: string;
    queued: number;
    flushed: number;
    failures: string[];
    lost: number;
    serverWaiting: boolean;
    sendRetry: { attempts: number; delayMs: number } | null;
    lockWait: boolean;
    setAside: number;
    held: number;
    refusedCount: number;
    owner: string;
};

// The seam as this file needs it. Not a global declaration: the neighbouring specs declare
// the older, smaller shape of window.__inboxOffline, and two shapes would collide.
type WaitingHook = {
    state: () => WaitingState;
    flush: () => Promise<void>;
    advanceSendClock: (ms: number) => void;
    setSendTimeout: (ms: number) => void;
    setAutoRetry: (on: boolean) => void;
    setRetrySteps: (steps: number[], steadyMs: number) => void;
    signOutWarning: () => Promise<{ count: number; text: string } | null>;
    clearStore: () => Promise<void>;
    // The two functions as the sign-out control calls them: with the person named.
    signOutWarningFor: (ownerUserId: string) => Promise<{ count: number; text: string } | null>;
    clearStoreFor: (ownerUserId: string) => Promise<void>;
    storedIds: () => Promise<{ id: string; owner: string; state: string }[]>;
};
type Seams = { __inboxOffline: WaitingHook };
// The page before this repair has none of the new members. A test must fail there for what
// the page DOES, so the two settings that have to come first are asked for only if they exist.
type OlderSeams = { __inboxOffline: Partial<WaitingHook> };

function artisan(...args: string[]): string {
    try {
        return execFileSync(
            'docker',
            [
                'compose',
                '-f',
                'docker/compose.yaml',
                '-f',
                'docker/compose.dev.yaml',
                'exec',
                '-T',
                'app',
                'php',
                'artisan',
                ...args,
            ],
            { stdio: 'pipe' },
        ).toString();
    } catch (e) {
        const err = e as { message: string; stdout?: unknown; stderr?: unknown };
        throw new Error(
            `${err.message}\n--- stdout ---\n${String(err.stdout ?? '')}\n--- stderr ---\n${String(err.stderr ?? '')}`,
        );
    }
}

test.describe.configure({ timeout: 90_000 });

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\RealtimeBrowserSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

// A test is over when its last line has run. A request of the page that is still inside one
// of the test's own answer-makers at that moment (page.route) is let go: what it would throw
// while the browser closes is not a result of the test.
test.afterEach(async ({ page }) => {
    if (page.isClosed()) return; // the test closed its tab itself, and let them go
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

// ── The page's seam ──────────────────────────────────────────────────────────

/** Page state as the machine sees it. */
const machine = (page: Page): Promise<WaitingState> =>
    page.evaluate(() => (window as unknown as Seams).__inboxOffline.state());

/** One FORCED attempt (the wait after a temporary error is ignored), to its end. */
const flushNow = (page: Page): Promise<WaitingState> =>
    page.evaluate(async () => {
        const hook = (window as unknown as Seams).__inboxOffline;
        await hook.flush();
        return hook.state();
    });

/** Every row on the device, whoever wrote it: id, owner and state — never a text. */
const stored = (page: Page): Promise<{ id: string; owner: string; state: string }[]> =>
    page.evaluate(() => (window as unknown as Seams).__inboxOffline.storedIds());

/**
 * The page computes and shows its wait but arms no timer: nothing goes out by itself while a
 * test counts attempts. Asked for FIRST and only if the page has it — the page before this
 * repair has no such timer, and must fail on what it does with the send.
 */
const noRetryTimer = (page: Page): Promise<void> =>
    page.evaluate(() => (window as unknown as OlderSeams).__inboxOffline.setAutoRetry?.(false));

/** The same, on a page that must have it: asked for again once the old page has failed. */
const noRetryTimerFor = (page: Page): Promise<void> =>
    page.evaluate(() => (window as unknown as Seams).__inboxOffline.setAutoRetry(false));

/**
 * No tab of this person is sending waiting replies, or waiting for its turn to: a flush the
 * page started by itself has run to its end. (One lock per person keeps the tabs apart.)
 */
async function idle(page: Page): Promise<void> {
    await expect
        .poll(() =>
            page.evaluate(async () => {
                const locks = await navigator.locks.query();
                return [...(locks.held ?? []), ...(locks.pending ?? [])].filter((lock) =>
                    lock.name?.startsWith('inbox-flush:'),
                ).length;
            }),
        )
        .toBe(0);
}

// ── What the page posts, and what the test answers ───────────────────────────

type Posted = {
    body: string;
    idempotency_key?: string;
    queued_by?: string;
    supersedes?: string | string[];
    confirm_reopen?: boolean;
};

type Sent = {
    door: 'reply' | 'note';
    body: string;
    key: string | undefined;
    queuedBy: string | undefined;
    supersedes: string | string[] | undefined;
    confirmReopen: boolean;
};

/** Every reply and note the pages of this browser try to post, from now on. */
function sendsOf(context: BrowserContext): Sent[] {
    const sent: Sent[] = [];
    context.on('request', (request) => {
        const door = /\/inbox\/thread\/[^/]+\/(reply|note)$/.exec(
            new URL(request.url()).pathname,
        )?.[1];
        if (request.method() !== 'POST' || (door !== 'reply' && door !== 'note')) {
            return;
        }
        const posted = request.postDataJSON() as Posted;
        sent.push({
            door,
            body: posted.body,
            key: posted.idempotency_key,
            queuedBy: posted.queued_by,
            supersedes: posted.supersedes,
            confirmReopen: posted.confirm_reopen === true,
        });
    });
    return sent;
}

const of = (sent: Sent[], text: string): Sent[] => sent.filter((one) => one.body === text);

const textAt = (route: Route): string => (route.request().postDataJSON() as Posted).body;

// What the real doors say in `title`: words for a person, in their language — not the code.
const SAID: Record<string, string> = { forbidden: 'You do not have permission to do this.' };
/** An RFC 9457 refusal with a stable code, as the real doors answer. */
const problem = (
    route: Route,
    status: number,
    code: string,
    headers: Record<string, string> = {},
): Promise<void> =>
    route.fulfill({
        status,
        headers,
        contentType: 'application/json',
        body: JSON.stringify({ type: 'about:blank', title: SAID[code] ?? code, status, code }),
    });

let made = 0;
/** "Sent": the answer of both doors for a new message (the reply door's shape holds both). */
const created = (route: Route, superseded: unknown = null): Promise<void> =>
    route.fulfill({
        status: 201,
        contentType: 'application/json',
        body: JSON.stringify({
            message_id: `00000000-0000-7000-8000-${String(++made).padStart(12, '0')}`,
            delivery_state: 'queued',
            transition: null,
            implicit_claim: false,
            replayed: false,
            superseded,
        }),
    });

/**
 * The answer to the FIRST send of each text never reaches the page. The page cannot tell
 * which of the two happened:
 *   'server saved it'  the real server got that send and did its work — only the answer was
 *                      lost on the way back; the same text sent again goes to the real server.
 *   'never arrived'    nothing reached any server; the same text sent again is answered
 *                      "sent" by the test (what the page SENDS is the subject, not the server).
 */
async function firstAnswerLost(
    page: Page,
    door: string,
    what: 'server saved it' | 'never arrived',
): Promise<() => number> {
    const seen = new Set<string>();
    let lost = 0;
    await page.route(door, async (route) => {
        const text = textAt(route);
        if (seen.has(text)) {
            await (what === 'server saved it' ? route.continue() : created(route));
            return;
        }
        seen.add(text);
        if (what === 'server saved it') {
            await route.fetch();
        }
        await route.abort('failed');
        lost += 1;
    });
    return () => lost;
}

/** The page has given up on the send whose answer was lost, and is where it can send again. */
async function noticedTheLoss(page: Page, lost: () => number, losses: number): Promise<void> {
    await expect.poll(lost).toBe(losses);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
}

// ── Away and back ────────────────────────────────────────────────────────────

/**
 * From now on the server keeps every "what did I miss" of this page waiting. The returned
 * function lets them through, and the page is back as fast as the server answers.
 */
async function syncHeld(page: Page): Promise<() => Promise<void>> {
    const held: Route[] = [];
    let answering = false;
    const keep = async (route: Route): Promise<void> => {
        if (answering) {
            await route.continue();
            return;
        }
        held.push(route);
    };
    await page.route(SYNC, keep);
    return async () => {
        answering = true;
        await Promise.all(held.splice(0).map((route) => route.continue().catch(() => undefined)));
        // Its own hold only: another one may have been set up for the same page meanwhile.
        await page.unroute(SYNC, keep);
    };
}

/** The live connection drops and the page stays reconnecting until the returned function is called. */
async function away(page: Page): Promise<() => Promise<void>> {
    const back = await syncHeld(page);
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect.poll(async () => (await machine(page)).state).toBe('reconnecting');
    return back;
}

/** A send while the page cannot reach the server: it waits, visibly, and the box is free again. */
async function queue(page: Page, text: string, waiting: number): Promise<void> {
    await page.getByTestId('composer-input').fill(text);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(waiting);
}

/**
 * The server keeps no draft of this conversation (FR-22 saves what is in the reply box a
 * moment after the last keystroke, and clears it the same way). The seeded thread is shared
 * by the tests: a draft that stayed would come back into the next test's reply box.
 */
async function noDraftLeft(page: Page, conversation: string): Promise<void> {
    await expect
        .poll(() =>
            page.evaluate(async (id) => {
                const response = await fetch(`/inbox/thread/${id}/draft`, {
                    headers: { Accept: 'application/json' },
                });
                const draft = (await response.json().catch(() => null)) as {
                    body?: string | null;
                } | null;
                return draft?.body ?? null;
            }, conversation),
        )
        .toBeNull();
}

/** The draft the server holds for this conversation (null: none). */
const savedDraft = (page: Page, conversation: string): Promise<string | null> =>
    page.evaluate(async (id) => {
        const response = await fetch(`/inbox/thread/${id}/draft`, {
            headers: { Accept: 'application/json' },
        });
        const draft = (await response.json().catch(() => null)) as { body?: string | null } | null;
        return draft?.body ?? null;
    }, conversation);

/** The agent opens another conversation: the reply box of the first one is gone. */
async function leaveTo(page: Page, rowText: string): Promise<void> {
    const opened = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            /^\/inbox\/thread\/[^/]+$/.test(new URL(response.url()).pathname),
    );
    await page
        .locator('[data-ticket]', { hasText: rowText })
        .locator('[data-role="row-open"]')
        .click();
    await opened;
}

/**
 * From now on every thread answer of the real server reaches the page with one thing changed.
 * (The page asks for its thread again whenever it likes — also in the moment a test ends; the
 * afterEach above lets such a late request go.)
 */
async function threadWith(
    page: Page,
    change: (conversation: Record<string, unknown>) => void,
): Promise<void> {
    await page.route(
        (url) => /^\/inbox\/thread\/[^/]+$/.test(url.pathname),
        async (route) => {
            const answer = await route.fetch();
            const thread = (await answer.json()) as { conversation?: Record<string, unknown> };
            if (thread.conversation) change(thread.conversation);
            await route.fulfill({ response: answer, json: thread });
        },
    );
}

/** The real server takes a request the test held back, and its answer goes to the page. */
async function letThrough(route: Route): Promise<void> {
    const answer = await route.fetch();
    await route.fulfill({ response: answer });
}

/** "Delete this text" asks first (nothing is deleted by one slip of the hand): the agent's yes. */
async function deleteKept(page: Page, button: Locator): Promise<void> {
    await button.click();
    await page.getByTestId('kept-delete-yes').click();
}

/** What the live region says now. */
const said = async (page: Page): Promise<string> =>
    ((await page.getByTestId('offline-announcement').textContent()) ?? '').trim();

const NOTICES = [
    'queued-send-chip',
    'server-waiting-line',
    'flush-failure-banner',
    'set-aside-banner',
    'held-send-notice',
    'held-send-dialog',
    'sends-lost-notice',
];

/** Nothing on this page speaks of a waiting or kept send. */
async function nothingShown(page: Page): Promise<void> {
    for (const id of NOTICES) {
        await expect(page.getByTestId(id), id).toHaveCount(0);
    }
}

// ── ONE PERSON: the seeded agent and the seeded thread ───────────────────────

async function login(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

/**
 * Opens the row's thread and answers with its conversation id. In reply mode it waits for the
 * stored draft (FR-22) to have been read: an answer that comes late would land in a box the
 * test has just emptied. (In note mode the page reads no draft.) EC-08's random delay is not
 * what these tests measure: none.
 */
async function openRow(page: Page, rowText: string): Promise<string> {
    const got = (path: RegExp): Promise<string | null> =>
        page
            .waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    path.test(new URL(response.url()).pathname),
            )
            .then(
                (response) => new URL(response.url()).pathname,
                () => null,
            );
    const thread = got(/^\/inbox\/thread\/[^/]+$/);
    const draft = got(/^\/inbox\/thread\/[^/]+\/draft$/);
    await page
        .locator('[data-ticket]', { hasText: rowText })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toBeVisible();
    const conversation = (await thread)?.split('/').pop() ?? '';
    expect(conversation, 'the thread was asked for').not.toBe('');
    if ((await page.getByTestId('mode-reply').getAttribute('aria-selected')) === 'true') {
        expect(await draft, 'the stored draft was read').not.toBeNull();
    }
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));
    return conversation;
}

async function openThread(page: Page, rowText: string): Promise<string> {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    return openRow(page, rowText);
}

/** A full reload: the inbox is back, and no thread is open. */
async function reload(page: Page): Promise<void> {
    await page.reload();
    await expect(page.locator('[data-ticket]').first()).toBeVisible();
}

/** A second tab of the same person, on the same thread. */
async function secondTab(context: BrowserContext, rowText: string): Promise<Page> {
    const tab = await context.newPage();
    await tab.setViewportSize(V1440);
    await tab.goto('/inbox');
    await dismissCoachMarks(tab);
    await noRetryTimer(tab);
    await openRow(tab, rowText);
    return tab;
}

// W-01
test('Doc 07 FR-29 (notes): a NOTE carries an idempotency key, and the same note sent again carries the SAME key', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const note = `note pressed twice ${RUN}`;
    // No server in this test: the first one never arrives, the second is answered "sent".
    const lost = await firstAnswerLost(page, NOTE_DOOR, 'never arrived');

    await page.getByTestId('mode-note').click();
    await page.getByTestId('composer-input').fill(note);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await expect(page.getByTestId('composer-input')).toHaveValue(note);

    await page.getByTestId('composer-send').click();
    await expect.poll(() => of(sent, note).length, RETURNS).toBe(2);

    const [first, again] = of(sent, note);
    expect([first?.door, again?.door]).toEqual(['note', 'note']);
    expect(typeof first?.key).toBe('string');
    expect(first?.key).not.toBe('');
    expect(again?.key).toBe(first?.key);
    const { owner } = await machine(page);
    expect([first?.queuedBy, again?.queuedBy]).toEqual([owner, owner]);
});

// W-02
test('Doc 04 T-03: a reply whose answer was lost and that is then queued offline keeps its key', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const reply = `lost answer then the queue ${RUN}`;
    // Held before the send: whenever the page drops, it stays away until the test says so.
    const back = await syncHeld(page);
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'never arrived');

    await page.getByTestId('composer-input').fill(reply);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect.poll(async () => (await machine(page)).state).toBe('reconnecting');
    await expect(page.getByTestId('composer-input')).toHaveValue(reply);

    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);

    const [first, again] = of(sent, reply);
    expect(of(sent, reply)).toHaveLength(2);
    expect(typeof first?.key).toBe('string');
    expect(again?.key).toBe(first?.key);
    expect((await machine(page)).failures).toEqual([]);
});

// W-03
test('Doc 04 T-03: the key belongs to the exact text - a changed text goes out under a NEW key and names the first one', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const [first, changed] = [`the first wording ${RUN}`, `the changed wording ${RUN}`];
    // The first answer is lost; the second send is answered "sent — and the first had arrived".
    let lost = 0;
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === first) {
            await route.abort('failed');
            lost += 1;
            return;
        }
        await created(route, {
            key: (route.request().postDataJSON() as Posted).supersedes ?? null,
            arrived: true,
            message_id: '00000000-0000-7000-8000-00000000f1f1',
        });
    });

    await page.getByTestId('composer-input').fill(first);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');

    await page.getByTestId('composer-input').fill(changed);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => of(sent, changed).length, RETURNS).toBe(1);

    const before = of(sent, first)[0];
    const after = of(sent, changed)[0];
    expect(of(sent, first)).toHaveLength(1);
    expect(typeof after?.key).toBe('string');
    expect(after?.key).not.toBe(before?.key);
    expect(after?.supersedes).toBe(before?.key);
    await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
    await expect(page.getByTestId('composer-input')).toHaveValue('');
});

// W-04
test('Doc 04 T-03: pressing send twice while offline queues ONE send (reply and note)', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await page.route(REPLY_DOOR, (route) => created(route));
    await page.route(NOTE_DOOR, (route) => created(route));
    const [reply, note] = [`one reply, pressed twice ${RUN}`, `one note, pressed twice ${RUN}`];
    // Two presses before the page has done anything about the first: one task, two clicks.
    const pressTwice = (): Promise<void> =>
        page.evaluate(() => {
            const send = document.querySelector<HTMLButtonElement>('[data-testid="composer-send"]');
            send?.click();
            send?.click();
        });

    let back = await away(page);
    await page.getByTestId('composer-input').fill(reply);
    await pressTwice();
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    // What waited is what goes out: one press pair, one send.
    expect(of(sent, reply)).toHaveLength(1);

    await page.getByTestId('mode-note').click();
    back = await away(page);
    await page.getByTestId('composer-input').fill(note);
    await pressTwice();
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    expect(await stored(page)).toHaveLength(1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect(of(sent, note)).toHaveLength(1);
    expect(await stored(page)).toEqual([]);
});

// W-05
test('Doc 07 FR-29: a new reply joins the queue behind an older waiting send of the same conversation', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimer(page);
    const [older, newer] = [`the older one waits ${RUN}`, `the newer one behind it ${RUN}`];
    let serverDown = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (serverDown) {
            await problem(route, 503, 'service_unavailable');
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, older, 1);
    await back();
    const waiting = page.getByTestId('server-waiting-line');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(waiting.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await noRetryTimerFor(page);

    // Online again, and typed while the older one still waits: behind it, never past it.
    await page.getByTestId('composer-input').fill(newer);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(2);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await idle(page);
    expect(of(sent, newer)).toEqual([]);

    serverDown = false;
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    expect(sent.map((one) => one.body)).toEqual([older, older, newer]);
    expect((await machine(page)).failures).toEqual([]);
});

// W-06
test('Doc 07 FR-29: a 503 on a waiting send keeps it, stops the queue and retries after 2, 4, 8, 16 then 30 seconds', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimer(page);
    const [stuck, behind] = [`the server has no answer ${RUN}`, `waits its turn ${RUN}`];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === stuck) {
            await problem(route, 503, 'service_unavailable');
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, stuck, 1);
    await queue(page, behind, 2);
    await back();

    // The first try was made, and the page has decided what to do with the 503.
    const waiting = page.getByTestId('server-waiting-line');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(waiting.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    expect(of(sent, behind)).toEqual([]);
    await noRetryTimerFor(page);

    const first = await machine(page);
    expect([first.state, first.queued, first.failures]).toEqual(['online', 2, []]);
    expect(first.sendRetry).toEqual({ attempts: 1, delayMs: 2_000 });

    const schedule = [
        [2, 4_000],
        [3, 8_000],
        [4, 16_000],
        [5, 30_000],
    ] as const;
    for (const [attempts, delayMs] of schedule) {
        await flushNow(page);
        await expect.poll(async () => (await machine(page)).sendRetry?.attempts).toBe(attempts);
        const now = await machine(page);
        expect(now.sendRetry?.delayMs, `the wait after attempt ${attempts}`).toBe(delayMs);
        expect([now.state, now.queued, now.failures]).toEqual(['online', 2, []]);
    }

    // Five tries of the one in front, none of the one behind it; nothing reported as failed.
    expect(of(sent, stuck)).toHaveLength(5);
    expect(of(sent, behind)).toEqual([]);
    await expect(refused).toHaveCount(0);
    // The inbox says so and stays usable (F).
    await expect(waiting).toBeVisible();
    await expect(waiting).toContainText('2');
    await expect(
        page.locator('[data-testid="queued-send-chip"][data-state="waiting"]'),
    ).toHaveCount(2);
    await expect(page.getByTestId('composer-input')).toBeEnabled();
    expect((await machine(page)).serverWaiting).toBe(true);
});

// W-07
test('Doc 07 FR-29: Retry-After on a waiting send is honoured (429)', async ({ page, context }) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimer(page);
    const reply = `asked to come back later ${RUN}`;
    let shedding = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (shedding) {
            await problem(route, 429, 'rate_limited', { 'Retry-After': '7' });
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    const waiting = page.getByTestId('server-waiting-line');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(waiting.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await noRetryTimerFor(page);

    await expect.poll(async () => (await machine(page)).sendRetry?.attempts).toBe(1);
    const asked = await machine(page);
    expect(asked.sendRetry?.delayMs).toBe(7_000);
    expect([asked.queued, asked.failures]).toEqual([1, []]);

    shedding = false;
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    const [first, again] = of(sent, reply);
    expect(sent).toHaveLength(2);
    expect(typeof first?.key).toBe('string');
    expect(again?.key).toBe(first?.key);
    const done = await machine(page);
    expect([done.sendRetry, done.serverWaiting, done.failures]).toEqual([null, false, []]);
    await expect(waiting).toHaveCount(0);
});

// W-08
test('Doc 07 FR-29: after ten minutes without an answer the send is set aside WITH its text, and the sends behind it go on', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimer(page);
    const [stuck, behind] = [`ten minutes without an answer ${RUN}`, `goes on behind it ${RUN}`];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === stuck) {
            await problem(route, 503, 'service_unavailable');
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, stuck, 1);
    await queue(page, behind, 2);
    await back();
    const waiting = page.getByTestId('server-waiting-line');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(waiting.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await noRetryTimerFor(page);

    // Ten minutes later the server still has no answer.
    await page.evaluate(() =>
        (window as unknown as Seams).__inboxOffline.advanceSendClock(600_001),
    );
    await flushNow(page);

    const aside = page.getByTestId('set-aside-banner');
    await expect(aside).toHaveCount(1);
    await expect(page.getByTestId('set-aside-text')).toHaveText(stuck);
    await expect.poll(() => of(sent, behind).length).toBe(1);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    const after = await machine(page);
    expect([after.setAside, after.failures]).toEqual([1, []]);
    await expect(waiting).toHaveCount(0);
    await expect(refused).toHaveCount(0);
    await expect(page.getByTestId('offline-announcement')).toHaveAttribute(
        'data-kind',
        'flush_attention',
    );

    // Kept on the device, not in memory: still there after a reload. (No draft of this test
    // may come back into the box with it.)
    await noDraftLeft(page, conversation);
    await reload(page);
    await expect(aside).toHaveCount(1);
    await expect(page.getByTestId('set-aside-text')).toHaveText(stuck);
    expect(of(sent, stuck)).toHaveLength(2); // not tried again by the new page

    // "Put the text back": into the empty box of its conversation, and only then gone.
    await openRow(page, THREAD);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await page.getByTestId('set-aside-restore').click();
    await expect(page.getByTestId('composer-input')).toHaveValue(stuck);
    await expect(aside).toHaveCount(0);
    await expect.poll(() => stored(page)).toEqual([]);

    await page.getByTestId('composer-input').fill('');
    await noDraftLeft(page, conversation);
});

// W-09
test('Doc 06 EC-08: a waiting reply whose ticket was resolved meanwhile is neither sent nor deleted - the agent is asked', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const reply = `resolved while it waited ${RUN}`;
    // The door says "resolved — confirm to reopen" once; what comes after is accepted.
    let asked = false;
    await page.route(REPLY_DOOR, async (route) => {
        if (!asked) {
            asked = true;
            await problem(route, 409, 'reopen_confirmation_required');
            return;
        }
        await created(route);
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();

    const dialog = page.getByTestId('held-send-dialog');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(dialog.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('data-reason', 'ticket_resolved');
    await expect(page.getByTestId('held-send-text')).toHaveText(reply);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    const held = await machine(page);
    expect([held.queued, held.held, held.failures]).toEqual([0, 1, []]);
    expect(sent).toHaveLength(1);

    // Kept on the device: the question is asked again after a reload, and nothing went out.
    await reload(page);
    await openRow(page, THREAD);
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('held-send-text')).toHaveText(reply);
    expect(sent).toHaveLength(1);

    // "Reopen & send": the SAME send, now with the agent's yes.
    await page.getByTestId('held-send-confirm').click();
    await expect.poll(() => sent.length, RETURNS).toBe(2);
    expect(sent[1]?.key).toBe(sent[0]?.key);
    expect([sent[0]?.confirmReopen, sent[1]?.confirmReopen]).toEqual([false, true]);
    await expect(dialog).toHaveCount(0);
    await expect.poll(async () => (await machine(page)).held).toBe(0);
    expect(await stored(page)).toEqual([]);
});

// W-10
test('Doc 06 EC-08: from another conversation a notice points to the held reply', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const reply = `held while I was elsewhere ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 409, 'reopen_confirmation_required'));

    const back = await away(page);
    await queue(page, reply, 1);
    // The agent has moved on to another customer when the answer comes. (That thread's
    // composer shows its own state card; it only has to be the OPEN conversation.)
    await page
        .locator('[data-ticket]', { hasText: OTHER_THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer')).toHaveCount(1);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    await back();

    const notice = page.getByTestId('held-send-notice');
    const refused = page.getByTestId('flush-failure-banner');
    const dialog = page.getByTestId('held-send-dialog');
    await expect(notice.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await expect(notice).toHaveCount(1);
    await expect(dialog).toHaveCount(0); // the question belongs to the other conversation

    await page.getByTestId('held-send-open').click();
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('data-reason', 'ticket_resolved');
    await expect(page.getByTestId('held-send-text')).toHaveText(reply);
    await expect(notice).toHaveCount(0);
});

// W-11
test('Doc 07 BR-01: a refused waiting send can be put back into the reply box without overwriting, and the notice survives a reload until used or closed', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [putBack, deleted] = [`refused, then put back ${RUN}`, `refused, then deleted ${RUN}`];
    const typed = `already in the box ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));

    const back = await away(page);
    await queue(page, putBack, 1);
    await queue(page, deleted, 2);
    await back();
    const refused = page.getByTestId('flush-failure-banner');
    await expect(refused).toHaveCount(2, RETURNS);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);

    // The notice is the kept text's, not the page's memory: still there after a reload —
    // with the reason, without the text (BR-01: a refused text is drawn nowhere).
    await reload(page);
    await expect(refused).toHaveCount(2);
    await expect(refused.first()).toContainText(SAID.forbidden as string);
    await expect(page.getByText(putBack)).toHaveCount(0);
    expect((await machine(page)).refusedCount).toBe(2);

    // Put back BELOW what the agent has typed meanwhile (the older refusal is the first notice).
    await openRow(page, THREAD);
    await page.getByTestId('composer-input').fill(typed);
    await refused.first().getByTestId('flush-failure-restore').click();
    await expect(page.getByTestId('composer-input')).toHaveValue(`${typed}\n\n${putBack}`);
    await expect(refused).toHaveCount(1);
    await expect.poll(async () => (await machine(page)).refusedCount).toBe(1);

    // The other one is deleted, by the agent's own press.
    await deleteKept(page, refused.getByTestId('flush-failure-close'));
    await expect(refused).toHaveCount(0);
    await expect.poll(() => stored(page)).toEqual([]);
    await expect(page.getByTestId('composer-input')).toHaveValue(`${typed}\n\n${putBack}`);

    await page.getByTestId('composer-input').fill('');
    await noDraftLeft(page, conversation);
});

// W-12
test('Doc 07 BR-01 (a11y): a flush in which one send was refused never announces that all were sent', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const [clean, refusedText] = [`all of it was sent ${RUN}`, `this one is refused ${RUN}`];
    const [later, last] = [`sent after the refusal ${RUN}`, `a clean flush again ${RUN}`];
    // Every reply that is let through waits at the door first, so the test can listen to
    // what the page says WHILE it sends and what it says when it is done.
    let open: () => void = () => undefined;
    let shut = new Promise<void>((resolve) => (open = resolve));
    const atTheDoor: string[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        const text = textAt(route);
        if (text === refusedText) {
            await problem(route, 403, 'forbidden');
            return;
        }
        atTheDoor.push(text);
        await shut;
        await route.continue();
    });
    const announcement = page.getByTestId('offline-announcement');

    // What the page says after a flush in which everything was sent — in whatever language.
    let back = await away(page);
    await queue(page, clean, 1);
    await back();
    await expect.poll(() => atTheDoor, RETURNS).toContain(clean);
    const whileSending = await said(page);
    open();
    await expect.poll(() => said(page)).not.toBe(whileSending);
    const allWereSent = await said(page);
    expect(allWereSent).not.toBe('');

    // BR-01's scenario: the first is refused, the one behind it is sent.
    shut = new Promise<void>((resolve) => (open = resolve));
    back = await away(page);
    await queue(page, refusedText, 1);
    await queue(page, later, 2);
    await back();
    await expect.poll(() => atTheDoor, RETURNS).toContain(later);
    const whileSendingAgain = await said(page);
    open();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    await expect.poll(() => said(page)).not.toBe(whileSendingAgain);
    expect(await said(page)).not.toBe(allWereSent);
    await expect(announcement).toHaveAttribute('data-kind', 'flush_attention');
    await expect(page.getByTestId('flush-failure-banner')).toHaveCount(1);

    // And a clean flush after it says "all sent" again.
    back = await away(page);
    await queue(page, last, 1);
    await back();
    await expect(announcement).toHaveAttribute('data-kind', 'flushed', RETURNS);
    await expect(announcement).toHaveText(allWereSent);
});

// W-13
test('Doc 07 FR-29: two tabs of one person - only one of them sends a waiting reply', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const other = await secondTab(context, THREAD);
    const reply = `one reply, two tabs ${RUN}`;
    // The first reply that reaches the door waits there: its tab is in the middle of sending.
    let open: () => void = () => undefined;
    const shut = new Promise<void>((resolve) => (open = resolve));
    let atTheDoor = 0;
    await context.route(REPLY_DOOR, async (route) => {
        atTheDoor += 1;
        if (atTheDoor === 1) {
            await shut;
        }
        await route.continue();
    });

    const [back, otherBack] = [await away(page), await away(other)];
    await queue(page, reply, 1);
    await other.evaluate(() => window.__inboxOffline.refreshMirror());
    await expect.poll(async () => (await machine(other)).queued).toBe(1);

    await back();
    await expect.poll(() => atTheDoor, RETURNS).toBe(1);
    await otherBack();
    await expect.poll(async () => (await machine(other)).state, RETURNS).toBe('online');
    // The second tab has had its turn to act: it either sent the same reply too, or it waits
    // for the first tab to finish.
    await expect
        .poll(async () => atTheDoor > 1 || (await machine(other)).lockWait === true, RETURNS)
        .toBe(true);

    open();
    await expect
        .poll(async () => [(await machine(page)).queued, (await machine(other)).queued], RETURNS)
        .toEqual([0, 0]);
    await idle(other);
    expect(of(sent, reply)).toHaveLength(1);
    expect(sent).toHaveLength(1);
    expect((await machine(other)).lockWait).toBe(false);
    await expect(other.getByTestId('queued-send-chip')).toHaveCount(0);
});

// W-14
test('Doc 07 FS-05: rows stored before this repair are never sent - counted, deleted, reported', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await page.route(REPLY_DOOR, (route) => created(route));
    await page.route(NOTE_DOOR, (route) => created(route));

    // A waiting reply as the page stored it before this repair: no owner, no sign-in.
    await page.evaluate(
        ({ conversationId, body }) =>
            new Promise<void>((resolve, reject) => {
                const request = indexedDB.open('inbox-send-queue', 1);
                request.onupgradeneeded = () => {
                    if (!request.result.objectStoreNames.contains('sends')) {
                        request.result.createObjectStore('sends', { keyPath: 'id' });
                    }
                };
                request.onerror = () => reject(new Error('the old database did not open'));
                request.onsuccess = () => {
                    const db = request.result;
                    const tx = db.transaction('sends', 'readwrite');
                    tx.objectStore('sends').put({
                        id: 'fixture-row-from-before-the-repair',
                        conversationId,
                        mode: 'reply',
                        body,
                        then: null,
                        queuedAt: Date.now(),
                    });
                    tx.oncomplete = () => {
                        db.close();
                        resolve();
                    };
                    tx.onerror = () => reject(new Error('the old row was not written'));
                };
            }),
        { conversationId: conversation, body: `stored before the repair ${RUN}` },
    );

    await reload(page);
    // The new page has dealt with it: it either sent it, or says that it could not be kept.
    const notice = page.getByTestId('sends-lost-notice');
    await expect
        .poll(async () => sent.length > 0 || (await notice.isVisible()), RETURNS)
        .toBe(true);
    expect(sent).toEqual([]);
    await expect(notice).toBeVisible();
    await expect(notice).toContainText('1');
    const after = await machine(page);
    expect([after.queued, after.lost]).toEqual([0, 1]);
    expect(
        await page.evaluate(async () =>
            (await indexedDB.databases()).some((db) => db.name === 'inbox-send-queue'),
        ),
    ).toBe(false);
    await idle(page);
    expect(sent).toEqual([]);
});

// W-15 — the page before this repair fails here ONLY because nothing callable counts or
// deletes the kept texts (clearOfflineStore() had no caller and no count helper existed):
// the first thing that fails there is the call to signOutWarning() itself.
test('Doc 07 SEC-03: clearOfflineStore deletes every kept text of the person and the warning states the count', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const back = await away(page);
    await queue(page, `deleted at sign-out, one ${RUN}`, 1);
    await queue(page, `deleted at sign-out, two ${RUN}`, 2);
    expect((await machine(page)).queued).toBe(2);

    const warning = await page.evaluate(() =>
        (window as unknown as Seams).__inboxOffline.signOutWarning(),
    );
    expect(warning?.count).toBe(2);
    expect(warning?.text).toContain('2');

    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.clearStore());
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    expect(await stored(page)).toEqual([]);
    expect((await machine(page)).queued).toBe(0);

    // Deleted is deleted: nothing goes out when the page is back.
    await back();
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await idle(page);
    expect(sent).toEqual([]);
    expect(
        await page.evaluate(() => (window as unknown as Seams).__inboxOffline.signOutWarning()),
    ).toBeNull();
});

// W-16
test('Doc 07 FR-29: after a temporary server error the waiting send goes out by itself — nobody has to press anything', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    // The page's own timer, with its waits shortened — asked for only if the page has them:
    // the page before this repair deletes the send at the 503 and must fail on that.
    await page.evaluate(() =>
        (window as unknown as OlderSeams).__inboxOffline.setRetrySteps?.([50, 50, 50, 50], 50),
    );
    const reply = `goes out by itself ${RUN}`;
    let answers = 0;
    await page.route(REPLY_DOOR, async (route) => {
        answers += 1;
        if (answers === 1) {
            await problem(route, 503, 'service_unavailable');
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();

    await expect.poll(() => of(sent, reply).length, RETURNS).toBe(2);
    const [first, again] = of(sent, reply);
    expect(typeof first?.key).toBe('string');
    expect(again?.key).toBe(first?.key);
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect((await machine(page)).failures).toEqual([]);
    await expect(page.getByTestId('flush-failure-banner')).toHaveCount(0);
    expect(sent).toHaveLength(2);
});

// W-17
test('Doc 07 FR-29: the wait after a temporary error is kept by a second tab and by a reload', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimer(page);
    const reply = `the server asked for two minutes ${RUN}`;
    let serverDown = true;
    await context.route(REPLY_DOOR, async (route) => {
        if (serverDown) {
            await problem(route, 503, 'service_unavailable', { 'Retry-After': '120' });
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    const waiting = page.getByTestId('server-waiting-line');
    const refused = page.getByTestId('flush-failure-banner');
    await expect(waiting.or(refused).first()).toBeVisible(RETURNS);
    await expect(refused).toHaveCount(0);
    await noRetryTimerFor(page);
    expect(sent).toHaveLength(1);
    await expect.poll(async () => (await machine(page)).sendRetry?.attempts).toBe(1);
    expect((await machine(page)).sendRetry?.delayMs).toBe(120_000);

    // A second tab starts, sees the waiting reply, and does what a page does by itself.
    const other = await secondTab(context, THREAD);
    await expect(other.getByTestId('queued-send-chip')).toHaveCount(1);
    await other.evaluate(() => window.__inboxOffline.up());
    await idle(other);
    expect(sent).toHaveLength(1);

    // And the first tab is reloaded: a new page, the same wait.
    await reload(page);
    await noRetryTimerFor(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(1);
    await idle(page);
    expect(sent).toHaveLength(1);
    await expect(waiting).toBeVisible();

    // Two minutes later the server is back.
    serverDown = false;
    await page.evaluate(() =>
        (window as unknown as Seams).__inboxOffline.advanceSendClock(121_000),
    );
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    expect(sent).toHaveLength(2);
    expect(typeof sent[0]?.key).toBe('string');
    expect(sent[1]?.key).toBe(sent[0]?.key);
    await expect.poll(async () => (await machine(other)).queued).toBe(0);
    await expect(other.getByTestId('queued-send-chip')).toHaveCount(0);
});

// W-18
test('Doc 07 SEC-03: kept texts in every state are counted by the sign-out warning and deleted by clearOfflineStore', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const [refusedText, heldText] = [`kept: refused ${RUN}`, `kept: held ${RUN}`];
    const waitingText = `kept: still waiting ${RUN}`;
    // One refusal, one "resolved meanwhile" — and before the third is answered the
    // connection is gone again, so that one simply still waits.
    let backAgain: () => Promise<void> = () => Promise.resolve();
    await page.route(REPLY_DOOR, async (route) => {
        const text = textAt(route);
        if (text === refusedText) {
            await problem(route, 403, 'forbidden');
            return;
        }
        if (text === heldText) {
            await problem(route, 409, 'reopen_confirmation_required');
            return;
        }
        backAgain = await syncHeld(page);
        await route.abort('failed');
    });

    const back = await away(page);
    await queue(page, refusedText, 1);
    await queue(page, heldText, 2);
    await queue(page, waitingText, 3);
    await back();

    const dialog = page.getByTestId('held-send-dialog');
    await expect(dialog).toBeVisible(RETURNS);
    await expect(dialog).toHaveAttribute('data-reason', 'ticket_resolved');
    await expect(page.getByTestId('flush-failure-banner')).toHaveCount(1);
    await expect.poll(() => of(sent, waitingText).length, RETURNS).toBe(1);
    await expect.poll(async () => (await machine(page)).state).toBe('reconnecting');
    await expect(
        page.locator('[data-testid="queued-send-chip"][data-state="offline"]'),
    ).toHaveCount(1);
    const kept = await machine(page);
    expect([kept.refusedCount, kept.held, kept.queued]).toEqual([1, 1, 1]);
    expect((await stored(page)).map((row) => row.state).sort()).toEqual([
        'needs_decision',
        'refused',
        'waiting',
    ]);

    // All three would be deleted, so all three are counted.
    const warning = await page.evaluate(() =>
        (window as unknown as Seams).__inboxOffline.signOutWarning(),
    );
    expect(warning?.count).toBe(3);
    expect(warning?.text).toContain('3');

    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.clearStore());
    expect(await stored(page)).toEqual([]);
    await expect(dialog).toHaveCount(0);
    await expect(page.getByTestId('flush-failure-banner')).toHaveCount(0);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    const cleared = await machine(page);
    expect([cleared.refusedCount, cleared.held, cleared.queued]).toEqual([0, 0, 0]);

    // Back online nothing of it goes out.
    const posted = sent.length;
    await backAgain();
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await idle(page);
    expect(sent).toHaveLength(posted);
    expect(
        await page.evaluate(() => (window as unknown as Seams).__inboxOffline.signOutWarning()),
    ).toBeNull();
});

// W-19
test("Doc 07 FR-29: an answer that is not a clear 'sent' (200 without a message id) keeps the waiting send", async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimer(page);
    const reply = `answered with a page, not with a message ${RUN}`;
    let unclear = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (unclear) {
            await route.fulfill({ status: 200, contentType: 'text/html', body: '<html></html>' });
            return;
        }
        await route.continue();
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();

    // The page has decided what that answer means: "sent" (and counted), or "wait".
    const waiting = page.getByTestId('server-waiting-line');
    await expect
        .poll(async () => (await machine(page)).flushed > 0 || (await waiting.isVisible()), RETURNS)
        .toBe(true);
    const kept = await machine(page);
    expect([kept.queued, kept.flushed, kept.failures]).toEqual([1, 0, []]);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await noRetryTimerFor(page);
    expect(kept.sendRetry?.attempts).toBe(1);

    unclear = false;
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    expect(sent).toHaveLength(2);
    expect(sent[1]?.key).toBe(sent[0]?.key);
    expect((await machine(page)).failures).toEqual([]);
});

// W-20
test('Doc 07 BR-02 / N-04: a kept NOTE is never put into a customer reply, and a kept reply never into a note — an empty box takes the text in its own mode', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [note, reply] = [`a kept internal note ${RUN}`, `a kept customer reply ${RUN}`];
    const typed = `typed in the other mode ${RUN}`;
    await page.route(NOTE_DOOR, (route) => problem(route, 403, 'forbidden'));
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));
    const input = page.getByTestId('composer-input');
    const refused = page.getByTestId('flush-failure-banner');
    const hint = page.getByTestId('restore-mode-hint');

    const back = await away(page);
    await page.getByTestId('mode-note').click();
    await queue(page, note, 1);
    await page.getByTestId('mode-reply').click();
    await queue(page, reply, 2);
    await back();
    await expect(refused).toHaveCount(2, RETURNS);

    // The kept NOTE (the older notice) and a reply box that holds text: nothing moves.
    await input.fill(typed);
    await refused.first().getByTestId('flush-failure-restore').click();
    await expect(hint).toBeVisible();
    await expect(input).toHaveValue(typed);
    await expect(page.getByTestId('mode-reply')).toHaveAttribute('aria-selected', 'true');
    await expect(refused).toHaveCount(2);
    expect(await stored(page)).toHaveLength(2);

    // The kept REPLY and a note box that holds text: nothing moves either.
    await input.fill('');
    await page.getByTestId('mode-note').click();
    await input.fill(typed);
    await refused.nth(1).getByTestId('flush-failure-restore').click();
    await expect(hint).toBeVisible();
    await expect(input).toHaveValue(typed);
    await expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');
    expect(await stored(page)).toHaveLength(2);

    // An EMPTY box takes the kept reply — and becomes a reply box for it.
    await input.fill('');
    await refused.nth(1).getByTestId('flush-failure-restore').click();
    await expect(input).toHaveValue(reply);
    await expect(page.getByTestId('mode-reply')).toHaveAttribute('aria-selected', 'true');
    await expect(refused).toHaveCount(1);

    // And the kept note, into an empty box, makes it a note box.
    await input.fill('');
    await refused.getByTestId('flush-failure-restore').click();
    await expect(input).toHaveValue(note);
    await expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');
    await expect.poll(() => stored(page)).toEqual([]);

    await input.fill('');
    await page.getByTestId('mode-reply').click();
    await noDraftLeft(page, conversation);
});

// W-21
test('Doc 07 FR-29: a request that never ends is given up after the time limit — the send is kept, and the next try can go out', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimerFor(page);
    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.setSendTimeout(400));
    const reply = `the server never answers this one ${RUN}`;
    let silent = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (silent) return; // never answered
        await created(route);
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();

    await expect.poll(async () => (await machine(page)).sendRetry?.attempts, RETURNS).toBe(1);
    await idle(page); // the flush ended: nothing holds this person's lock
    const kept = await machine(page);
    expect([kept.queued, kept.failures, kept.serverWaiting]).toEqual([1, [], true]);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);

    silent = false;
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    expect(of(sent, reply)).toHaveLength(2);
    expect(of(sent, reply)[1]?.key).toBe(of(sent, reply)[0]?.key);
});

// W-22
test('Doc 07 FR-29 ruling D through the waiting list: a changed text that waited names the first one, and the agent is told only when that one had arrived', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const [first, changed, third, fourth] = [
        `first, answer lost ${RUN}`,
        `changed while away ${RUN}`,
        `third, answer lost ${RUN}`,
        `fourth, changed while away ${RUN}`,
    ];
    const lostOnes = new Set([first, third]);
    let lost = 0;
    await page.route(REPLY_DOOR, async (route) => {
        const text = textAt(route);
        if (lostOnes.has(text)) {
            lost += 1;
            await route.abort('failed');
            return;
        }
        // The first text HAD arrived; the third had not.
        await created(route, { key: 'k', arrived: text === changed, message_id: null });
    });
    const notice = page.getByTestId('previous-sent-notice');

    await page.getByTestId('composer-input').fill(first);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 1);
    let back = await away(page);
    await queue(page, changed, 1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect(of(sent, changed)[0]?.supersedes).toBe(of(sent, first)[0]?.key);
    await expect(notice).toBeVisible();
    await page.getByTestId('previous-sent-close').click();
    await expect(notice).toHaveCount(0);

    await page.getByTestId('composer-input').fill(third);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 2);
    back = await away(page);
    await queue(page, fourth, 1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect(of(sent, fourth)[0]?.supersedes).toBe(of(sent, third)[0]?.key);
    await expect(notice).toHaveCount(0);
});

// W-23
test('Doc 07 FR-29: a reply that waits in one tab is sent by another tab of the same person that is online — "will send by itself" is true in every tab', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await context.route(REPLY_DOOR, (route) => created(route));
    await openThread(page, THREAD);
    const other = await context.newPage();
    await other.setViewportSize(V1440);
    await other.goto('/inbox');
    await dismissCoachMarks(other);
    await expect(other.locator('[data-ticket]').first()).toBeVisible();
    expect((await machine(other)).state).toBe('online');
    const reply = `queued in a tab that stays away ${RUN}`;

    // This tab loses its connection and does not get it back; the reply waits.
    await away(page);
    await page.getByTestId('composer-input').fill(reply);
    await page.getByTestId('composer-send').click();

    // Nobody presses anything in the other tab.
    await expect.poll(() => of(sent, reply).length, RETURNS).toBe(1);
    await expect.poll(() => stored(other)).toEqual([]);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    expect((await machine(page)).state).toBe('reconnecting');
});

// W-24
test('Doc 07 BR-01: "put the text back" for a conversation that can no longer be opened loses nothing — the text stays kept and is shown', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `refused, and its conversation is gone ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 404, 'resource_not_found'));
    const refused = page.getByTestId('flush-failure-banner');

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect(refused).toHaveCount(1, RETURNS);

    // The conversation left the agent's scope: its thread answers "not found" (C-10).
    await page.route(`**/inbox/thread/${conversation}`, (route) =>
        problem(route, 404, 'resource_not_found'),
    );
    await reload(page);
    await expect(refused).toHaveCount(1);
    await refused.getByTestId('flush-failure-restore').click();

    // No reply box to put it into: the text is shown here instead, and it is still kept.
    await expect(page.getByTestId('stranded-text')).toHaveText(reply);
    await expect(page.getByTestId('composer')).toHaveCount(0);
    expect(await stored(page)).toHaveLength(1);
    await expect(refused.getByTestId('flush-failure-restore')).toHaveCount(0);

    // Only the agent's own press deletes it.
    await deleteKept(page, page.getByTestId('stranded-delete'));
    await expect.poll(() => stored(page)).toEqual([]);
    await expect(page.getByTestId('stranded-text')).toHaveCount(0);
});

// W-25
test('Doc 07 SEC-03: a text deleted at sign-out stays deleted — an answer that arrives late does not bring it back', async ({
    page,
}) => {
    await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const reply = `in flight when its writer signs out ${RUN}`;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect.poll(() => flying.length, RETURNS).toBe(1);

    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.clearStore());
    expect(await stored(page)).toEqual([]);

    // Now the server answers the request that was on its way: "try again later".
    await problem(flying[0] as Route, 503, 'server_error');
    await idle(page);
    expect(await stored(page)).toEqual([]);
    const after = await machine(page);
    expect([after.queued, after.setAside, after.held, after.refusedCount]).toEqual([0, 0, 0, 0]);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
});

// W-26
test('Doc 07 FR-29 ruling D: after TWO changes the third text names both earlier keys', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [first, second, third] = [
        `one ${RUN}`,
        `one, changed ${RUN}`,
        `one, changed twice ${RUN}`,
    ];
    let lost = 0;
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) !== third) {
            lost += 1;
            await route.abort('failed');
            return;
        }
        await created(route, { key: 'k', arrived: true, message_id: null });
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 1);
    await input.fill(second);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 2);
    await input.fill(third);
    await page.getByTestId('composer-send').click();

    await expect(input).toHaveValue('');
    expect(of(sent, third)[0]?.supersedes).toEqual([
        of(sent, first)[0]?.key,
        of(sent, second)[0]?.key,
    ]);
    await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
    await noDraftLeft(page, conversation);
});

// W-27
test('Doc 06 EC-08: "reopen and send" sends the ONE reply the agent was shown — a second held reply is its own question', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const [shown, behind] = [`held, shown first ${RUN}`, `held, behind it ${RUN}`];
    await page.route(REPLY_DOOR, async (route) => {
        const posted = route.request().postDataJSON() as Posted;
        if (posted.confirm_reopen === true) {
            await created(route);
            return;
        }
        await problem(route, 409, 'reopen_confirmation_required');
    });
    const dialog = page.getByTestId('held-send-dialog');

    const back = await away(page);
    await queue(page, shown, 1);
    await queue(page, behind, 2);
    await back();
    await expect(dialog).toBeVisible(RETURNS);
    await expect.poll(async () => (await machine(page)).held).toBe(2);
    await expect(page.getByTestId('held-send-text')).toHaveText(shown);

    await page.getByTestId('held-send-confirm').click();
    await expect.poll(() => sent.filter((one) => one.confirmReopen).length).toBe(1);
    await expect(page.getByTestId('held-send-text')).toHaveText(behind);
    await idle(page);
    expect(sent.filter((one) => one.confirmReopen).map((one) => one.body)).toEqual([shown]);

    // The second one is the agent's own decision too.
    await page.getByTestId('held-send-discard').click();
    await expect(dialog).toHaveCount(0);
    await expect.poll(() => stored(page)).toEqual([]);
});

// W-28
for (const answer of ['sent', 'refused', 'no answer'] as const) {
    test(`Doc 07 BR-01: what the agent types while an earlier send is still on its way stays in the box when that send is answered (${answer}), and can then be sent`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        const [note, reply] = [`slow note, ${answer} ${RUN}`, `typed meanwhile, ${answer} ${RUN}`];
        const flying: Route[] = [];
        await page.route(NOTE_DOOR, (route) => {
            flying.push(route);
        });
        await page.route(REPLY_DOOR, (route) => created(route));
        const input = page.getByTestId('composer-input');

        await page.getByTestId('mode-note').click();
        await input.fill(note);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => flying.length).toBe(1);

        // The note is on its way. The agent goes on: a reply to the customer.
        await page.getByTestId('mode-reply').click();
        await input.fill(reply);

        // A press that could only be ignored is not offered: the menu waits like the button.
        await page.getByTestId('split-toggle').click();
        // (soft: the test goes on, so that a page which also loses the text shows both.)
        await expect.soft(page.getByTestId('send-resolve')).toBeDisabled({ timeout: 2_000 });
        await expect.soft(page.getByTestId('send-pending')).toBeDisabled({ timeout: 2_000 });
        await expect.soft(page.getByTestId('composer-send')).toBeDisabled({ timeout: 2_000 });
        if (await page.getByTestId('split-menu').isVisible()) {
            await page.getByTestId('split-toggle').click();
        }

        if (answer === 'sent') await created(flying[0] as Route);
        if (answer === 'refused') await problem(flying[0] as Route, 403, 'forbidden');
        if (answer === 'no answer') await (flying[0] as Route).abort('failed');

        // The answer is in: the newer text is untouched, and now it can be sent.
        await expect(page.getByTestId('composer-send')).toBeEnabled();
        await expect(input).toHaveValue(reply);
        await page.getByTestId('split-toggle').click();
        await page.getByTestId('send-resolve').click();
        await expect.poll(() => of(sent, reply).length).toBe(1);
        expect(of(sent, reply)[0]?.door).toBe('reply');
        await expect(input).toHaveValue('');
        expect(of(sent, note)).toHaveLength(1);
        await noDraftLeft(page, conversation);
    });
}

// W-29
test('Doc 07 BR-01: the answer to a send removes the SENT text only — a longer text that merely begins with it is not cut', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, grown, more] = [`ok ${RUN}`, `ok ${RUN}ay, thank you`, 'and one more thing'];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    // The agent turns the sent word into another one while it is on its way.
    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await input.fill(grown);
    await created(flying[0] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(grown);

    // The agent goes on writing BELOW the sent text: only the sent part leaves.
    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(2);
    await input.fill(`${first}\n${more}`);
    await created(flying[1] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(more);

    // The agent goes on in the SAME line: that is their new text, and nothing of it is cut.
    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(3);
    await input.fill(`${first} for waiting, it is approved`);
    await created(flying[2] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(`${first} for waiting, it is approved`);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-30
test('Doc 07 BR-01: a direct send that is not answered "sent" says so in the reply box — the text stays, and the same press again is the same send', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const reply = `a direct send the server could not take ${RUN}`;
    let answer: 'error' | 'nothing' | 'refused' | 'sent' = 'error';
    await page.route(REPLY_DOOR, async (route) => {
        if (answer === 'error') await problem(route, 503, 'server_error');
        if (answer === 'nothing') await route.abort('failed');
        if (answer === 'refused') await problem(route, 403, 'forbidden');
        if (answer === 'sent') await created(route);
    });
    const input = page.getByTestId('composer-input');
    const line = page.getByTestId('send-failed-line');
    const press = async (): Promise<void> => {
        const before = of(sent, reply).length;
        await page.getByTestId('composer-send').click();
        await expect.poll(() => of(sent, reply).length).toBe(before + 1);
        await expect(page.getByTestId('composer-send')).toBeEnabled();
    };

    await input.fill(reply);
    await press();
    await expect(line).toBeVisible();
    await expect(line).toHaveAttribute('data-kind', 'temporary');
    await expect(line).toHaveAttribute('role', 'alert');
    await expect(input).toHaveValue(reply);
    // Not a waiting send: nothing goes out by itself behind the agent's back.
    expect((await machine(page)).queued).toBe(0);

    answer = 'nothing';
    await press();
    await expect(line).toHaveAttribute('data-kind', 'temporary');
    await expect(input).toHaveValue(reply);

    answer = 'refused';
    await press();
    await expect(line).toHaveAttribute('data-kind', 'refused');
    await expect(line).toContainText(SAID.forbidden as string);
    await expect(input).toHaveValue(reply);

    answer = 'sent';
    await press();
    await expect(line).toHaveCount(0);
    await expect(input).toHaveValue('');
    // One text, one key: the server answers the four presses as one send.
    expect(new Set(of(sent, reply).map((one) => one.key)).size).toBe(1);
    expect(of(sent, reply)).toHaveLength(4);
    await noDraftLeft(page, conversation);
});

// W-31
test('Doc 06 EC-08: the reopen question after a direct send is about the reply that was sent — "send" sends THAT text, and a newer text in the box is not touched', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [alone, first, newer] = [
        `sent into a resolved ticket ${RUN}`,
        `sent into a resolved ticket, then the agent went on ${RUN}`,
        `typed before the question came ${RUN}`,
    ];
    const flying: Route[] = [];
    let hold = true;
    await page.route(REPLY_DOOR, async (route) => {
        if ((route.request().postDataJSON() as Posted).confirm_reopen === true) {
            await created(route);
        } else if (hold) {
            flying.push(route);
        } else {
            await problem(route, 409, 'reopen_confirmation_required');
        }
    });
    const input = page.getByTestId('composer-input');
    const reopened = (): Sent[] => sent.filter((one) => one.confirmReopen);

    // The box still holds the reply: the question is asked right there, with its text.
    await input.fill(alone);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await problem(flying[0] as Route, 409, 'reopen_confirmation_required');
    await expect(page.getByTestId('reopen-dialog')).toBeVisible();
    await expect(page.getByTestId('reopen-text')).toHaveText(alone);
    await page.getByTestId('reopen-confirm').click();
    await expect.poll(() => reopened().length).toBe(1);
    expect(reopened()[0]?.body).toBe(alone);
    await expect(page.getByTestId('reopen-dialog')).toHaveCount(0);
    await expect(input).toHaveValue('');

    // The agent wrote something else before the question came.
    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(2);
    await input.fill(newer);
    hold = false;
    await problem(flying[1] as Route, 409, 'reopen_confirmation_required');

    // The question shows the reply it is about; the box keeps what the agent is writing.
    const dialog = page.getByTestId('held-send-dialog');
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('held-send-text')).toHaveText(first);
    await expect(input).toHaveValue(newer);
    await page.getByTestId('held-send-confirm').click();
    await expect.poll(() => reopened().length).toBe(2);
    expect(reopened()[1]?.body).toBe(first);
    expect(reopened()[1]?.door).toBe('reply');
    await expect(dialog).toHaveCount(0);
    await expect(input).toHaveValue(newer);
    await expect.poll(() => stored(page)).toEqual([]);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-32
test('Doc 04 FR-20: a text typed while an earlier reply is on its way keeps its saved draft when that reply is sent', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, newer] = [
        `first, slow to arrive ${RUN}`,
        `written while the first was on its way ${RUN}`,
    ];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await input.fill(newer);
    await expect.poll(() => savedDraft(page, conversation)).toBe(newer);

    // The real server takes the first reply now — and clears the draft with it.
    await letThrough(flying[0] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(newer);
    // The newer text is saved again: it is still there after the agent comes back.
    await expect.poll(() => savedDraft(page, conversation)).toBe(newer);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(newer);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-33
test('Doc 04 T-03: the agent leaves and comes back while a reply is on its way — the sent text leaves the box, and the customer gets it once', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const reply = `sent, then the agent looked at another ticket ${RUN}`;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);

    // Away and back: as far as the server knows the text is still a draft.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);

    await letThrough(flying[0] as Route);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
    // One request went out, and the box offers nothing to send a second time.
    expect(of(sent, reply)).toHaveLength(1);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await page.getByTestId('composer-send').click();
    expect(of(sent, reply)).toHaveLength(1);
});

// W-34
test('Doc 07 BR-01: a send that fails after the agent has opened another conversation is not lost — the waiting list takes it, or asks', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const [note, reply] = [
        `a note, failed after leaving ${RUN}`,
        `a reply, resolved meanwhile ${RUN}`,
    ];
    const flying: Route[] = [];
    let hold = true;
    await page.route(NOTE_DOOR, async (route) => {
        if (hold) flying.push(route);
        else await created(route);
    });
    await page.route(REPLY_DOOR, async (route) => {
        if (hold) flying.push(route);
        else await problem(route, 409, 'reopen_confirmation_required');
    });
    const input = page.getByTestId('composer-input');

    // A note: the server fails after the agent has moved on.
    await page.getByTestId('mode-note').click();
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    hold = false;
    await problem(flying[0] as Route, 503, 'server_error');
    // Nobody is there to press again: the waiting list sends it, under the same key.
    await expect.poll(() => of(sent, note).length).toBe(2);
    expect(of(sent, note)[1]?.key).toBe(of(sent, note)[0]?.key);
    expect(of(sent, note)[1]?.door).toBe('note');
    await expect.poll(() => stored(page)).toEqual([]);

    // A reply: the ticket was resolved, and the agent has moved on before the question came.
    hold = true;
    await openRow(page, THREAD);
    await page.getByTestId('mode-reply').click();
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(2);
    await leaveTo(page, OTHER_THREAD);
    hold = false;
    await problem(flying[1] as Route, 409, 'reopen_confirmation_required');
    await expect(page.getByTestId('held-send-notice')).toBeVisible();
    await page.getByTestId('held-send-open').click();
    await expect(page.getByTestId('held-send-text')).toHaveText(reply);
    await page.getByTestId('held-send-discard').click();
    await expect.poll(() => stored(page)).toEqual([]);
});

// W-35
test('Doc 07 BR-01: a direct send that never gets an answer is given up after the time limit and says so — the box is free again', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.setSendTimeout(500));
    const reply = `a direct send into silence ${RUN}`;
    let silent = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (silent) return; // never answered
        await created(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('composer-send')).toBeDisabled();
    await expect(page.getByTestId('send-failed-line')).toHaveAttribute('data-kind', 'temporary');
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(reply);

    silent = false;
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    expect(of(sent, reply)).toHaveLength(2);
    expect(of(sent, reply)[1]?.key).toBe(of(sent, reply)[0]?.key);
    await noDraftLeft(page, conversation);
});

// W-36
test('Doc 07 BR-01: "put the text back" pressed twice puts the text back once', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `refused, put back with a double press ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));
    const refused = page.getByTestId('flush-failure-banner');
    const input = page.getByTestId('composer-input');

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect(refused).toHaveCount(1, RETURNS);

    await input.fill('typed meanwhile');
    await refused.getByTestId('flush-failure-restore').evaluate((button: HTMLElement) => {
        button.click();
        button.click();
    });
    await expect(refused).toHaveCount(0);
    await expect(input).toHaveValue(`typed meanwhile\n\n${reply}`);
    await expect.poll(() => stored(page)).toEqual([]);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-37
test('Doc 04 T-03: a reply that waits to be sent does not come back into the reply box as a draft', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const reply = `saved as a draft, then queued ${RUN}`;
    let serverUp = false;
    await page.route(REPLY_DOOR, async (route) => {
        if (serverUp) await created(route);
        else await problem(route, 503, 'server_error');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);

    // Away: the reply goes to the waiting list, and the draft cannot be cleared from here.
    const draftDoor = '**/inbox/thread/*/draft';
    const cut = (route: Route): Promise<void> =>
        route.request().method() === 'PATCH' ? route.abort('failed') : route.continue();
    await page.route(draftDoor, cut);
    const back = await away(page);
    const clearFailed = page.waitForEvent(
        'requestfailed',
        (request) => request.method() === 'PATCH' && request.url().endsWith('/draft'),
    );
    await queue(page, reply, 1);
    await clearFailed; // the page's own attempt to clear the draft has failed
    await page.unroute(draftDoor, cut);
    await back();
    await expect.poll(async () => (await machine(page)).sendRetry?.attempts, RETURNS).toBe(1);
    expect(await savedDraft(page, conversation)).toBe(reply);

    // The agent reloads and opens the conversation again: the reply still waits — once.
    await reload(page);
    await noRetryTimerFor(page);
    await openRow(page, THREAD);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);

    serverUp = true;
    await flushNow(page);
    await expect.poll(async () => (await machine(page)).queued).toBe(0);
    expect(new Set(of(sent, reply).map((one) => one.key)).size).toBe(1);
});

// W-38
test('N-04 / Doc 04 FR-20: a note that is being written is never saved as a customer-reply draft, and never handed to another tab', async ({
    page,
    context,
}) => {
    const conversation = await openThread(page, THREAD);
    const tab = await secondTab(context, THREAD);
    const [begun, note] = [`a reply, just begun ${RUN}`, `INTERNAL - not for the customer ${RUN}`];
    const drafts: (string | null)[] = [];
    page.on('request', (request) => {
        if (request.method() === 'PATCH' && request.url().endsWith('/draft')) {
            drafts.push((request.postDataJSON() as { body: string | null }).body);
        }
    });
    const input = page.getByTestId('composer-input');

    // The agent begins a reply and - before the page has saved it - switches to a note.
    await input.fill(begun);
    await page.getByTestId('mode-note').click();
    await input.fill(note);

    // What is saved as the reply draft is the reply text, as it was. Never the note.
    await expect.poll(() => drafts).toEqual([begun]);
    await input.fill(`${note} - and more`);
    await page.waitForTimeout(1_500); // longer than the page waits before it saves a draft
    expect(drafts).toEqual([begun]);
    expect(await savedDraft(page, conversation)).toBe(begun);
    await expect(tab.getByTestId('composer-input')).toHaveValue(begun);

    // The note is given up in the reply box: the saved reply that waited behind it is shown.
    await page.getByTestId('mode-reply').click();
    await input.fill('');
    await expect(input).toHaveValue(begun);
    expect(drafts).toEqual([begun]);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-39
test('Doc 04 FR-20: a reply that is sent late never clears the draft of the text written after it - directly, and through the waiting list', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const [first, newer, third] = [
        `first, slow to arrive ${RUN}`,
        `written after the first ${RUN}`,
        `written while the second waited ${RUN}`,
    ];
    const flying: Route[] = [];
    const hold = (route: Route): void => {
        flying.push(route);
    };
    await page.route(REPLY_DOOR, hold);
    const input = page.getByTestId('composer-input');
    const draftDoor = '**/inbox/thread/*/draft';
    // From here on the page can save no draft: what the SERVER does with it is the subject.
    const cut = (route: Route): Promise<void> =>
        route.request().method() === 'PATCH' ? route.abort('failed') : route.continue();

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await input.fill(newer);
    await expect.poll(() => savedDraft(page, conversation)).toBe(newer);
    await page.route(draftDoor, cut);
    await letThrough(flying[0] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    expect(await savedDraft(page, conversation)).toBe(newer);
    await page.unroute(draftDoor, cut);
    await page.unroute(REPLY_DOOR, hold);

    // The same through the waiting list: the second reply waits, the agent writes a third.
    const back = await away(page);
    await queue(page, newer, 1);
    await input.fill(third);
    await expect.poll(() => savedDraft(page, conversation)).toBe(third);
    await page.route(draftDoor, cut);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect(await savedDraft(page, conversation)).toBe(third);
    await expect(input).toHaveValue(third);
    await page.unroute(draftDoor, cut);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-40
test('Doc 04 T-03: once a waiting reply is sent, a reply box that shows exactly that text lets go of it - the box on screen, and the box opened later', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    await page.route(REPLY_DOOR, (route) => created(route));
    const [onScreen, later] = [`waits, and stands in the box ${RUN}`, `waits, box closed ${RUN}`];
    const input = page.getByTestId('composer-input');
    const waiting = async (): Promise<number> => (await machine(page)).queued;

    // The same text stands in the box again while it waits (pasted, or saved as a draft).
    let back = await away(page);
    await queue(page, onScreen, 1);
    await input.fill(onScreen);
    await back();
    await expect.poll(waiting, RETURNS).toBe(0);
    await expect(input).toHaveValue('');

    // And when the agent is in another conversation at the moment it goes out.
    back = await away(page);
    await queue(page, later, 1);
    await input.fill(later);
    await expect.poll(() => savedDraft(page, conversation)).toBe(later);
    await leaveTo(page, OTHER_THREAD);
    await back();
    await expect.poll(waiting, RETURNS).toBe(0);
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
    expect([of(sent, onScreen).length, of(sent, later).length]).toEqual([1, 1]);
});

// W-41
test('Doc 07 BR-01: "put the text back" loses nothing when the conversation can take no reply now - the text is shown and stays kept', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const reply = `refused, and the reply window has closed ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));
    const refused = page.getByTestId('flush-failure-banner');

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect(refused).toHaveCount(1, RETURNS);

    // The customer's reply window has closed meanwhile (Doc 05): the conversation still
    // opens, but its reply box takes no customer reply.
    await threadWith(page, (meta) => {
        meta.reply_window_state = 'expired';
    });
    await reload(page);
    await expect(refused).toHaveCount(1);
    await refused.getByTestId('flush-failure-restore').click();
    await expect(page.getByTestId('expired-card')).toBeVisible();

    // Nowhere to type it: the text is shown here instead, and it is still kept.
    await expect(page.getByTestId('stranded-text')).toHaveText(reply);
    expect(await stored(page)).toHaveLength(1);
    await expect(refused.getByTestId('flush-failure-restore')).toHaveCount(0);

    await deleteKept(page, page.getByTestId('stranded-delete'));
    await expect.poll(() => stored(page)).toEqual([]);
});

// W-42
test('Doc 07 FR-29 ruling D: "your first text was already sent" is said only when it was - a first text that is still on its way is called that', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const [first, changed] = [`first, answer lost ${RUN}`, `changed, first still queued ${RUN}`];
    let lost = 0;
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === first) {
            lost += 1;
            await route.abort('failed');
            return;
        }
        // The server holds the first text, but it has not left for the customer yet.
        await created(route, { key: 'k', arrived: false, waiting: true, message_id: null });
    });
    const notice = page.getByTestId('previous-sent-notice');

    await page.getByTestId('composer-input').fill(first);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, () => lost, 1);
    await page.getByTestId('composer-input').fill(changed);
    await page.getByTestId('composer-send').click();

    await expect(notice).toBeVisible();
    await expect(notice).toHaveAttribute('data-kind', 'waiting');
    await page.getByTestId('previous-sent-close').click();
    await expect(notice).toHaveCount(0);
});

// W-43
test('Doc 07 SEC-03: the two sign-out functions are called with the person they act for - without one they refuse loudly, never do nothing silently', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const back = await away(page);
    await queue(page, `kept until sign-out ${RUN}`, 1);
    const me = (await machine(page)).owner;

    const outcome = await page.evaluate(async (owner) => {
        const hook = (window as unknown as Seams).__inboxOffline;
        const said = async (run: () => Promise<unknown>): Promise<string> => {
            try {
                await run();
                return 'did not refuse';
            } catch (error) {
                return String(error);
            }
        };
        return {
            warningForNobody: await said(() => hook.signOutWarningFor('')),
            clearForNobody: await said(() => hook.clearStoreFor('')),
            keptAfterRefusals: (await hook.storedIds()).length,
            warning: await hook.signOutWarningFor(owner),
            // A person who keeps nothing on this device: nothing to warn about, nothing deleted.
            warningForAnother: await hook.signOutWarningFor('00000000-0000-7000-8000-00000000abcd'),
        };
    }, me);
    expect(outcome.warningForNobody).toContain('no person');
    expect(outcome.clearForNobody).toContain('no person');
    expect(outcome.keptAfterRefusals).toBe(1);
    expect(outcome.warning?.count).toBe(1);
    expect(outcome.warning?.text).toContain('1');
    expect(outcome.warningForAnother).toBeNull();

    await page.evaluate(
        (owner) => (window as unknown as Seams).__inboxOffline.clearStoreFor(owner),
        me,
    );
    expect(await stored(page)).toEqual([]);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    await back();
});

// W-44
test('Doc 07 BR-01: a box the agent emptied and filled again while a send was on its way is not cut when that send is answered', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, again] = [`Hi ${RUN}`, `Hi ${RUN}\nand this is a new reply`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // The agent clears the box and writes a new reply - which happens to begin the same way.
    await input.fill('');
    await input.fill(again);
    await created(flying[0] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(again);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-45
test('Doc 07 BR-01: a refused waiting send says whose conversation it was, whether it was a reply or a note, and why in words - and "Delete this text" asks before it deletes', async ({
    page,
}) => {
    // A customer chooses their own name (Telegram): signs that mean something to a text
    // replacement must come out as they are.
    const customer = 'Big $& Win $1';
    await threadWith(page, (meta) => {
        meta.customer_display_name = customer;
    });
    const conversation = await openThread(page, THREAD);
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));
    await page.route(NOTE_DOOR, (route) => problem(route, 403, 'forbidden'));
    const refused = page.getByTestId('flush-failure-banner');

    const back = await away(page);
    await queue(page, `a refused reply ${RUN}`, 1);
    await page.getByTestId('mode-note').click();
    await queue(page, `a refused note ${RUN}`, 2);
    await page.getByTestId('mode-reply').click();
    await back();
    await expect(refused).toHaveCount(2, RETURNS);

    for (const [index, kind] of (['reply', 'note'] as const).entries()) {
        const notice = refused.nth(index);
        await expect(notice).toHaveAttribute('data-mode', kind);
        // The sentence is words for a person. The stable code follows it as a reference,
        // in its own place (an older test of this page requires the code to stay visible).
        const line = notice.getByTestId('flush-failure-line');
        await expect(line).toContainText(customer);
        await expect(line).toContainText(SAID.forbidden as string);
        await expect(line).not.toContainText('forbidden');
        await expect(notice.getByTestId('flush-failure-code')).toHaveText('(forbidden)');
    }
    expect(await refused.nth(0).textContent()).not.toBe(await refused.nth(1).textContent());

    // One press deletes nothing: the page asks, and "no" keeps the text.
    await refused.first().getByTestId('flush-failure-close').click();
    await expect(page.getByTestId('kept-delete-confirm')).toBeVisible();
    expect(await stored(page)).toHaveLength(2);
    await page.getByTestId('kept-delete-no').click();
    await expect(page.getByTestId('kept-delete-confirm')).toHaveCount(0);
    expect(await stored(page)).toHaveLength(2);

    await deleteKept(page, refused.first().getByTestId('flush-failure-close'));
    await expect(refused).toHaveCount(1);
    await deleteKept(page, refused.getByTestId('flush-failure-close'));
    await expect.poll(() => stored(page)).toEqual([]);
    await noDraftLeft(page, conversation);
});

// W-46
test('Doc 06 EC-08: the question about a kept reply takes the keyboard focus and can be answered later - the reply stays kept and the way back is on the page', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const reply = `resolved while it waited, decided later ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 409, 'reopen_confirmation_required'));
    const dialog = page.getByTestId('held-send-dialog');
    const strip = page.getByTestId('held-send-waiting');

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect(dialog).toBeVisible(RETURNS);
    // The keyboard is in the question, on the answer that changes nothing.
    await expect(page.getByTestId('held-send-later')).toBeFocused();

    await page.getByTestId('held-send-later').click();
    await expect(dialog).toHaveCount(0);
    await expect(strip).toBeVisible();
    expect((await machine(page)).held).toBe(1);
    expect(await stored(page)).toHaveLength(1);
    expect(sent).toHaveLength(1);
    // The agent can work on: the reply box is theirs again.
    await page.getByTestId('composer-input').fill('something else first');
    await expect(page.getByTestId('composer-input')).toHaveValue('something else first');
    await page.getByTestId('composer-input').fill('');

    // The way back; Escape is "later" too.
    await strip.getByTestId('held-send-decide').click();
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('held-send-text')).toHaveText(reply);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await strip.getByTestId('held-send-decide').click();
    await page.getByTestId('held-send-discard').click();
    await expect.poll(() => stored(page)).toEqual([]);
});

// ── Review of this pull request: places that must not be worse than before it ─────────────

/** Every later save of this page's draft is cut on the way; the count of cut saves. */
async function draftSavesCut(page: Page): Promise<() => number> {
    let cut = 0;
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() !== 'PATCH') {
            await route.continue();
            return;
        }
        cut += 1;
        await route.abort('failed');
    });
    return () => cut;
}

// R-4a
test('Doc 04 FR-20 (review 4): the saved beginning of a reply does not come back when the save of the whole text never arrived', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [half, whole] = [`Your deposit ${RUN}`, `Your deposit ${RUN} has arrived`];
    const input = page.getByTestId('composer-input');

    await input.fill(half);
    await expect.poll(() => savedDraft(page, conversation)).toBe(half);
    // From here on no draft save of this page arrives.
    const cut = await draftSavesCut(page);
    await input.fill(whole);
    await expect.poll(cut).toBeGreaterThan(0);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The whole text is with the customer: its beginning is not a draft any more.
    expect(await savedDraft(page, conversation)).toBeNull();
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
});

// R-4b
test('Doc 04 FR-20 (review 4): a draft whose replacement was never stored is still the one the sent reply clears', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, second, third] = [`Hello ${RUN}`, `Goodbye ${RUN}`, `See you ${RUN}`];
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await expect.poll(() => savedDraft(page, conversation)).toBe(first);
    const cut = await draftSavesCut(page);
    // Rewritten: the save of this text fails. The server still holds the first one.
    await input.fill(second);
    await expect.poll(cut).toBe(1);
    // Rewritten again, and sent at once.
    await input.fill(third);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // What the agent replaced before sending is not waiting in the reply box.
    expect(await savedDraft(page, conversation)).toBeNull();
});

// R-5a
test('N-04 (review 5): a reply the agent had begun keeps its draft when ANOTHER text is added as an internal note', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [begun, note] = [`Dear customer, your case ${RUN}`, `Summary for the team ${RUN}`];
    const input = page.getByTestId('composer-input');

    await input.fill(begun);
    await expect.poll(() => savedDraft(page, conversation)).toBe(begun);
    // The agent switches to a note with the reply still in the box, and writes the note over it.
    await page.getByTestId('mode-note').click();
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The begun reply is still saved, and is there when the agent comes back.
    expect(await savedDraft(page, conversation)).toBe(begun);
    await page.getByTestId('mode-reply').click();
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(begun);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// R-5b
test('N-04 (review 5): a Copilot text inserted as a note and added does not delete the reply the agent had begun', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [begun, summary] = [`Dear customer, about ${RUN}`, `Summary: asks about ${RUN}`];
    const input = page.getByTestId('composer-input');

    await input.fill(begun);
    await expect.poll(() => savedDraft(page, conversation)).toBe(begun);
    // Doc 09's insert door, as the Copilot panel calls it for a summary or a note draft.
    await page.evaluate(
        (text) =>
            (
                window as unknown as {
                    __inboxComposer: {
                        insertAi: (text: string, kind: string, id: string, to: string) => void;
                    };
                }
            ).__inboxComposer.insertAi(text, 'summarize', '', 'note'),
        summary,
    );
    await expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');
    await expect(input).toHaveValue(summary);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    expect(await savedDraft(page, conversation)).toBe(begun);
    await page.getByTestId('mode-reply').click();
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(begun);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// R-6
test('N-04 (review 6): an internal note that could not be saved is never written as a customer-reply draft — also when the agent has switched to Reply meanwhile', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const note = `INTERNAL do not refund ${RUN}`;
    const input = page.getByTestId('composer-input');
    const drafts: (string | null)[] = [];
    page.on('request', (request) => {
        if (request.method() === 'PATCH' && /\/draft$/.test(new URL(request.url()).pathname)) {
            drafts.push((request.postDataJSON() as { body: string | null }).body);
        }
    });
    const flying: Route[] = [];
    await page.route(NOTE_DOOR, (route) => {
        flying.push(route);
    });

    await page.getByTestId('mode-note').click();
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // The note is on its way; the agent switches to Reply. Then the server fails.
    await page.getByTestId('mode-reply').click();
    await problem(flying[0] as Route, 503, 'server_error');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // Longer than the page's own save delay: nothing of the note went to the draft door.
    await page.waitForTimeout(1_500);
    expect(drafts.filter((body) => body !== null && body.includes(note))).toEqual([]);
    expect(await savedDraft(page, conversation)).toBeNull();
});

for (const typedOn of [false, true]) {
    // R-2a, R-2b
    test(`Doc 04 T-03 (review 2): a send that fails after the agent left and came back to the same text is not ALSO put on the waiting list (${typedOn ? 'the agent typed on' : 'the text as it was'})`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        await noRetryTimerFor(page);
        const reply = `sent slowly, then left and came back ${RUN}${typedOn ? ' b' : ' a'}`;
        const longer = `${reply} and one more word`;
        const flying: Route[] = [];
        let failing = true;
        await page.route(REPLY_DOOR, async (route) => {
            if (flying.length === 0) flying.push(route);
            else if (failing) await problem(route, 503, 'server_error');
            else await created(route);
        });
        const input = page.getByTestId('composer-input');

        await input.fill(reply);
        await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => flying.length).toBe(1);

        // Away and back: the box shows the text again (it is still a draft).
        await leaveTo(page, OTHER_THREAD);
        await openRow(page, THREAD);
        await expect(input).toHaveValue(reply);
        if (typedOn) await input.fill(longer);

        // Now the first send fails. The text is in the box: the box says so, and the
        // waiting list does not take a second copy of it.
        await problem(flying[0] as Route, 503, 'server_error');
        await expect(page.getByTestId('send-failed-line')).toBeVisible();
        expect(await stored(page)).toEqual([]);
        await expect(input).toHaveValue(typedOn ? longer : reply);

        // The agent presses Send; the server answers again.
        failing = false;
        await page.getByTestId('composer-send').click();
        await expect(input).toHaveValue('');
        await expect(page.getByTestId('composer-send')).toBeEnabled();
        await expect.poll(() => stored(page)).toEqual([]);

        const first = of(sent, reply)[0]?.key;
        expect(first).toBeTruthy();
        if (typedOn) {
            // One request for the short text, one for the long one — which names the short.
            expect(of(sent, reply)).toHaveLength(1);
            expect(of(sent, longer)).toHaveLength(1);
            expect(of(sent, longer)[0]?.key).not.toBe(first);
            expect([of(sent, longer)[0]?.supersedes].flat()).toContain(first);
        } else {
            // The same text went out under ONE key, however often it was tried.
            expect(new Set(of(sent, reply).map((one) => one.key)).size).toBe(1);
            expect(of(sent, reply).length).toBeGreaterThanOrEqual(2);
        }
        await noDraftLeft(page, conversation);
    });
}

for (const how of ['through the waiting list', 'directly'] as const) {
    // R-8a, R-8b
    test(`Doc 06 EC-08 (review 8): a newer text written under the reopen question keeps its draft when the question is answered "send" (${how})`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        const [asked, newer] = [
            `into a resolved ticket ${RUN} ${how}`,
            `the next thought ${RUN} ${how}`,
        ];
        // The first press is answered with the question; the confirmed one goes to the server.
        await page.route(REPLY_DOOR, async (route) => {
            if ((route.request().postDataJSON() as Posted).confirm_reopen === true) {
                await route.continue();
            } else {
                await problem(route, 409, 'reopen_confirmation_required');
            }
        });
        const input = page.getByTestId('composer-input');

        await input.fill(asked);
        await expect.poll(() => savedDraft(page, conversation)).toBe(asked);
        await page.getByTestId('composer-send').click();
        await expect(page.getByTestId('reopen-dialog')).toBeVisible();
        await expect(page.getByTestId('reopen-text')).toHaveText(asked);
        // The question is open; the box gets a newer text, and that is saved as the draft.
        await input.fill(newer);
        await expect.poll(() => savedDraft(page, conversation)).toBe(newer);

        const back = how === 'directly' ? null : await away(page);
        await page.getByTestId('reopen-confirm').click();
        if (back !== null) {
            await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
            await back();
        }
        await expect.poll(() => sent.filter((one) => one.confirmReopen).length).toBe(1);
        expect(sent.filter((one) => one.confirmReopen)[0]?.body).toBe(asked);
        await expect.poll(() => stored(page)).toEqual([]);
        await expect(page.getByTestId('composer-send')).toBeEnabled();

        // The asked text went out. The newer one is in the box AND still saved.
        await expect(input).toHaveValue(newer);
        await page.waitForTimeout(1_200); // longer than the page's own save delay
        expect(await savedDraft(page, conversation)).toBe(newer);
        await leaveTo(page, OTHER_THREAD);
        await openRow(page, THREAD);
        await expect(input).toHaveValue(newer);
        await input.fill('');
        await noDraftLeft(page, conversation);
    });
}

// R-9
test('N-04 (review, ninth place): a waiting NOTE that goes out does not empty a REPLY box that holds the same words, and that reply keeps its draft', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const words = `Refund approved ${RUN}`;
    const input = page.getByTestId('composer-input');

    const back = await away(page);
    await page.getByTestId('mode-note').click();
    await queue(page, words, 1);
    // The same words, now as a reply to the customer — written, not sent.
    await page.getByTestId('mode-reply').click();
    await input.fill(words);
    await expect.poll(() => savedDraft(page, conversation)).toBe(words);

    await back();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0, RETURNS);
    await expect.poll(() => stored(page)).toEqual([]);

    // The note is added. The reply is still in its box, and still saved.
    await expect(input).toHaveValue(words);
    await expect.poll(() => savedDraft(page, conversation)).toBe(words);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

for (const how of ['the agent leaves and comes back', 'in the same box'] as const) {
    // R-1a, R-1b
    test(`Doc 04 T-03 (review 1): a reply that ends in a space is the SAME send when it is sent again after a lost answer (${how})`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        // The server stores a text without the blanks at its ends: the draft comes back so.
        const stored = `Hello, it is done ${RUN} ${how === 'in the same box' ? 'b' : 'a'}`;
        const typed = `${stored} `;
        let tries = 0;
        await page.route(REPLY_DOOR, async (route) => {
            tries += 1;
            if (tries > 1) {
                await route.continue();
                return;
            }
            // Never answered. 'in the same box': the server has it. The other way: it never arrived
            // (the text of a reply that did arrive is no draft and does not come back, FR-20).
            if (how === 'in the same box') await route.fetch();
            await route.abort('failed');
        });
        const input = page.getByTestId('composer-input');

        await input.fill(typed);
        await expect.poll(() => savedDraft(page, conversation)).toBe(stored);
        await page.getByTestId('composer-send').click();
        await expect(page.getByTestId('send-failed-line')).toBeVisible();
        await expect(page.getByTestId('composer-send')).toBeEnabled();

        if (how === 'in the same box') {
            await input.fill(stored);
        } else {
            await expect.poll(() => savedDraft(page, conversation)).toBe(stored);
            await leaveTo(page, OTHER_THREAD);
            await openRow(page, THREAD);
            await expect(input).toHaveValue(stored);
        }
        await page.getByTestId('composer-send').click();
        await expect(input).toHaveValue('');
        await expect(page.getByTestId('composer-send')).toBeEnabled();

        // Two requests, ONE key: the server answers the second with the message it has.
        const tried = sent.filter((one) => one.body.trim() === stored);
        expect(tried).toHaveLength(2);
        expect(tried[1]?.key).toBe(tried[0]?.key);
        await noDraftLeft(page, conversation);
    });
}

// R-10
test('Doc 04 FR-20 (review): a reply that was typed and sent at once is not lost when the page is reloaded while the send is still on its way — and sent again it is the same send', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const reply = `typed, sent at once, then the page was reloaded ${RUN}`;
    // The send hangs INSIDE the page and never leaves it. (Not page.route: a request the
    // test holds is dropped with the page, and with it every request the page makes while
    // it goes.) What the page tried to send is kept where a reload does not clear it.
    await page.evaluate(() => {
        const real = window.fetch.bind(window);
        window.fetch = ((input: RequestInfo | URL, init?: RequestInit) => {
            if (!String(input).endsWith('/reply')) return real(input, init);
            sessionStorage.setItem('test-hung-send', String(init?.body ?? ''));
            return new Promise<Response>(() => undefined);
        }) as typeof window.fetch;
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect
        .poll(() => page.evaluate(() => sessionStorage.getItem('test-hung-send')))
        .not.toBeNull();
    const hung = JSON.parse(
        (await page.evaluate(() => sessionStorage.getItem('test-hung-send'))) ?? '{}',
    ) as Posted;
    expect(hung.body).toBe(reply);

    await reload(page);
    // The text was saved as the draft when the page went: it is in the box again.
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);

    // Sent again (the server answers now): the same send, under the same key.
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    expect(of(sent, reply)).toHaveLength(1);
    expect(of(sent, reply)[0]?.key).toBe(hung.idempotency_key);
    await noDraftLeft(page, conversation);
});

// ── Third review: a key that lived too long, blanks at the end, late answers ────────────────

for (const kind of ['reply', 'note'] as const) {
    // S-1a, S-1b
    test(`Doc 04 T-03 (third review, S1): the same words typed again into an EMPTY box are a new ${kind} — not the answer of an earlier send whose answer was lost`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        const words = `the same words again ${RUN} ${kind}`;
        let tries = 0;
        await page.route(kind === 'reply' ? REPLY_DOOR : NOTE_DOOR, async (route) => {
            tries += 1;
            if (tries > 1) {
                await route.continue();
                return;
            }
            // The server gets the first send and stores it; only the answer is lost.
            await route.fetch();
            await route.abort('failed');
        });
        const input = page.getByTestId('composer-input');

        if (kind === 'note') await page.getByTestId('mode-note').click();
        await input.fill(words);
        await page.getByTestId('composer-send').click();
        await expect(page.getByTestId('send-failed-line')).toBeVisible();
        await expect(page.getByTestId('composer-send')).toBeEnabled();

        // The agent sees it did arrive, empties the box and works on. Later: the same
        // words once more, typed into the empty box — meant as a new message.
        await input.fill('');
        if (kind === 'reply') {
            await noDraftLeft(page, conversation);
            await leaveTo(page, OTHER_THREAD);
            await openRow(page, THREAD);
            await expect(input).toHaveValue('');
        }
        await input.fill(words);
        await page.getByTestId('composer-send').click();
        await expect(input).toHaveValue('');
        await expect(page.getByTestId('composer-send')).toBeEnabled();

        // A new send under a new key, which names the first one — and the agent is told
        // that the first one had arrived.
        const tried = of(sent, words);
        expect(tried).toHaveLength(2);
        expect(tried[1]?.key).not.toBe(tried[0]?.key);
        expect([tried[1]?.supersedes].flat()).toContain(tried[0]?.key);
        await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
        await page.getByTestId('previous-sent-close').click();
        if (kind === 'note') await page.getByTestId('mode-reply').click();
        await noDraftLeft(page, conversation);
    });
}

// S-2a
test('Doc 04 T-03 (third review, S2): a waiting reply that ends in a blank is not ALSO put back into the reply box from its draft', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const kept = `waits, with a blank at its end ${RUN}`;
    const typed = `${kept} `;
    const flying: Route[] = [];
    let failing = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (flying.length === 0) flying.push(route);
        else if (failing) await problem(route, 503, 'server_error');
        else await created(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(typed);
    await expect.poll(() => savedDraft(page, conversation)).toBe(kept);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // The agent is elsewhere when the send fails: the waiting list takes it.
    await leaveTo(page, OTHER_THREAD);
    await problem(flying[0] as Route, 503, 'server_error');
    await expect.poll(async () => (await stored(page)).length).toBe(1);

    // Back: the text waits to be sent. It is not in the box a second time.
    await openRow(page, THREAD);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await expect(input).toHaveValue('');

    failing = false;
    await flushNow(page);
    await expect.poll(() => stored(page)).toEqual([]);
    await expect(input).toHaveValue('');
    expect(new Set(of(sent, typed).map((one) => one.key)).size).toBe(1);
    expect(sent.filter((one) => one.body.trim() === kept && one.body !== typed)).toEqual([]);
    await noDraftLeft(page, conversation);
});

// S-2b
test('Doc 04 T-03 (third review, S2): a reply that ends in a blank leaves the box when its late answer says "sent" — the box showed it without the blank', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const kept = `sent late, with a blank at its end ${RUN}`;
    const typed = `${kept} `;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(typed);
    await expect.poll(() => savedDraft(page, conversation)).toBe(kept);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);

    // Away and back: the draft comes back as the server stores it, without the blank.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(kept);

    await letThrough(flying[0] as Route);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
    expect(sent.filter((one) => one.body.trim() === kept)).toHaveLength(1);
});

// S-3
test('Doc 04 T-03 (third review, S3): the late answer of an earlier reply does not take the key of the reply that was sent after it', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [first, second] = [`the earlier reply ${RUN}`, `the later reply ${RUN}`];
    const flying: Route[] = [];
    let later = 0;
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === first) {
            flying.push(route);
            return;
        }
        later += 1;
        if (later > 1) {
            await created(route);
            return;
        }
        // The later reply: nothing comes back for its first try.
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    // The earlier reply is slow. The agent leaves, comes back and sends another one.
    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
    await input.fill(second);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // Now the earlier reply is answered "sent" — and the page has taken that answer in: the
    // earlier key is in none of the keys this tab remembers any more. The later reply is
    // still in the box.
    const firstKey = of(sent, first)[0]?.key as string;
    await expect
        .poll(() => page.evaluate(() => sessionStorage.getItem('inbox-send-series') ?? ''))
        .toContain(firstKey);
    await created(flying[0] as Route);
    await expect
        .poll(() => page.evaluate(() => sessionStorage.getItem('inbox-send-series') ?? ''))
        .not.toContain(firstKey);
    await expect(input).toHaveValue(second);

    // Sent again, it is the SAME send as its first try.
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    expect(of(sent, second)).toHaveLength(2);
    expect(of(sent, second)[1]?.key).toBe(of(sent, second)[0]?.key);
    await noDraftLeft(page, conversation);
});

// S-1c (a guard for S1 and S3 together; green on the earlier head too)
test('Doc 04 T-03 (third review, S1/S3): a reply begun while the earlier one was still on its way is not called its replacement once that one was answered "sent"', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [first, second] = [`first, a little slow ${RUN}`, `second, typed meanwhile ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === first) flying.push(route);
        else await route.continue();
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // The agent does not wait: the box is emptied and the next reply is begun.
    await input.fill('');
    await input.fill(second);
    await letThrough(flying[0] as Route);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(input).toHaveValue(second);

    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    expect(of(sent, second)).toHaveLength(1);
    expect([of(sent, second)[0]?.supersedes ?? []].flat()).toEqual([]);
    await expect(page.getByTestId('previous-sent-notice')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-1d
test('Doc 04 T-03 (third review, S1): words typed after a BLANK that was left in the box are a new reply too — the box was empty to the eye', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const words = `after a blank that stayed ${RUN}`;
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries > 1) {
            await route.continue();
            return;
        }
        await route.fetch(); // stored by the server; only the answer is lost
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(words);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The agent removes the text; a line break stays behind. Then the same words again.
    await input.fill('\n');
    await input.pressSequentially(words);
    await expect(input).toHaveValue(`\n${words}`);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');

    const tried = sent.filter((one) => one.body.trim() === words);
    expect(tried).toHaveLength(2);
    expect(tried[1]?.key).not.toBe(tried[0]?.key);
    expect([tried[1]?.supersedes].flat()).toContain(tried[0]?.key);
    await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
    await page.getByTestId('previous-sent-close').click();
    await noDraftLeft(page, conversation);
});

// S-1e
test('Doc 04 T-03 (third review, S1): a reply whose saved draft comes BACK BY ITSELF keeps its key — also after a note was begun in the emptied box', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const reply = `sent, the answer lost, then a note ${RUN}`;
    const note = `a note in between ${RUN}`;
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries > 1) {
            await route.continue();
            return;
        }
        // It never arrived: only then is its text a draft that can come back (FR-20).
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    // "Not sent": the text stays in the box and is the saved draft again.
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);

    // The agent writes a note first: the box is emptied in note mode (a note is never a
    // reply draft, so the reply's draft stays where it is) and the note is added.
    await page.getByTestId('mode-note').click();
    await input.fill('');
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await page.getByTestId('mode-reply').click();

    // Away and back: the reply comes back by itself, from its draft.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The SAME send as the first try: the server answers with the message it has.
    const tried = of(sent, reply);
    expect(tried).toHaveLength(2);
    expect(tried[1]?.key).toBe(tried[0]?.key);
    await expect(page.getByTestId('previous-sent-notice')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-1f (a guard: green on the first version of this round too)
test('Doc 04 T-03 (third review, S1): the same words begun again by hand stay a NEW reply after their own draft was saved and the agent went away and came back', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const words = `typed again, saved, left, back ${RUN}`;
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries > 1) {
            await route.continue();
            return;
        }
        await route.fetch(); // stored by the server; only the answer is lost
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(words);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await input.fill('');
    await noDraftLeft(page, conversation);

    // Begun again by hand; its own draft is saved; then away and back.
    await input.fill(words);
    await expect.poll(() => savedDraft(page, conversation)).toBe(words);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(words);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');

    const tried = of(sent, words);
    expect(tried).toHaveLength(2);
    expect(tried[1]?.key).not.toBe(tried[0]?.key);
    expect([tried[1]?.supersedes].flat()).toContain(tried[0]?.key);
    await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
    await page.getByTestId('previous-sent-close').click();
    await noDraftLeft(page, conversation);
});

// S-3b
test('Doc 04 T-03 (third review, S1/S3): a reply begun while the earlier one was on its way is not called its replacement when that one went out from the waiting list', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [first, second] = [`first, then the list ${RUN}`, `second, begun meanwhile ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) !== first) await route.continue();
        else if (flying.length === 0) flying.push(route);
        else await created(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // Away and back; the next reply is begun and its draft is saved.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
    await input.fill(second);
    await expect.poll(() => savedDraft(page, conversation)).toBe(second);

    // The first one fails for now: the waiting list takes it and sends it.
    await problem(flying[0] as Route, 503, 'server_error');
    await expect.poll(() => of(sent, first).length).toBe(2);
    await expect.poll(() => stored(page)).toEqual([]);
    await expect(input).toHaveValue(second);

    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    expect(of(sent, second)).toHaveLength(1);
    expect([of(sent, second)[0]?.supersedes ?? []].flat()).toEqual([]);
    await expect(page.getByTestId('previous-sent-notice')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-2c
test('Doc 04 T-03 (third review, S2): a reply that ended in a blank is taken out of the box by its late answer also when the agent has typed on below it', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const kept = `sent late, typed on below ${RUN}`;
    const typed = `${kept} `;
    const more = `the next reply ${RUN}`;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(typed);
    await expect.poll(() => savedDraft(page, conversation)).toBe(kept);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(kept);
    // The agent writes the next reply on a new line below it.
    await input.fill(`${kept}\n${more}`);

    await letThrough(flying[0] as Route);
    await expect(input).toHaveValue(more);
    await expect.poll(() => savedDraft(page, conversation)).toBe(more);
    expect(sent.filter((one) => one.body.includes(kept))).toHaveLength(1);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// S-5b
test('Doc 07 BR-01 (third review, S5): "Not sent" does not stay either when it is the EARLIER try whose late answer says "sent"', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `tried twice, the second try failed first ${RUN}`;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(2);

    // The second try fails: "Not sent". Then the first try is answered "sent".
    await problem(flying[1] as Route, 503, 'server_error');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await created(flying[0] as Route);
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('send-failed-line')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-1g
test('Doc 04 T-03 (third review, S1): the same words begun again by hand stay a NEW reply also when the answer to their draft save never came', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const words = `typed again, the save's answer lost ${RUN}`;
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries > 1) {
            await route.continue();
            return;
        }
        await route.fetch(); // stored by the server; only the answer is lost
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(words);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await input.fill('');
    await noDraftLeft(page, conversation);

    // From here on the server stores every draft save, and no answer comes back.
    await page.route(`**/inbox/thread/${conversation}/draft`, async (route) => {
        if (route.request().method() !== 'PATCH') {
            await route.continue();
            return;
        }
        await route.fetch();
        await route.abort('failed');
    });
    await input.fill(words);
    await expect.poll(() => savedDraft(page, conversation)).toBe(words);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(words);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');

    const tried = of(sent, words);
    expect(tried).toHaveLength(2);
    expect(tried[1]?.key).not.toBe(tried[0]?.key);
    expect([tried[1]?.supersedes].flat()).toContain(tried[0]?.key);
    await page.unroute(`**/inbox/thread/${conversation}/draft`);
    await page.getByTestId('previous-sent-close').click();
    await noDraftLeft(page, conversation);
});

// S-1h
test('Doc 04 T-03 (third review, S1): the reply of the open "reopen and send" question keeps its key when the agent types in the box behind the question', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    await openThread(page, THREAD);
    const [reply, other] = [`asked about, twice ${RUN}`, `typed behind the question ${RUN}`];
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries === 1) await problem(route, 409, 'reopen_confirmation_required');
        else if (tries === 2)
            await route.abort('failed'); // "reopen and send": no answer
        else await created(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('reopen-dialog')).toBeVisible();
    await page.getByTestId('reopen-confirm').click();
    await expect.poll(() => tries).toBe(2);
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(page.getByTestId('reopen-dialog')).toBeVisible();

    // The question is still open. The agent empties the box behind it and types on.
    await input.fill('');
    await input.fill(other);
    await page.getByTestId('reopen-confirm').click();
    await expect.poll(() => tries).toBe(3);

    // The question's reply went out three times — as ONE send.
    expect(of(sent, reply)).toHaveLength(3);
    expect(new Set(of(sent, reply).map((one) => one.key)).size).toBe(1);
    await expect(input).toHaveValue(other);
    await input.fill('');
});

// S-1i
test('Doc 04 T-03 (third review, S1): a reply that comes back from the OTHER TAB after a note was begun here keeps its key', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const reply = `sent here, back from the other tab ${RUN}`;
    const note = `a note in between, two tabs ${RUN}`;
    let tries = 0;
    await page.route(REPLY_DOOR, async (route) => {
        tries += 1;
        if (tries > 1) {
            await route.continue();
            return;
        }
        // It never arrived: only then is its text a draft that can come back (FR-20).
        await route.abort('failed');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);

    // A second tab on the same conversation shows the draft.
    const tab = await secondTab(context, THREAD);
    const there = tab.getByTestId('composer-input');
    await expect(there).toHaveValue(reply);

    // Here: a note is begun in the emptied box and added.
    await page.getByTestId('mode-note').click();
    await input.fill('');
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await page.getByTestId('mode-reply').click();
    await expect(input).toHaveValue('');

    // The other tab saves the draft once more: it comes back into this box by itself.
    await there.fill(`${reply}!`);
    await there.fill(reply);
    await expect(input).toHaveValue(reply);
    await tab.close();
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');

    const tried = of(sent, reply);
    expect(tried).toHaveLength(2);
    expect(tried[1]?.key).toBe(tried[0]?.key);
    await expect(page.getByTestId('previous-sent-notice')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-3c
test('Doc 04 T-03 (third review, S1/S3): a reply begun meanwhile does not name again what the answered reply had already named', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [first, changed, next] = [
        `first, its answer lost ${RUN}`,
        `first, changed and sent again ${RUN}`,
        `the next reply, begun meanwhile ${RUN}`,
    ];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        const text = textAt(route);
        if (text === first) await route.abort('failed');
        else if (text === changed) flying.push(route);
        else await created(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    // Changed in place and sent again: it names the first key. Its answer is slow.
    await input.fill(changed);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    const firstKey = of(sent, first)[0]?.key as string;
    expect([of(sent, changed)[0]?.supersedes].flat()).toContain(firstKey);

    // Meanwhile the next reply is begun, and its draft is saved.
    await input.fill('');
    await input.fill(next);
    await expect.poll(() => savedDraft(page, conversation)).toBe(next);
    // The changed reply is answered: the first text had arrived — the agent is told, once.
    await created(flying[0] as Route, { arrived: true, waiting: false });
    await expect(page.getByTestId('previous-sent-notice')).toBeVisible();
    await page.getByTestId('previous-sent-close').click();
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    expect(of(sent, next)).toHaveLength(1);
    expect([of(sent, next)[0]?.supersedes ?? []].flat()).toEqual([]);
    await noDraftLeft(page, conversation);
});

// S-5c
test('Doc 07 BR-01 (third review, S5): "Not sent" of ANOTHER send stays when an earlier reply is answered and only its part leaves the box', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, more] = [`answered late ${RUN}`, `refused meanwhile ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === first) flying.push(route);
        else await problem(route, 403, 'forbidden');
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await expect.poll(() => savedDraft(page, conversation)).toBe(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(first);
    // The agent types on below it and sends both lines: that send is refused.
    await input.fill(`${first}\n${more}`);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The earlier reply is answered "sent": its line leaves the box; the rest was NOT sent.
    await created(flying[0] as Route);
    await expect(input).toHaveValue(more);
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// S-5
test('Doc 07 BR-01 (third review, S5): "Not sent" from an earlier try does not stay on the screen when the reply has been sent', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `tried twice, the first try failed late ${RUN}`;
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // Away and back; the agent presses Send again while the first try is still on its way.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(2);

    // The first try fails: the box says so. Then the second try is answered "sent".
    await problem(flying[0] as Route, 503, 'server_error');
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await created(flying[1] as Route);
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('send-failed-line')).toHaveCount(0);
    await noDraftLeft(page, conversation);
});

// S-4
test('Doc 04 FR-20 (third review, S4): a reply that DID arrive is not brought back as a draft by the page that is closed before the answer came', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `arrived, but the page went before the answer ${RUN}`;
    // The send reaches the server; its answer never reaches the page. (Inside the page,
    // not page.route: see the test above.) What the page saves while it goes is recorded.
    await page.evaluate(() => {
        const real = window.fetch.bind(window);
        window.fetch = ((input: RequestInfo | URL, init?: RequestInit) => {
            const url = String(input);
            if (url.endsWith('/reply')) {
                sessionStorage.setItem('test-hung-send', String(init?.body ?? ''));
                return real(input, init).then(() => {
                    sessionStorage.setItem('test-hung-send-stored', 'yes');
                    return new Promise<Response>(() => undefined);
                });
            }
            if (url.endsWith('/draft') && init?.keepalive === true) {
                sessionStorage.setItem('test-leaving-save', String(init.body ?? ''));
            }
            return real(input, init);
        }) as typeof window.fetch;
    });
    const input = page.getByTestId('composer-input');

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect
        .poll(() => page.evaluate(() => sessionStorage.getItem('test-hung-send-stored')))
        .toBe('yes');
    const hung = JSON.parse(
        (await page.evaluate(() => sessionStorage.getItem('test-hung-send'))) ?? '{}',
    ) as Posted;

    await reload(page);
    // The page saved its text while it went, and named the key of the reply.
    const leaving = JSON.parse(
        (await page.evaluate(() => sessionStorage.getItem('test-leaving-save'))) ?? '{}',
    ) as { body?: string; unless_sent?: string };
    expect(leaving.body).toBe(reply);
    expect(leaving.unless_sent).toBe(hung.idempotency_key);
    // The reply exists: the server did not store that draft, and the box is empty.
    await page.waitForTimeout(1_000);
    expect(await savedDraft(page, conversation)).toBeNull();
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
});

/** Every draft save of this page that was answered: its text and the reply key it named. */
function draftSaves(page: Page): { body: string | null; unless_sent?: string }[] {
    const saves: { body: string | null; unless_sent?: string }[] = [];
    page.on('response', (response) => {
        const request = response.request();
        if (request.method() === 'PATCH' && request.url().endsWith('/draft')) {
            saves.push(request.postDataJSON() as { body: string | null; unless_sent?: string });
        }
    });
    return saves;
}
const ANSWER_LOST =
    'No answer from the server. Your reply may have been sent: look in the conversation.';

/** The agent closes this tab and opens the conversation in a new one. */
async function inANewTab(page: Page): Promise<Page> {
    const context = page.context();
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.close();
    return secondTab(context, THREAD);
}

test('Doc 04 FR-20: a reply that arrived while its ANSWER was lost is not a draft again - the tab is closed, a new one has an empty box', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `arrived, only the answer was lost ${RUN}`;
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');
    const saves = draftSaves(page);

    await page.getByTestId('composer-input').fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply); // typed for a second
    const before = saves.length;
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    // The line is true both ways, and the reply is there to be seen.
    await expect.soft(page.getByTestId('send-failed-line')).toHaveText(ANSWER_LOST);
    await expect(page.locator('[data-message]', { hasText: reply })).toHaveCount(1, RETURNS);
    await expect.poll(() => saves.length).toBeGreaterThan(before);

    const tab = await inANewTab(page);
    await expect(tab.getByTestId('composer-input')).toHaveValue('');
    expect(await savedDraft(tab, conversation)).toBeNull();
    await expect(tab.locator('[data-message]', { hasText: reply })).toHaveCount(1);
});

test('Doc 04 FR-20 / Doc 07 FR-29: the network was cut during the answer - the save after the reconnect does not bring the sent reply back either', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `arrived, then the network was gone ${RUN}`;
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');
    await page.getByTestId('composer-input').fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    // From the send on, no draft save gets through.
    await page.route('**/inbox/thread/*/draft', async (route) => {
        if (route.request().method() === 'PATCH') await route.abort('failed');
        else await route.continue();
    });
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    const back = await away(page);
    await expect.poll(() => savedDraft(page, conversation)).toBeNull(); // the reply cleared it

    await page.unroute('**/inbox/thread/*/draft');
    const saves = draftSaves(page);
    await back();
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await expect.poll(() => saves.length).toBeGreaterThan(0);

    const tab = await inANewTab(page);
    await expect(tab.getByTestId('composer-input')).toHaveValue('');
    expect(await savedDraft(tab, conversation)).toBeNull();
    await expect(tab.locator('[data-message]', { hasText: reply })).toHaveCount(1);
});

test('Doc 04 FR-20 / Doc 07 BR-01: a reply that did NOT arrive is still a draft - it comes back in a new tab, after a lost answer and after a reconnect', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `never arrived, must not be lost ${RUN}`;
    await page.route(REPLY_DOOR, (route) => route.abort('failed'));
    const saves = draftSaves(page);

    await page.getByTestId('composer-input').fill(reply); // and sent at once: nothing saved yet
    await page.getByTestId('composer-send').click();
    await expect.soft(page.getByTestId('send-failed-line')).toHaveText(ANSWER_LOST);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);

    const back = await away(page);
    const before = saves.length;
    await back();
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await expect.poll(() => saves.length).toBeGreaterThan(before);

    const tab = await inANewTab(page);
    await expect(tab.getByTestId('composer-input')).toHaveValue(reply);
    await expect(tab.locator('[data-message]', { hasText: reply })).toHaveCount(0);
    await tab.getByTestId('composer-input').fill('');
    await noDraftLeft(tab, conversation);
});

// The reload while the answer is still on its way. The browser ends the send FIRST and the page
// after it, so the page's own save runs in between. That order exists only for a request that is
// really under way: the send waits at a server of the test that never answers (therefore no CSP).
test.describe('a reload before the answer', () => {
    test.use({ bypassCSP: true });
    const silent = createServer(() => undefined);
    test.beforeAll(async () => {
        await new Promise<void>((ready) => silent.listen(0, '127.0.0.1', () => ready()));
    });
    test.afterAll(() => {
        silent.closeAllConnections();
        silent.close();
    });

    for (const [arrives, after] of [
        [true, 300],
        [true, 1_300],
        [false, 300],
        [false, 1_300],
    ] as const) {
        test(`Doc 04 FR-20: the page is reloaded ${after} ms after Send - a reply that ${arrives ? 'ARRIVED is not in the box again' : 'did NOT arrive is not lost, also when it was sent at once'}`, async ({
            page,
        }) => {
            const conversation = await openThread(page, THREAD);
            const reply = `reloaded after ${after} ms, ${arrives ? 'arrived' : 'not arrived'} ${RUN}`;
            const input = page.getByTestId('composer-input');
            await page.evaluate(
                ([stores, port]) => {
                    const real = window.fetch.bind(window);
                    window.fetch = (async (url: RequestInfo | URL, init?: RequestInit) => {
                        if (String(url).endsWith('/draft') && stores) {
                            // Whether a page's last save still gets out is a matter of
                            // milliseconds. Here it always does: that is the harmful case.
                            return real(url, { ...init, keepalive: true });
                        }
                        if (!String(url).endsWith('/reply')) return real(url, init);
                        if (stores) await real(url, init);
                        sessionStorage.setItem('test-under-way', 'yes');
                        return real(`http://127.0.0.1:${port}/`, { signal: init?.signal ?? null });
                    }) as typeof window.fetch;
                },
                [arrives, (silent.address() as AddressInfo).port] as const,
            );
            await input.fill(reply);
            if (arrives) await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
            await page.getByTestId('composer-send').click();
            await expect
                .poll(() => page.evaluate(() => sessionStorage.getItem('test-under-way')))
                .toBe('yes');
            await page.waitForTimeout(after);
            await reload(page);
            await page.waitForTimeout(1_000); // a late save of the page before has landed
            await openRow(page, THREAD);

            await expect(page.locator('[data-message]', { hasText: reply })).toHaveCount(
                arrives ? 1 : 0,
            );
            expect(await savedDraft(page, conversation)).toBe(arrives ? null : reply);
            await expect(input).toHaveValue(arrives ? '' : reply);
            // The same in a new tab, which has no key of the reply.
            const tab = await inANewTab(page);
            await expect(tab.getByTestId('composer-input')).toHaveValue(arrives ? '' : reply);
            await tab.getByTestId('composer-input').fill('');
            await noDraftLeft(tab, conversation);
        });
    }
});

test('Doc 04 EC-06 / FR-20: another tab on the same conversation is not given the text of a reply that arrived', async ({
    page,
    context,
}) => {
    const conversation = await openThread(page, THREAD);
    const other = await secondTab(context, THREAD);
    const reply = `arrived, and a second tab is open ${RUN}`;
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');

    await page.getByTestId('composer-input').fill(reply);
    await expect(other.getByTestId('composer-input')).toHaveValue(reply); // the shared draft
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await expect(other.getByTestId('composer-input')).toHaveValue('');
    expect(await savedDraft(page, conversation)).toBeNull();

    // A letter typed behind it, saved, and taken back: no half of it stays as a draft.
    const input = page.getByTestId('composer-input');
    await input.fill(`${reply}!`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${reply}!`);
    await input.fill(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBeNull();
    await expect(other.getByTestId('composer-input')).toHaveValue(`${reply}!`); // not the sent text
    await expect(other.locator('[data-message]', { hasText: reply })).toHaveCount(1);
    await other.close();

    // The agent leaves the conversation and comes back in the same tab: nothing to send twice.
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
});

test('Doc 04 FR-20: the chat is opened again while the server says that the reply kept for it has arrived - it does not come back into the box', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `arrived, says the save ${RUN}`;
    const input = page.getByTestId('composer-input');
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await expect(input).toHaveValue(reply);
    expect(await savedDraft(page, conversation)).toBeNull();

    // Leaving saves the text once more, and coming back asks for the draft: both answers wait.
    const saves: Route[] = [];
    const asked: Route[] = [];
    const door = `**/inbox/thread/${conversation}/draft`;
    await page.route(door, (route) => {
        (route.request().method() === 'GET' ? asked : saves).push(route);
    });
    await leaveTo(page, OTHER_THREAD);
    await expect.poll(() => saves.length).toBe(1);
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect.poll(() => asked.length).toBe(1);

    // First "that reply has arrived", then "there is no draft".
    const said = await (saves[0] as Route).fetch();
    expect(await said.json()).toMatchObject({ draft: null, sent: true });
    await (saves[0] as Route).fulfill({ response: said });
    await page.waitForTimeout(300);
    await page.unroute(door);
    await (asked[0] as Route).continue();
    await page.waitForTimeout(1_500);
    await expect(input).toHaveValue('');
    await expect(page.locator('[data-message]', { hasText: reply })).toHaveCount(1);
    await noDraftLeft(page, conversation);
});

test('Doc 07 BR-01: "Not sent" is said only when it is true - refused by our own server; a gateway\'s 502, 503, 504, 429 and a broken answer say the reply may have been sent; a note has words of its own', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const line = page.getByTestId('send-failed-line');
    const input = page.getByTestId('composer-input');
    let status = 0;
    let ours = true; // our own server's problem answer, or a gateway's page in between
    const answer = (route: Route): Promise<void> =>
        ours
            ? problem(route, status, status === 403 ? 'forbidden' : 'server_error')
            : route.fulfill({ status, contentType: 'text/html', body: '<p>fixture</p>' });
    await page.route(REPLY_DOOR, answer);
    await page.route(NOTE_DOOR, answer);
    // Every answer has a reply of its own: what is said about it must be true by itself.
    let count = 0;
    const says = async (from: 'ours' | 'gateway', code: number, words: string): Promise<void> => {
        status = code;
        ours = from === 'ours';
        await input.fill('');
        await input.fill(`which words ${RUN} ${++count}`);
        await page.getByTestId('composer-send').click();
        await expect(line, `${from} ${code}`).toHaveText(words);
        await expect(page.getByTestId('composer-send')).toBeEnabled();
    };
    const NOT_SENT = 'Not sent — the server did not answer. Please try again.';

    for (const [from, code, words] of [
        ['ours', 503, NOT_SENT],
        ['gateway', 503, ANSWER_LOST],
        ['ours', 403, `Not sent: ${SAID.forbidden}.`],
        ['gateway', 502, ANSWER_LOST],
        ['ours', 429, NOT_SENT],
        ['gateway', 429, ANSWER_LOST],
        ['gateway', 419, NOT_SENT], // signed out: the page is too old, no reply was taken
        ['ours', 500, ANSWER_LOST],
        ['ours', 403, `Not sent: ${SAID.forbidden}.`],
        ['gateway', 504, ANSWER_LOST],
        ['ours', 503, NOT_SENT],
        ['gateway', 200, ANSWER_LOST],
    ] as const) {
        await says(from, code, words);
    }
    // The SAME reply once more, and now a clear "later": it may still have arrived before.
    status = 503;
    ours = true;
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('composer-send')).toBeEnabled();
    await expect(line).toHaveText(ANSWER_LOST);
    await input.fill('');
    await noDraftLeft(page, conversation);

    await page.getByTestId('mode-note').click();
    await input.fill(`which words for a note ${RUN}`);
    await says(
        'gateway',
        504,
        'No answer from the server. Your note may have been saved: look in the conversation.',
    );
});

test('Doc 07 BR-01: a reply sent after the session has ended was not taken - the page does not say that it may have been sent', async ({
    page,
}) => {
    // The page asks "what did I miss" once when it opens. Were that question still open when the
    // cookies go, its answer would be the login page, and the inbox would leave as it should.
    const synced = page.waitForResponse(
        (response) => new URL(response.url()).pathname === '/inbox/sync',
    );
    const conversation = await openThread(page, THREAD);
    await synced;
    // It also asks to listen to the chat it opened. Refused after the session's end, the page is
    // "reconnecting" and keeps the reply instead of sending it: that question has its answer first…
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxLive()))?.channels)
        .toEqual(expect.arrayContaining([expect.stringContaining(conversation)]));
    await page.getByTestId('composer-input').fill(`the session is over ${RUN}`);
    await syncHeld(page); // the page asks again some seconds later; that question waits too
    await page.route('**/broadcasting/auth', () => undefined); // …and a later one gets none
    const cookies = await page.context().cookies();
    for (const gone of ['all cookies', 'the session only'] as const) {
        await page.context().clearCookies();
        if (gone === 'the session only') {
            await page.context().addCookies(cookies.filter((one) => one.name === 'XSRF-TOKEN'));
        }
        // The page speaks when the server has answered THIS press: with its login page.
        const answer = page.waitForResponse(
            (one) => one.request().method() === 'POST' && /\/reply$/.test(one.url()),
        );
        await page.getByTestId('composer-send').click();
        expect((await answer).status(), `${gone}: sent to the login page`).toBe(302);
        await expect(page.getByTestId('send-failed-line'), gone).toHaveText(
            'Not sent — the server did not answer. Please try again.',
        );
        await expect(page.getByTestId('composer-send')).toBeEnabled();
    }
});

// ── Guards of this pull request that had no test of their own ───────────────────────────────

// P-1
test('N-04: a reply draft saved in another tab does not overwrite a note that is being written here', async ({
    page,
    context,
}) => {
    const conversation = await openThread(page, THREAD);
    const [note, reply] = [`half a note ${RUN}`, `a reply from the other tab ${RUN}`];
    const input = page.getByTestId('composer-input');
    await page.getByTestId('mode-note').click();
    await input.fill(note);

    const other = await secondTab(context, THREAD);
    await other.getByTestId('composer-input').fill(reply);
    await expect.poll(() => savedDraft(other, conversation)).toBe(reply);
    await page.waitForTimeout(500);

    await expect(input).toHaveValue(note);
    await expect(page.getByTestId('mode-note')).toHaveAttribute('aria-selected', 'true');
    await other.getByTestId('composer-input').fill('');
    await noDraftLeft(other, conversation);
    await other.close();
});

// P-2
test('Doc 04 FR-20: a reply that waited to be sent takes the draft it replaced with it — named on the waiting list too', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, whole] = [`An early wording ${RUN}`, `The reply as it was sent ${RUN}`];
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await expect.poll(() => savedDraft(page, conversation)).toBe(first);
    // Only the server can clear the draft from here on: the page's own saves are cut.
    await draftSavesCut(page);
    const back = await away(page);
    await queue(page, whole, 1);
    expect(await savedDraft(page, conversation)).toBe(first);

    await back();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0, RETURNS);
    await expect.poll(() => stored(page)).toEqual([]);
    await expect.poll(() => savedDraft(page, conversation)).toBeNull();
});

// P-3
test('Doc 04 FR-20: a reply sent at once after typing, and refused for now by the server, is saved as a draft — once', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `typed and sent at once ${RUN}`;
    const input = page.getByTestId('composer-input');
    const saves: (string | null)[] = [];
    page.on('request', (request) => {
        if (request.method() === 'PATCH' && /\/draft$/.test(new URL(request.url()).pathname)) {
            saves.push((request.postDataJSON() as { body: string | null }).body);
        }
    });
    await page.route(REPLY_DOOR, (route) => problem(route, 503, 'server_error'));

    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(input).toHaveValue(reply);
    await expect.poll(() => savedDraft(page, conversation)).toBe(reply);
    await page.waitForTimeout(1_200);
    expect(saves.filter((body) => body === reply)).toHaveLength(1);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// P-4
test('Doc 07 BR-01: "put the text back" pressed while a send is on its way waits for that send, then puts the text back once', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [kept, direct] = [`refused, put back during a send ${RUN}`, `on its way ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === kept) await problem(route, 403, 'forbidden');
        else flying.push(route);
    });
    const refused = page.getByTestId('flush-failure-banner');
    const input = page.getByTestId('composer-input');

    const back = await away(page);
    await queue(page, kept, 1);
    await back();
    await expect(refused).toHaveCount(1, RETURNS);

    await input.fill(direct);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    // The send is on its way: the kept text does not move yet.
    await refused.getByTestId('flush-failure-restore').click();
    await page.waitForTimeout(500);
    await expect(refused).toHaveCount(1);
    await expect(input).toHaveValue(direct);

    await created(flying[0] as Route);
    // Answered: now the kept text is in the box — once, under its own key.
    await expect(input).toHaveValue(kept);
    await expect(refused).toHaveCount(0);
    await expect.poll(() => stored(page)).toEqual([]);
    expect(of(sent, direct)).toHaveLength(1);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// P-5
test('Doc 07 BR-01: "put the text back" pressed twice, one press after the other, puts the text back once', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const reply = `refused, put back with two presses ${RUN}`;
    await page.route(REPLY_DOOR, (route) => problem(route, 403, 'forbidden'));
    const refused = page.getByTestId('flush-failure-banner');
    const input = page.getByTestId('composer-input');

    const back = await away(page);
    await queue(page, reply, 1);
    await back();
    await expect(refused).toHaveCount(1, RETURNS);

    await input.fill('typed meanwhile');
    await refused.getByTestId('flush-failure-restore').evaluate(async (button: HTMLElement) => {
        button.click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        button.click();
    });
    await expect(refused).toHaveCount(0);
    await expect(input).toHaveValue(`typed meanwhile\n\n${reply}`);
    await expect.poll(() => stored(page)).toEqual([]);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-47
test('Doc 04 FR-20: a reply that is sent while the save of its half-written draft is still unanswered leaves no draft of it behind', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [half, whole] = [`Your withdrawal ${RUN}`, `Your withdrawal ${RUN} is done`];
    const input = page.getByTestId('composer-input');
    // The server takes the first draft save; its answer does not come back yet. Every later
    // save of this page is cut: what the SERVER does with the draft is the subject.
    const unanswered: (() => Promise<void>)[] = [];
    const draftDoor = '**/inbox/thread/*/draft';
    const slow = async (route: Route): Promise<void> => {
        if (route.request().method() !== 'PATCH') {
            await route.continue();
        } else if (unanswered.length === 0) {
            const answer = await route.fetch();
            unanswered.push(() => route.fulfill({ response: answer }));
        } else {
            await route.abort('failed');
        }
    };
    await page.route(draftDoor, slow);

    await input.fill(half);
    await expect.poll(() => unanswered.length).toBe(1);
    expect(await savedDraft(page, conversation)).toBe(half);
    await input.fill(whole);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The whole text is with the customer: its beginning is not a draft any more.
    expect(await savedDraft(page, conversation)).toBeNull();
    await (unanswered[0] as () => Promise<void>)();
    await page.unroute(draftDoor, slow);
    await noDraftLeft(page, conversation);
});

// W-48
test('N-04: a text begun as a reply and then added as an internal note leaves no customer-reply draft behind', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [begun, note] = [
        `Player was rude ${RUN}`,
        `Player was rude ${RUN} - do not refund (internal)`,
    ];
    const input = page.getByTestId('composer-input');

    // Begun in the reply box, and saved as its draft.
    await input.fill(begun);
    await expect.poll(() => savedDraft(page, conversation)).toBe(begun);
    // The agent sees it belongs in a note, switches, finishes it there and adds it.
    await page.getByTestId('mode-note').click();
    await input.fill(note);
    await page.getByTestId('composer-send').click();
    await expect(input).toHaveValue('');
    await expect(page.getByTestId('composer-send')).toBeEnabled();

    // The beginning of the internal note is not waiting in the customer's reply box.
    expect(await savedDraft(page, conversation)).toBeNull();
    await page.getByTestId('mode-reply').click();
    await leaveTo(page, OTHER_THREAD);
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
});

// W-49
test('Doc 04 T-03: the half-written draft of a reply that waits to be sent does not come back into the reply box', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const [half, whole] = [`Hello, your ${RUN}`, `Hello, your ${RUN} payout was sent`];
    await page.route(REPLY_DOOR, (route) => problem(route, 503, 'server_error'));
    const input = page.getByTestId('composer-input');
    const draftDoor = '**/inbox/thread/*/draft';
    const cut = (route: Route): Promise<void> =>
        route.request().method() === 'PATCH' ? route.abort('failed') : route.continue();

    await input.fill(half);
    await expect.poll(() => savedDraft(page, conversation)).toBe(half);
    // Away: the reply is finished and queued; no draft can be saved or cleared from here.
    await page.route(draftDoor, cut);
    const back = await away(page);
    const clearFailed = page.waitForEvent(
        'requestfailed',
        (request) => request.method() === 'PATCH' && request.url().endsWith('/draft'),
    );
    await queue(page, whole, 1);
    await clearFailed;
    await page.unroute(draftDoor, cut);
    await back();
    await expect.poll(async () => (await machine(page)).sendRetry?.attempts, RETURNS).toBe(1);
    expect(await savedDraft(page, conversation)).toBe(half);

    // The agent comes back to the conversation: the reply still waits, and its beginning
    // does not stand in the box as if it were unsent.
    await reload(page);
    await noRetryTimerFor(page);
    await openRow(page, THREAD);
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);

    await page.evaluate(() => (window as unknown as Seams).__inboxOffline.clearStore());
    await expect.poll(() => stored(page)).toEqual([]);
});

// W-50
test('Doc 04 T-03: after a reply went out through the waiting list while the agent was elsewhere, the same words sent again are a NEW message', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const reply = `ok ${RUN}`;
    const flying: Route[] = [];
    let hold = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (hold) flying.push(route);
        else await created(route);
    });
    const input = page.getByTestId('composer-input');

    // The first "ok": the server fails after the agent has moved on; the waiting list sends it.
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    hold = false;
    await problem(flying[0] as Route, 503, 'server_error');
    await expect.poll(() => of(sent, reply).length).toBe(2);
    await expect.poll(() => stored(page)).toEqual([]);
    expect(of(sent, reply)[1]?.key).toBe(of(sent, reply)[0]?.key);

    // Later the agent answers "ok" again. It is a second message: its own key, and it names
    // no earlier send.
    await openRow(page, THREAD);
    await expect(input).toHaveValue('');
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => of(sent, reply).length).toBe(3);
    expect(of(sent, reply)[2]?.key).not.toBe(of(sent, reply)[0]?.key);
    expect(of(sent, reply)[2]?.supersedes).toBeUndefined();
    await expect(page.getByTestId('previous-sent-notice')).toHaveCount(0);
    // (A page that closes with a reply on its way saves it: the next test would find it here.)
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
});

// W-50b
for (const how of ['by the waiting list', 'by its own late answer'] as const) {
    test(`Doc 07 BR-01: the same words begun again after the reply went out ${how} stay in the box, also when the page learns late what the server holds`, async ({
        page,
        context,
    }) => {
        const sent = sendsOf(context);
        const conversation = await openThread(page, THREAD);
        await noRetryTimerFor(page);
        const reply = `ok, once more ${how} ${RUN}`;
        const flying: Route[] = [];
        let hold = true;
        await page.route(REPLY_DOOR, async (route) => {
            if (hold) flying.push(route);
            else await created(route);
        });
        const input = page.getByTestId('composer-input');
        await input.fill(reply);
        await page.getByTestId('composer-send').click();
        await expect.poll(() => flying.length).toBe(1);
        await leaveTo(page, OTHER_THREAD);
        hold = false;
        const before = how === 'by the waiting list' ? 2 : 1;
        if (before === 2) await problem(flying[0] as Route, 503, 'server_error');
        else await created(flying[0] as Route);
        await expect.poll(() => of(sent, reply).length).toBe(before);
        await expect.poll(() => stored(page)).toEqual([]);

        // Back in the chat; the question "which draft is saved?" is answered late.
        const asked: Route[] = [];
        await page.route(`**/inbox/thread/${conversation}/draft`, (route) => {
            if (route.request().method() === 'GET') asked.push(route);
            else void route.continue();
        });
        await page
            .locator('[data-ticket]', { hasText: THREAD })
            .locator('[data-role="row-open"]')
            .click();
        await expect.poll(() => asked.length).toBe(1);
        await input.fill(reply);
        const answered = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' && response.url().endsWith('/draft'),
        );
        await (asked[0] as Route).continue();
        await (await answered).finished();
        await page.waitForTimeout(300);
        await expect(input).toHaveValue(reply);

        await page.getByTestId('composer-send').click();
        await expect.poll(() => of(sent, reply).length).toBe(before + 1);
        expect(of(sent, reply)[before]?.key).not.toBe(of(sent, reply)[0]?.key);
        await expect(input).toHaveValue('');
        await page.unroute(`**/inbox/thread/${conversation}/draft`);
        await noDraftLeft(page, conversation);
    });
}

// W-50c
test('Doc 07 BR-01: the same words begun again after the reply went out are still there when the agent leaves the chat at once and comes back', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const reply = `ok, and gone again ${RUN}`;
    const flying: Route[] = [];
    let hold = true;
    await page.route(REPLY_DOOR, async (route) => {
        if (hold) flying.push(route);
        else await created(route);
    });
    const input = page.getByTestId('composer-input');
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await leaveTo(page, OTHER_THREAD);
    hold = false;
    await problem(flying[0] as Route, 503, 'server_error');
    await expect.poll(() => of(sent, reply).length).toBe(2);
    await expect.poll(() => stored(page)).toEqual([]);

    // The words are typed again and the chat is left before the server says which draft it holds.
    const asked: Route[] = [];
    await page.route(`**/inbox/thread/${conversation}/draft`, (route) => {
        if (route.request().method() === 'GET') asked.push(route);
        else void route.continue();
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect.poll(() => asked.length).toBe(1);
    await input.fill(reply);
    await leaveTo(page, OTHER_THREAD);
    await page.unroute(`**/inbox/thread/${conversation}/draft`);
    await (asked[0] as Route).continue();

    await openRow(page, THREAD);
    await expect(input).toHaveValue(reply);
    await page.waitForTimeout(300);
    await expect(input).toHaveValue(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => of(sent, reply).length).toBe(3);
    expect(of(sent, reply)[2]?.key).not.toBe(of(sent, reply)[0]?.key);
    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
});

// W-50d
test('Doc 04 T-03: words begun while that reply still waited leave the box when it is sent, also when an earlier reply had gone out before', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    await noRetryTimerFor(page);
    const [first, second] = [`goes out first ${RUN}`, `goes out second ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        if (textAt(route) === second) flying.push(route);
        else await created(route);
    });
    const input = page.getByTestId('composer-input');
    const back = await away(page);
    await queue(page, first, 1);
    await queue(page, second, 2);
    await leaveTo(page, OTHER_THREAD);
    await back();
    await expect.poll(() => flying.length, RETURNS).toBe(1);
    await expect.poll(async () => (await stored(page)).length).toBe(1);

    const asked: Route[] = [];
    await page.route(`**/inbox/thread/${conversation}/draft`, (route) => {
        if (route.request().method() === 'GET') asked.push(route);
        else void route.continue();
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect.poll(() => asked.length).toBe(1);
    await input.fill(second);
    await created(flying[0] as Route);
    await expect.poll(() => stored(page)).toEqual([]);
    await page.unroute(`**/inbox/thread/${conversation}/draft`);
    for (const route of asked) await route.continue();

    await expect(input).toHaveValue('');
    await noDraftLeft(page, conversation);
    expect([of(sent, first).length, of(sent, second).length]).toEqual([1, 1]);
});

// W-50e
test('Doc 04 T-03: a sent reply does not come back in front of what was written below it and after it, also when the agent leaves the chat at once', async ({
    page,
    context,
}) => {
    const sent = sendsOf(context);
    const conversation = await openThread(page, THREAD);
    const [reply, below, later] = [`is sent ${RUN}`, `written below it ${RUN}`, `later ${RUN}`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');
    await input.fill(reply);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await input.fill(`${reply}\n${below}`);
    await expect.poll(() => savedDraft(page, conversation)).toBe(`${reply}\n${below}`);
    await leaveTo(page, OTHER_THREAD);
    const answered = page.waitForResponse(REPLY_DOOR);
    await created(flying[0] as Route);
    await (await answered).finished();

    // Back, another text begun, and away before the server says which draft it holds.
    const asked: Route[] = [];
    await page.route(`**/inbox/thread/${conversation}/draft`, (route) => {
        if (route.request().method() === 'GET') asked.push(route);
        else void route.continue();
    });
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect.poll(() => asked.length).toBe(1);
    await input.fill(later);
    await leaveTo(page, OTHER_THREAD);
    await page.unroute(`**/inbox/thread/${conversation}/draft`);
    await (asked[0] as Route).continue();
    await expect.poll(() => savedDraft(page, conversation)).toContain(later);

    await openRow(page, THREAD);
    await expect(input).toHaveValue(`${below}\n\n${later}`);
    expect(of(sent, reply)).toHaveLength(1);
    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-51
test('Doc 07 BR-01: a new reply written in a box the agent had emptied is not cut either when the agent leaves before the first send is answered', async ({
    page,
}) => {
    const conversation = await openThread(page, THREAD);
    const [first, again] = [`Hi ${RUN}`, `Hi ${RUN}\nand this is a new reply`];
    const flying: Route[] = [];
    await page.route(REPLY_DOOR, (route) => {
        flying.push(route);
    });
    const input = page.getByTestId('composer-input');

    await input.fill(first);
    await page.getByTestId('composer-send').click();
    await expect.poll(() => flying.length).toBe(1);
    await input.fill('');
    await input.fill(again);
    await expect.poll(() => savedDraft(page, conversation)).toBe(again);
    await leaveTo(page, OTHER_THREAD);
    await created(flying[0] as Route);
    await openRow(page, THREAD);
    await expect(input).toHaveValue(again);
    expect(await savedDraft(page, conversation)).toBe(again);

    await input.fill('');
    await noDraftLeft(page, conversation);
});

// W-52
test('Doc 07 FR-31: while the question about a kept reply has the keyboard, a key runs no inbox shortcut - and the reply box gets the keyboard back afterwards', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const [first, second] = [`resolved, first ${RUN}`, `resolved, second ${RUN}`];
    await page.route(REPLY_DOOR, (route) => problem(route, 409, 'reopen_confirmation_required'));
    const dialog = page.getByTestId('held-send-dialog');

    const back = await away(page);
    await queue(page, first, 1);
    await queue(page, second, 2);
    await back();
    await expect(dialog).toBeVisible(RETURNS);
    await expect(page.getByTestId('held-send-text')).toHaveText(first);
    await expect(page.getByTestId('held-send-later')).toBeFocused();

    // "?" opens the shortcut list everywhere else on this page. Not from inside a question.
    await page.keyboard.press('?');
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('shortcut-overlay')).toHaveCount(0);

    // The first is answered: the second question is asked, and it has the keyboard too.
    await page.getByTestId('held-send-discard').click();
    await expect(page.getByTestId('held-send-text')).toHaveText(second);
    await expect(page.getByTestId('held-send-later')).toBeFocused();

    // "Later" gives the keyboard back to the reply box.
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByTestId('composer-input')).toBeFocused();
    await page.getByTestId('held-send-decide').click();
    await page.getByTestId('held-send-discard').click();
    await expect.poll(() => stored(page)).toEqual([]);
});

// E-01
test('Doc 07 FR-29 (notes) end to end: a note whose answer was lost and that is sent again is ONE note', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const note = `one note, saved once ${RUN}`;
    // The real loss: the server saved the note, the page never heard.
    const lost = await firstAnswerLost(page, NOTE_DOOR, 'server saved it');

    await page.getByTestId('mode-note').click();
    await page.getByTestId('composer-input').fill(note);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await expect(page.getByTestId('composer-input')).toHaveValue(note);

    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('composer-input')).toHaveValue('');

    // From the server's own list, after a reload: one note.
    await reload(page);
    await openRow(page, THREAD);
    await expect(page.locator('[data-message]', { hasText: note })).toHaveCount(1);
});

// E-02
test('Doc 04 T-03 end to end: a reply whose answer was lost is ONE message, online and through the queue', async ({
    page,
}) => {
    await openThread(page, THREAD);
    const [online, queued] = [`lost, sent again online ${RUN}`, `lost, sent again queued ${RUN}`];
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');

    // Online: the agent presses send again.
    await page.getByTestId('composer-input').fill(online);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('composer-input')).toHaveValue('');

    // Through the queue: the connection is gone when the agent presses send again.
    const back = await syncHeld(page);
    await page.getByTestId('composer-input').fill(queued);
    await page.getByTestId('composer-send').click();
    await noticedTheLoss(page, lost, 2);
    await page.evaluate(() => window.__inboxOffline.drop());
    await expect.poll(async () => (await machine(page)).state).toBe('reconnecting');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await back();
    await expect.poll(async () => (await machine(page)).queued, RETURNS).toBe(0);
    expect((await machine(page)).failures).toEqual([]);

    // From the server's own list, after a reload.
    await reload(page);
    await openRow(page, THREAD);
    await expect(page.locator('[data-message]', { hasText: queued })).toHaveCount(1);
    // A GUARD, not a repair: the page before this work already sent an unchanged text again
    // under its first key while it stayed online. It must stay that way.
    await expect(page.locator('[data-message]', { hasText: online })).toHaveCount(1);
});

// ── SEVERAL PEOPLE of one company, each test with a customer of its own ─────

/** PHP in the company's own context, through the platform's own doors. */
function inCompany(code: string): string {
    return artisan(
        'tinker',
        '--execute',
        `use Illuminate\\Support\\Facades\\DB;
$t = (string) DB::connection('pgsql_platform')->table('tenants')->where('name','${COMPANY}')->value('id');
$inCompany = function () use ($t): void {
    app(App\\Support\\Tenancy\\TenantContext::class)->clear();
    app(App\\Support\\Tenancy\\TenantContext::class)->bind($t, App\\Support\\Tenancy\\ResolutionSource::Console);
    app(App\\Support\\Tenancy\\RlsSession::class)->set($t);
};
$inCompany();
${code}`,
    ).trim();
}

let sequence = 0;
/**
 * A customer writes in a chat of their own: the job a Telegram message takes, then — the
 * chat has no open ticket yet — CreateTicket, the door the AI's handover uses.
 */
function customerWrites(chat: number, text: string): void {
    const id = STAMP * 100 + ++sequence;
    inCompany(`dispatch_sync(new App\\Jobs\\Conversations\\NormalizeInbound('telegram', 'fixture_live_bot', ['update_id' => ${id}, 'message' => ['message_id' => ${id}, 'date' => ${Math.floor(STAMP / 1000)}, 'text' => '${text}', 'from' => ['id' => ${chat}, 'first_name' => 'Fixture Player ${chat}'], 'chat' => ['id' => ${chat}, 'type' => 'private']]]));
$inCompany();
$c = App\\Models\\Conversation::query()->where('external_chat_id', '${chat}')->firstOrFail();
if ($c->open_ticket_id === null) { DB::transaction(fn () => app(App\\Domain\\Tickets\\Creation\\CreateTicket::class)->create(new App\\Domain\\Tickets\\Creation\\NewTicket(conversation: $c, source: App\\Domain\\Tickets\\Creation\\TicketSource::AiHandoff))); }`);
}
let chats = 0;
const newChat = (): number => (STAMP % 1_000_000_000) * 10 + ++chats;

const email = (name: string): string => `live-${name}-fixture@fixture.example`;

const userId = (name: string): string =>
    inCompany(`echo App\\Models\\User::query()->where('email','${email(name)}')->value('id');`);

/** How many messages with exactly this text the company has, whoever wrote them. */
const messagesWith = (text: string): string =>
    inCompany(`echo DB::table('messages')->where('body', '${text}')->count();`);

const ticketStatus = (chat: number): string =>
    inCompany(
        `echo DB::table('tickets')->whereIn('conversation_id', DB::table('conversations')->where('external_chat_id','${chat}')->select('id'))->orderByDesc('created_at')->value('status');`,
    );

async function openInbox(page: Page): Promise<void> {
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect
        .poll(async () => (await page.evaluate(() => window.__inboxLive()))?.status, {
            timeout: 15_000,
        })
        .toBe('up');
    await page.locator('[data-view="unassigned"]').first().click();
    await page.evaluate(() => window.__inboxOffline.setJitterMax(0));
}

/** Somebody signs in on THIS page — the same browser, whoever used it before. */
async function signInOn(page: Page, name: string): Promise<void> {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.setViewportSize(V1440);
    await page.goto('/login');
    await page.locator('#login-email').fill(email(name));
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await openInbox(page);
}

const row = (page: Page, text: string) => page.locator('[data-ticket]', { hasText: text });
const bubble = (page: Page, text: string) => page.locator('[data-message]', { hasText: text });

async function clickRow(page: Page, text: string): Promise<void> {
    await row(page, text).locator('[data-role="row-open"]').click(ARRIVES);
}

/** Opens the customer's thread; answers with the conversation id (from its live channel). */
async function openChat(page: Page, text: string): Promise<string> {
    await clickRow(page, text);
    await expect(page.locator('[data-message]').first()).toBeVisible();
    await expect(page.getByTestId('composer')).toBeVisible();
    let conversation = '';
    await expect
        .poll(async () => {
            conversation =
                (await page.evaluate(() => window.__inboxLive()))?.channels
                    .find((channel) => channel.includes('.conversation.'))
                    ?.split('.')
                    .pop() ?? '';
            return conversation;
        })
        .not.toBe('');
    return conversation;
}

/** A route of the real application, called as the person signed in on this page. */
async function call(page: Page, method: string, path: string, body: unknown = {}): Promise<number> {
    return page.evaluate(
        async ([m, p, b]) => {
            const xsrf = /XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '';
            const response = await fetch(p as string, {
                method: m as string,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': decodeURIComponent(xsrf),
                },
                body: JSON.stringify(b),
            });
            return response.status;
        },
        [method, path, body],
    );
}

/**
 * The session ends without a sign-out — the cookie is gone, nobody pressed anything, so
 * nothing was deleted from the device. The page itself has not noticed: it is still away.
 */
async function sessionEnds(page: Page): Promise<void> {
    await page.context().clearCookies();
    await page.unroute(SYNC);
}

/** A fresh customer with an open ticket of One's own: nothing of it outlives the test. */
async function ownTicket(page: Page, chat: number): Promise<string> {
    const words = `please look at this ${chat}`;
    customerWrites(chat, words);
    await signInOn(page, 'one');
    await expect(row(page, words)).toBeVisible(ARRIVES);
    const ticket = await row(page, words).getAttribute('data-ticket');
    const conversation = await openChat(page, words);
    expect(await call(page, 'POST', `/inbox/t/${ticket}/claim`)).toBe(200);
    await expect.poll(() => ticketStatus(chat)).toBe('open');
    return conversation;
}

async function sendAndResolve(page: Page): Promise<void> {
    await page.getByTestId('split-toggle').click();
    await page.getByTestId('send-resolve').click();
}

// E-03 — a proof of the SERVER's answer to a repeated send (first the key, then everything
// else). The page before this repair already repeated an unchanged text under its first
// key, so against the repaired server it passes this test too.
test('Doc 07 FR-21: a lost answer on "Send & Resolve" - sending again changes nothing by itself and asks nothing', async ({
    page,
    context,
}) => {
    const chat = newChat();
    await ownTicket(page, chat);
    const sent = sendsOf(context);
    const reply = `done and resolved ${chat}`;
    // The server sent the reply and resolved the ticket; the page never heard.
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');

    await page.getByTestId('composer-input').fill(reply);
    await sendAndResolve(page);
    await noticedTheLoss(page, lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    await expect(page.getByTestId('composer-input')).toHaveValue(reply);
    expect(ticketStatus(chat)).toBe('resolved');

    await sendAndResolve(page);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await expect(page.getByTestId('reopen-dialog')).toHaveCount(0);
    await expect(page.getByTestId('held-send-dialog')).toHaveCount(0);
    await expect(page.getByTestId('transition-rollback')).toHaveCount(0); // it IS resolved
    expect(of(sent, reply)).toHaveLength(2);
    expect(sent[1]?.key).toBe(sent[0]?.key);
    await expect(bubble(page, reply)).toHaveCount(1, ARRIVES);
    expect(messagesWith(reply)).toBe('1');
    expect(ticketStatus(chat)).toBe('resolved');
});

// E-04 — as E-03, a proof of the server's answer; of the page it needs only the strip it
// already had, and the strip's new `data-detail`.
test('Doc 07 FR-21: a replay whose ticket is no longer in the asked status shows "Reply sent - the status change was refused" with the one-tap retry', async ({
    page,
}) => {
    const chat = newChat();
    const conversation = await ownTicket(page, chat);
    const reply = `resolved, then reopened ${chat}`;
    const lost = await firstAnswerLost(page, REPLY_DOOR, 'server saved it');

    await page.getByTestId('composer-input').fill(reply);
    await sendAndResolve(page);
    await noticedTheLoss(page, lost, 1);
    await expect.poll(async () => (await machine(page)).state, RETURNS).toBe('online');
    expect(ticketStatus(chat)).toBe('resolved');

    // Meanwhile the ticket is open again — through the real door, not by this send.
    expect(
        await call(page, 'POST', `/inbox/thread/${conversation}/transition`, { to: 'open' }),
    ).toBe(200);
    expect(ticketStatus(chat)).toBe('open');

    await sendAndResolve(page);
    // The reply is there (once); the status is NOT what was asked, and the page says so
    // instead of resolving again behind the agent's back.
    const strip = page.getByTestId('transition-rollback');
    await expect(strip).toBeVisible();
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    await expect(page.getByTestId('reopen-dialog')).toHaveCount(0);
    expect(ticketStatus(chat)).toBe('open');
    expect(messagesWith(reply)).toBe('1');
    await expect(bubble(page, reply)).toHaveCount(1, ARRIVES);
    const detail = (await strip.getAttribute('data-detail')) ?? '';
    expect(detail).not.toBe('');
    expect(detail).not.toContain('Exception');

    // One tap, and now it is the agent's own decision.
    await page.getByTestId('transition-retry').click();
    await expect(strip).toHaveCount(0);
    await expect.poll(() => ticketStatus(chat)).toBe('resolved');
});

// E-05
test("Doc 07 SEC-03: another person who signs in on the same browser never sees and never sends the first person's waiting reply", async ({
    page,
    context,
}) => {
    const chat = newChat();
    const words = `first words ${chat}`;
    const reply = `written by one, never sent ${chat}`;
    customerWrites(chat, words);
    await signInOn(page, 'one');
    await openChat(page, words);
    await away(page);
    await queue(page, reply, 1);

    await sessionEnds(page);
    const sent = sendsOf(context);
    await signInOn(page, 'two');
    // Two's page has started: the page before this repair sent One's reply at that
    // start, under Two's name (and the ticket became Two's).
    expect(sent).toEqual([]);
    await openChat(page, words);
    expect(sent).toEqual([]);
    expect((await flushNow(page)).queued).toBe(0);
    expect(sent).toEqual([]);
    expect(messagesWith(reply)).toBe('0');
    await nothingShown(page);
    await expect(page.getByText(reply)).toHaveCount(0);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
    const seen = await machine(page);
    expect([seen.held, seen.setAside, seen.refusedCount, seen.lost]).toEqual([0, 0, 0, 0]);

    // It is still on the device, and still One's — for when One comes back.
    expect(await stored(page)).toEqual([
        { id: expect.any(String), owner: userId('one'), state: 'waiting' },
    ]);
    expect(seen.owner).toBe(userId('two'));
});

// E-06
test('Doc 07 SEC-03: the first person signs in again - the old waiting reply is not sent by itself; they are asked and decide', async ({
    page,
    context,
}) => {
    const chat = newChat();
    const words = `first words ${chat}`;
    const [discarded, sentNow] = [
        `written before, discarded ${chat}`,
        `written before, sent now ${chat}`,
    ];
    customerWrites(chat, words);
    await signInOn(page, 'one');
    await openChat(page, words);
    const sent = sendsOf(context);
    const dialog = page.getByTestId('held-send-dialog');

    // The first time: "discard".
    await away(page);
    await queue(page, discarded, 1);
    await sessionEnds(page);
    await signInOn(page, 'one');
    // The new page has started: the page before this repair sent the reply at that start.
    expect(sent).toEqual([]);
    await clickRow(page, words);
    await expect(page.getByTestId('composer')).toBeVisible();
    expect(sent).toEqual([]);
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('data-reason', 'earlier_session');
    await expect(page.getByTestId('held-send-text')).toHaveText(discarded);
    await page.getByTestId('held-send-discard').click();
    await expect(dialog).toHaveCount(0);
    await expect.poll(() => stored(page)).toEqual([]);
    expect(sent).toEqual([]);

    // The second time: "send now" — the same send, once, as the person who wrote it.
    await away(page);
    await queue(page, sentNow, 1);
    await sessionEnds(page);
    await signInOn(page, 'one');
    await clickRow(page, words);
    await expect(dialog).toBeVisible();
    await expect(page.getByTestId('held-send-text')).toHaveText(sentNow);
    expect(sent).toEqual([]);
    const kept = await stored(page);
    expect(kept.map((one) => one.state)).toEqual(['needs_decision']);

    await page.getByTestId('held-send-confirm').click();
    await expect.poll(() => sent.length, RETURNS).toBe(1);
    await expect(dialog).toHaveCount(0);
    expect(sent[0]?.key).toBe(kept[0]?.id);
    expect(sent[0]?.queuedBy).toBe((await machine(page)).owner);
    await expect(bubble(page, sentNow)).toHaveCount(1, ARRIVES);
    await expect.poll(() => stored(page)).toEqual([]);
    expect(sent).toHaveLength(1);
    expect([messagesWith(sentNow), messagesWith(discarded)]).toEqual(['1', '0']);
});

// E-07
test('Doc 07 SEC-03: a stale tab of the first person cannot send under the second person - the server refuses and nothing is written', async ({
    page,
    context,
}) => {
    const chat = newChat();
    const words = `first words ${chat}`;
    const reply = `in a stale tab of one ${chat}`;
    customerWrites(chat, words);
    await signInOn(page, 'one');
    await openChat(page, words);
    const back = await away(page);
    await queue(page, reply, 1);

    // One's session is gone, and in another tab of the same browser Two signs in.
    await context.clearCookies();
    const sent = sendsOf(context);
    const theirs = await context.newPage();
    await signInOn(theirs, 'two');
    const two = userId('two');
    // Two's own tab never sends One's reply (the page before this repair did, at its start).
    expect(sent).toEqual([]);

    // One's old tab comes back online — with Two's cookie — and tries its waiting reply. The
    // real server answers; the answer is read here on its way to the page, because the page
    // leaves the moment it has it.
    const answers: { status: number; code: string | undefined }[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        const response = await route.fetch();
        const answer = (await response.json().catch(() => null)) as { code?: string } | null;
        answers.push({ status: response.status(), code: answer?.code });
        await route.fulfill({ response });
    });
    await back();
    await expect.poll(() => answers.length, RETURNS).toBeGreaterThan(0);
    expect(answers[0]).toEqual({ status: 409, code: 'queued_send_owner_mismatch' });
    expect(messagesWith(reply)).toBe('0');

    // The tab becomes the page of who is signed in; One's reply is not shown to them, and
    // it is still on the device, still One's.
    await page.waitForFunction(
        (id) => (window as unknown as Partial<Seams>).__inboxOffline?.state().owner === id,
        two,
        RETURNS,
    );
    await dismissCoachMarks(page);
    await page.locator('[data-view="unassigned"]').first().click();
    await clickRow(page, words);
    await expect(page.getByTestId('composer')).toBeVisible();
    await nothingShown(page);
    await expect(page.getByText(reply)).toHaveCount(0);
    expect(await stored(page)).toEqual([
        { id: expect.any(String), owner: userId('one'), state: 'waiting' },
    ]);
    expect(messagesWith(reply)).toBe('0');
});
