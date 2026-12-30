import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * ADR 0045 (Doc 06 FR-21, Doc 07 FR-15): one chat can hold several live tickets (a split). The panel, its
 * buttons, the keys, ⌘K and "Send and resolve" belong to the ticket that was CLICKED. It stays there when that
 * ticket is closed, by this person or by another one; only a ticket that begins after that takes its place.
 *
 * A = the seeded #4801. B = split from it here, so B is the newer one.
 */

const PASSWORD = 'browser-fixture-password';
const A_NUMBER = 4801;

function artisan(...args: string[]): string {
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
}

const seed = () => artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');

type Ticket = { id: string; number: number; status: string; [column: string]: unknown };
type Thread = { tickets: Ticket[]; messages: { id: string }[] };
let chat = '';
let A: Ticket;
let B: Ticket;

/** A door asked from the page, as the page itself does it. */
async function ask(page: Page, path: string, body?: object): Promise<Record<string, unknown>> {
    return page.evaluate(
        async ([url, json]) => {
            const token = document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '';
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(token),
            };
            const response = await fetch(
                url,
                json === null ? { headers } : { method: 'POST', headers, body: json },
            );
            return (await response.json()) as Record<string, unknown>;
        },
        [path, body === undefined ? null : JSON.stringify(body)] as const,
    );
}

const statuses = async (page: Page): Promise<string[]> => {
    const { tickets } = (await ask(page, `/inbox/thread/${chat}`)) as unknown as Thread;
    return [A, B].map((one) => tickets.find((ticket) => ticket.id === one.id)?.status ?? 'gone');
};

async function signIn(page: Page): Promise<void> {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await toInbox(page);
}

async function toInbox(page: Page): Promise<void> {
    await page.goto('/inbox');
    await dismissCoachMarks(page);
}

const rowOf = (page: Page, ticket: Ticket) => page.locator(`[data-ticket="${ticket.id}"]`);
const panelNumber = (page: Page) => page.getByTestId('ticket-panel-number');
const click = (page: Page, ticket: Ticket) =>
    rowOf(page, ticket).locator('[data-role="row-open"]').click();

async function open(page: Page, ticket: Ticket): Promise<void> {
    await click(page, ticket);
    await expect(panelNumber(page)).toHaveText(`#${ticket.number}`);
}

/** The status and priority doors answer from here and record which ticket they were asked for. */
async function recordDoors(page: Page): Promise<string[]> {
    const asked: string[] = [];
    await page.route(
        /\/inbox\/(t|thread)\/[^/]+\/(claim|priority|transition|tags\/add)$/,
        async (route) => {
            const path = new URL(route.request().url()).pathname;
            const door = path.split('/').slice(4).join('/');
            const body = (route.request().postDataJSON() ?? {}) as { ticket_id?: string };
            const id = path.startsWith('/inbox/t/') ? path.split('/')[3] : body.ticket_id;
            asked.push(`${door} ${id === A.id ? 'A' : id === B.id ? 'B' : String(id)}`);
            await route.fulfill({ json: { ok: true } });
        },
    );
    return asked;
}

test.beforeEach(async ({ page }) => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    seed(); // it also closes the split tickets of the test before
    await signIn(page);
    const row = page.locator('[data-ticket]', { hasText: `#${A_NUMBER}` });
    const id = (await row.getAttribute('data-ticket')) ?? '';
    const answer = page.waitForResponse((r) => /\/inbox\/thread\/[^/?]+(\?.*)?$/.test(r.url()));
    await row.locator('[data-role="row-open"]').click();
    const thread = (await (await answer).json()) as Thread;
    chat = new URL((await answer).url()).pathname.split('/')[3] ?? '';
    A = { id, number: A_NUMBER, status: 'open' };
    const made = await ask(page, `/inbox/t/${id}/split`, {
        message_ids: [thread.messages[0]?.id],
        subject: 'the second matter',
    });
    B = { id: String(made.ticket_id), number: Number(made.number), status: 'new' };
    await ask(page, `/inbox/t/${B.id}/claim`, {}); // into the same list
    await toInbox(page);
    await expect(rowOf(page, A)).toBeVisible();
    await expect(rowOf(page, B)).toBeVisible();
});

test.afterAll(() => {
    seed();
});

test('Doc 07 FR-15 / Doc 06 FR-21: the panel, its buttons, the keys and the ⌘K text belong to the clicked ticket', async ({
    page,
}) => {
    const asked = await recordDoors(page);
    const pick = page.getByTestId('action-palette-item').first();

    for (const [name, ticket] of [
        ['A', A],
        ['B', B],
        ['A', A], // and back: the chat is the same, only the ticket changes
    ] as const) {
        asked.length = 0;
        await open(page, ticket);
        await page.getByTestId('panel-priority').selectOption('low');
        await expect.poll(() => asked).toEqual([`priority ${name}`]);
        await page.getByTestId('panel-status-resolved').click();
        await expect.poll(() => asked.slice(1)).toEqual([`transition ${name}`]);
        await page.locator('body').press('Escape');
        await page.keyboard.press('i');
        await expect.poll(() => asked.slice(2)).toEqual([`claim ${name}`]);
        await page.keyboard.press('s');
        await pick.click();
        await expect.poll(() => asked.slice(3)).toEqual([`transition ${name}`]);
        await page.keyboard.press('e');
        await expect.poll(() => asked.slice(4)).toEqual([`transition ${name}`]);

        await page.keyboard.press('ControlOrMeta+k');
        await expect(page.getByTestId('palette-actions')).toContainText(`#${ticket.number}`);
        await page.keyboard.press('Escape');
    }
});

test('ADR 0045: a ticket this person closes stays in the panel; the other one is not put under their hand', async ({
    page,
}) => {
    await open(page, A);
    const saved = page.waitForResponse('**/transition');
    await page.getByTestId('panel-status-resolved').click();
    expect((await saved).ok()).toBe(true);
    await expect.poll(() => statuses(page)).toEqual(['resolved', 'open']);

    // The page has read the chat again.
    await expect(page.getByTestId('panel-status-resolved')).toHaveAttribute('aria-pressed', 'true');
    await expect(panelNumber(page)).toHaveText(`#${A.number}`);
});

test('ADR 0045: a colleague closes the ticket meanwhile: no button and no key acts on the other one', async ({
    page,
    browser,
}) => {
    await open(page, A);
    const other = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
    await signIn(other);
    await ask(other, `/inbox/thread/${chat}/transition`, { to: 'resolve', ticket_id: A.id });
    expect(await statuses(other)).toEqual(['resolved', 'open']);

    await page.locator('body').press('Escape');
    const answered = page.waitForResponse('**/transition');
    await page.keyboard.press('e');
    await answered;
    await expect(page.getByTestId('panel-status-resolved')).toHaveAttribute('aria-pressed', 'true');
    await expect(panelNumber(page)).toHaveText(`#${A.number}`);
    expect(await statuses(other)).toEqual(['resolved', 'open']);
    await other.context().close();
});

/** The chat as the server sends it, changed before the page reads it. */
async function changeThread(page: Page, change: (thread: Thread) => void): Promise<void> {
    await page.route(new RegExp(`/inbox/thread/${chat}(\\?.*)?$`), async (route) => {
        const response = await route.fetch();
        const thread = (await response.json()) as Thread;
        change(thread);
        await route.fulfill({ response, json: thread });
    });
}

for (const began of ['after', 'before'] as const) {
    test(`ADR 0045: the shown ticket is closed; one that began ${began} that ${began === 'after' ? 'takes its place, and the keys go with it' : 'does not, also when the page hears of both at once'}`, async ({
        page,
    }) => {
        const asked = await recordDoors(page);
        await open(page, A);
        const next = { id: '01900000-0000-7000-8000-000000004999', number: 4999 };
        await changeThread(page, ({ tickets }) => {
            const old = tickets.find((ticket) => ticket.id === A.id);
            if (!old) return;
            tickets.push({
                ...old,
                ...next,
                created_at: began === 'after' ? '2026-12-30 09:00:01+00' : '2026-12-30 08:59:59+00',
            });
            Object.assign(old, { status: 'resolved', resolved_at: '2026-12-30 09:00:00+00' });
        });
        await page.getByTestId('panel-priority').selectOption('low'); // the page reads the chat again
        if (began === 'after') {
            await expect(panelNumber(page)).toHaveText(`#${next.number}`);
        } else {
            await expect(page.getByTestId('panel-status-resolved')).toHaveAttribute(
                'aria-pressed',
                'true',
            );
            await expect(panelNumber(page)).toHaveText(`#${A.number}`);
        }
        await page.getByTestId('panel-priority').blur(); // not Escape: the row stays lit
        await page.keyboard.press('e');
        await expect
            .poll(() => asked)
            .toEqual(['priority A', began === 'after' ? `transition ${next.id}` : 'transition A']);
        await page.unrouteAll({ behavior: 'ignoreErrors' }); // an answer can still be under way
    });
}

test('ADR 0045: a click on a ticket the open chat does not know yet: the page asks for it, and shows and names that one', async ({
    page,
}) => {
    let known = false;
    await changeThread(page, (thread) => {
        if (!known) thread.tickets = thread.tickets.filter((ticket) => ticket.id !== B.id);
    });
    await open(page, A);
    known = true;
    await open(page, B);
    await open(page, A);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('ADR 0045 / Doc 06 FR-18: "Open #" on a merged ticket shows the ticket it names, also in the same chat', async ({
    page,
}) => {
    await ask(page, '/inbox/merge', { target_id: B.id, source_ids: [A.id] });
    await page.goto(`/inbox/t/${A.id}`);
    await expect(page.getByTestId('merged-banner')).toBeVisible();
    await expect(panelNumber(page)).toHaveText(`#${A.number}`);
    await page.getByTestId('merged-open-survivor').click();
    await expect(panelNumber(page)).toHaveText(`#${B.number}`);
});

test('Doc 07 FR-21: "Send and resolve" is about the clicked ticket, directly and from the waiting list', async ({
    page,
}) => {
    const sent: { then?: string; ticket_id?: string }[] = [];
    await page.route('**/inbox/thread/*/reply', async (route) => {
        sent.push(route.request().postDataJSON() as { then?: string; ticket_id?: string });
        await route.fulfill({
            status: 201,
            json: {
                message_id: '01900000-0000-7000-8000-000000000001',
                delivery_state: 'queued',
                transition: { ok: false, to: 'resolved', detail: 'fixture' },
                superseded: null,
            },
        });
    });
    const asked = await recordDoors(page);
    const sendAndResolve = async (text: string): Promise<void> => {
        await page.getByTestId('composer-input').fill(text);
        await page.getByTestId('split-toggle').click();
        await page.getByTestId('send-resolve').click();
    };

    await open(page, A);
    await sendAndResolve('for the first matter');
    await expect
        .poll(() => sent.map((one) => [one.then, one.ticket_id]))
        .toEqual([['resolve', A.id]]);
    // The status half was refused: the one-tap retry asks for the same ticket, also when the panel has moved on.
    await click(page, B);
    await expect(panelNumber(page)).toHaveText(`#${B.number}`);
    await page.getByTestId('transition-retry').click();
    await expect.poll(() => asked).toEqual(['transition A']);

    // Without a connection the reply waits, and keeps its ticket.
    await open(page, A);
    let through = false;
    await page.route('**/inbox/sync**', async (route) => {
        if (through) await route.continue();
        else await route.abort('failed');
    });
    await page.evaluate(() => window.__inboxOffline.drop());
    await sendAndResolve('for the first matter, later');
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await click(page, B);
    through = true;
    await expect
        .poll(() => sent.map((one) => [one.then, one.ticket_id]), { timeout: 40_000 })
        .toEqual([
            ['resolve', A.id],
            ['resolve', A.id],
        ]);
});

test('ADR 0045: a plain reply names the ticket on the page, directly and from the waiting list', async ({
    page,
}) => {
    const sent: { then?: string; ticket_id?: string }[] = [];
    await page.route('**/inbox/thread/*/reply', async (route) => {
        sent.push(route.request().postDataJSON() as { then?: string; ticket_id?: string });
        await route.fulfill({
            status: 201,
            json: {
                message_id: '01900000-0000-7000-8000-000000000001',
                delivery_state: 'queued',
                transition: null,
                superseded: null,
            },
        });
    });
    await open(page, A);
    await page.getByTestId('composer-input').fill('a plain reply');
    await page.getByTestId('composer-send').click();
    await expect
        .poll(() => sent.map((one) => [one.then, one.ticket_id]))
        .toEqual([[undefined, A.id]]);

    let through = false;
    await page.route('**/inbox/sync**', async (route) => {
        if (through) await route.continue();
        else await route.abort('failed');
    });
    await page.evaluate(() => window.__inboxOffline.drop());
    await page.getByTestId('composer-input').fill('a plain reply, later');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await click(page, B);
    through = true;
    await expect
        .poll(() => sent.map((one) => [one.then, one.ticket_id]), { timeout: 40_000 })
        .toEqual([
            [undefined, A.id],
            [undefined, A.id],
        ]);
});

test('ADR 0045: two waiting replies about two tickets, both status changes refused: each says so, names its ticket and asks again for its own', async ({
    page,
}) => {
    await page.route('**/inbox/thread/*/reply', (route) =>
        route.fulfill({
            status: 201,
            json: {
                message_id: '01900000-0000-7000-8000-000000000001',
                delivery_state: 'queued',
                transition: { ok: false, to: 'resolved', detail: 'fixture' },
                superseded: null,
            },
        }),
    );
    const asked = await recordDoors(page);
    let through = false;
    await page.route('**/inbox/sync**', async (route) => {
        if (through) await route.continue();
        else await route.abort('failed');
    });
    await open(page, A);
    await page.evaluate(() => window.__inboxOffline.drop());
    for (const [waiting, ticket] of [A, B].entries()) {
        await click(page, ticket);
        await page.getByTestId('composer-input').fill(`about ${ticket.number}`);
        await page.getByTestId('split-toggle').click();
        await page.getByTestId('send-resolve').click();
        await expect(page.getByTestId('queued-send-chip')).toHaveCount(waiting + 1);
    }
    through = true;
    const strips = page.getByTestId('transition-rollback');
    await expect(strips).toHaveCount(2, { timeout: 40_000 });
    await expect(strips.nth(0)).toContainText(`#${A.number}`);
    await expect(strips.nth(1)).not.toContainText('#'); // the ticket in the panel
    await strips.nth(0).getByTestId('transition-retry').click();
    await expect(strips).toHaveCount(1);
    await strips.nth(0).getByTestId('transition-retry').click();
    await expect(strips).toHaveCount(0);
    expect(asked).toEqual(['transition A', 'transition B']);
});

test('Doc 06 EC-08 / ADR 0045: "Reopen and send" keeps the ticket of the first press, also when the agent comes back through the other row', async ({
    page,
}) => {
    const sent: { then?: string; ticket_id?: string; confirm_reopen?: boolean }[] = [];
    let answer: (() => Promise<void>) | null = null;
    await page.route('**/inbox/thread/*/reply', async (route) => {
        sent.push(route.request().postDataJSON() as (typeof sent)[number]);
        answer = () =>
            route.fulfill({
                status: 409,
                json: { status: 409, code: 'reopen_confirmation_required', title: 'fixture' },
            });
    });
    await open(page, A);
    const text = 'for the first matter, a question comes';
    await page.getByTestId('composer-input').fill(text);
    await expect.poll(async () => (await ask(page, `/inbox/thread/${chat}/draft`)).body).toBe(text); // it comes back into the box from there
    await page.getByTestId('split-toggle').click();
    await page.getByTestId('send-resolve').click();
    await expect.poll(() => sent.length).toBe(1);

    await page
        .locator(`[data-ticket]:not([data-ticket="${A.id}"]):not([data-ticket="${B.id}"])`)
        .first()
        .locator('[data-role="row-open"]')
        .click();
    await expect(panelNumber(page)).not.toHaveText(`#${A.number}`);
    await open(page, B);
    await expect(page.getByTestId('composer-input')).toHaveValue(text);
    await (answer as (() => Promise<void>) | null)?.();
    await page.getByTestId('reopen-confirm').click();
    await expect
        .poll(() => sent.map((one) => [one.then, one.ticket_id, one.confirm_reopen]))
        .toEqual([
            ['resolve', A.id, undefined],
            ['resolve', A.id, true],
        ]);
});
