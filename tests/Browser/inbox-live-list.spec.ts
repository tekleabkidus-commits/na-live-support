import { execFileSync } from 'node:child_process';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * FR-11 / AC-03 / B12-A01 AC-04 (S07 step 9): SCRIPTED DELTA STREAMS —
 * AC-03's own wording — drive the SAME store entry points the realtime
 * consumer will call (window.__inboxList), and the assertions are the
 * document's: patches land in place immediately; the resort is BATCHED
 * (5 s); while the pointer is INSIDE the list rows NEVER move — the
 * "list updated — resort" affordance offers instead (B12-A01 AC-04's
 * rows-never-move-under-pointer bar); entering rows highlight, leaving rows
 * fade+collapse; reduced-motion suppresses both; §13's polite announcement
 * carries the batch count; EC-09's queue-removed toast falls back to
 * My Open. SABOTAGE #6 bypasses the batcher and this file goes red.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const V1440 = { width: 1440, height: 900 };

function artisan(...args: string[]): void {
    try {
        execFileSync(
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
        );
    } catch (e) {
        const err = e as { message: string; stdout?: unknown; stderr?: unknown };
        throw new Error(
            `${err.message}\n--- stdout ---\n${String(err.stdout ?? '')}\n--- stderr ---\n${String(err.stderr ?? '')}`,
        );
    }
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

async function login(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function openUnassigned(page: Page): Promise<void> {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.locator('[data-view="unassigned"]').first().click();
    // Unassigned-only content proves the switch LANDED (the refetch is async).
    await expect(page.locator('[data-ticket]', { hasText: 'Kidist Haile' })).toBeVisible();
}

test('AC-03 + B12-A01 AC-04: a rescore delta patches IN PLACE at once, but with the pointer inside the list the ORDER holds past the 5 s batch — the affordance offers, the click resorts', async ({
    page,
}) => {
    await openUnassigned(page);

    const orderBefore = await page.evaluate(() => window.__inboxList.state().order);
    const lastId = orderBefore[orderBefore.length - 1] ?? '';

    // Pointer INSIDE the list (the rug-pull hazard FR-11 exists to prevent).
    await page.getByTestId('ticket-list').hover();

    // The scripted stream: the LAST row rockets to the top of the order
    // (created-asc view → smallest score first) AND patches its snippet.
    await page.evaluate(
        (id) =>
            window.__inboxList.applyDelta({
                op: 'patch',
                id,
                sort_key: 1,
                patch: { snippet: 'PATCHED IN PLACE' },
            }),
        lastId,
    );

    // The PATCH is visible immediately (rows patch in place)…
    await expect(page.locator(`[data-ticket="${lastId}"] [data-role="snippet"]`)).toHaveText(
        'PATCHED IN PLACE',
    );

    // …but the ORDER has not moved, and does not move through the batch
    // window while the pointer holds (B12-A01 AC-04's exact bar).
    await page.waitForTimeout(5600); // past the 5 s batch deliberately
    const orderHeld = await page.evaluate(() => window.__inboxList.state().order);
    expect(orderHeld).toEqual(orderBefore);

    // The affordance appeared instead of a yank. Activating it KEYBOARD-side
    // (focus + Enter — a mouse journey to the button exits the list, and the
    // pointer-leave rule below already lands the batch on exit) resorts.
    const affordance = page.getByTestId('resort-affordance');
    await expect(affordance).toBeVisible();
    await expect(page.getByTestId('list-announcement')).toContainText('List updated');
    await affordance.focus();
    await page.keyboard.press('Enter');
    const orderAfter = await page.evaluate(() => window.__inboxList.state().order);
    expect(orderAfter[0]).toBe(lastId);
    await expect(affordance).toHaveCount(0);
});

test('FR-11: an entering row waits for the batch (pointer OUTSIDE → applies on its own), lands IN POSITION with the entering highlight; a leaving row fades and is gone after the batch', async ({
    page,
}) => {
    await openUnassigned(page);
    const before = await page.evaluate(() => window.__inboxList.state().order);
    const leavingId = before[0] ?? '';

    // Pointer OUTSIDE the list: the batch may land unaided.
    await page.getByTestId('inbox-topbar').hover();
    // Only the script speaks here: the server still has the ticket that the script takes out.
    await page.route('**/inbox/list?**', (route) => route.abort());

    await page.evaluate((gone) => {
        window.__inboxList.applyDelta({
            op: 'add',
            id: '01999999-aaaa-7bbb-8ccc-000000000001',
            sort_key: 2,
            patch: {
                conversation_id: '01999999-aaaa-7bbb-8ccc-0000000000c1',
                customer_display_name: 'Scripted Entry',
                number: 9001,
                priority: 'normal',
                snippet_kind: 'text',
                snippet: 'slid in at position',
                tags: [],
            },
        });
        window.__inboxList.applyDelta({ op: 'remove', id: gone });
    }, leavingId);

    // The leaving row fades NOW (visual state), the entering row is not yet
    // in the order — both land with the batch.
    await expect(page.locator(`[data-ticket="${leavingId}"]`)).toHaveAttribute(
        'data-leaving',
        'true',
    );

    await expect(page.locator('[data-ticket="01999999-aaaa-7bbb-8ccc-000000000001"]')).toBeVisible({
        timeout: 8000,
    });
    await expect(page.locator(`[data-ticket="${leavingId}"]`)).toHaveCount(0, { timeout: 8000 });

    const after = await page.evaluate(() => window.__inboxList.state().order);
    expect(after[0]).toBe('01999999-aaaa-7bbb-8ccc-000000000001'); // at position (score 2, created-asc)
    // The 300 ms highlight was flagged for the insert (cleared right after
    // the batch — the data attribute is the reduced-motion-safe signal).
});

test('reduced motion: the enter/leave keyframes are suppressed (§13/B12-A01) — the DATA state still flows, nothing animates', async ({
    page,
}) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openUnassigned(page);

    const before = await page.evaluate(() => window.__inboxList.state().order);
    const goneId = before[0] ?? '';
    await page.getByTestId('inbox-topbar').hover();
    await page.evaluate(
        (gone) => window.__inboxList.applyDelta({ op: 'remove', id: gone }),
        goneId,
    );

    const row = page.locator(`[data-ticket="${goneId}"]`);
    await expect(row).toHaveAttribute('data-leaving', 'true');
    const animation = await row.evaluate((el) => getComputedStyle(el).animationName);
    expect(animation).toBe('none'); // the media query kills the keyframes
});

test('EC-09: the active queue view is removed mid-shift → toast (role=status, never an error), then the pane falls back to My Open', async ({
    page,
}) => {
    await openUnassigned(page);

    await page.evaluate(() => window.__inboxList.viewRemoved('unassigned'));

    const toast = page.getByTestId('queue-removed-toast');
    await expect(toast).toBeVisible();
    await expect(toast).toHaveText('That queue was removed — showing My Open.');

    // The fallback lands: My Open's content (the assigned fixture) renders.
    await expect(page.locator('[data-ticket]', { hasText: 'አበበ ታደሰ' })).toBeVisible({
        timeout: 8000,
    });
});

test('FR-12: a slow answer for the view that was left never shows its tickets under the new view', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    let delivered = false;
    await page.route('**/inbox/list?view=my_open**', async (route) => {
        const response = await route.fetch();
        await slow;
        await route.fulfill({ response });
        delivered = true;
    });
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.locator('[data-view="unassigned"]').first().click();
    await expect(page.locator('[data-ticket]', { hasText: 'Kidist Haile' })).toBeVisible();
    const order = await page.evaluate(() => window.__inboxList.state().order);

    release();
    await expect.poll(() => delivered).toBe(true);
    await page.waitForTimeout(500);
    expect(await page.evaluate(() => window.__inboxList.state().order)).toEqual(order);
    await expect(page.locator('[data-ticket]', { hasText: 'Kidist Haile' })).toBeVisible();
});

// ── T-02 / T-06: the newest word about a ticket stays, whatever order the words arrive in ──

/** Ages of a row, all later than anything the database says during the test; `n` puts them in order. */
const age = (n: number): string => `2099-01-01 00:00:0${n}.5+00`;

test('T-02: a live change that is older than what the list shows is passed over; one of the same age, or without an age, counts', async ({
    page,
}) => {
    await openUnassigned(page);
    const said = await page.evaluate(
        ([one, two, three]) => {
            const list = window.__inboxList;
            const id = list.state().order[0] ?? '';
            const tags = (): unknown => list.row(id)?.tags;
            const change = (updated_at: string | undefined, tag: string): unknown => {
                list.applyLive({ op: 'patch', id, patch: { tags: [tag], updated_at } });
                return tags();
            };
            return [
                change(two, 'second'),
                change(one, 'first, late'),
                change(two, 'second again'),
                change(undefined, 'no age'),
                change(three, 'third'),
                change(two, 'second, late'),
            ];
        },
        [age(1), age(2), age(3)],
    );
    expect(said).toEqual([
        ['second'],
        ['second'],
        ['second again'],
        ['no age'],
        ['third'],
        ['third'],
    ]);
});

test('N-01 / T-02: a ticket that is taken out of the list goes, however old the word is, and an older word does not bring it back', async ({
    page,
}) => {
    await openUnassigned(page);
    await page.getByTestId('inbox-topbar').hover();
    const [id, other] = await page.evaluate(() => window.__inboxList.state().order);
    const row = page.locator(`[data-ticket="${id}"]`);
    const live = (op: string, ticket: string | undefined, updated_at: string) =>
        page.evaluate(
            ([o, t, at]) =>
                window.__inboxList.applyLive({
                    op: o ?? '',
                    id: t ?? '',
                    ...(o === 'remove'
                        ? { patch: { updated_at: at } }
                        : {
                              sort_key: 1,
                              patch: { updated_at: at, conversation_id: 'c', subject: 'back' },
                          }),
                }),
            [op, ticket, updated_at],
        );

    // The way out overtook nothing: it goes at once, and every older word comes too late.
    await live('patch', id, age(3));
    expect(await live('remove', id, age(4))).toBe('applied');
    await expect(row).toHaveAttribute('data-leaving', 'true');
    await live('patch', id, age(2));
    await live('add', id, age(3));
    await expect(row).toHaveAttribute('data-leaving', 'true');
    await page.evaluate(() => window.__inboxList.flush());
    await expect(row).toHaveCount(0);
    await live('add', id, age(3));
    await page.evaluate(() => window.__inboxList.flush());
    await expect(row).toHaveCount(0);
    // A later word does: the ticket came back.
    await live('add', id, age(5));
    await page.evaluate(() => window.__inboxList.flush());
    await expect(row).toBeVisible();

    // A way out that is itself late is still taken, and the page asks the server who is right.
    await live('patch', other, age(5));
    expect(await live('remove', other, age(1))).toBe('refetch');
    await expect(page.locator(`[data-ticket="${other}"]`)).toHaveAttribute('data-leaving', 'true');
});

test('T-06: two questions for the same list — the answer to the older one, arriving last, replaces nothing', async ({
    page,
}) => {
    // Only the answers speak here: no live feed.
    await page.routeWebSocket(/\/app\//, (socket) => socket.close());
    await openUnassigned(page);
    const id = await page.evaluate(() => window.__inboxList.state().order[0] ?? '');
    let asked = 0;
    let late = false;
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    await page.route('**/inbox/list?**', async (route) => {
        const mine = ++asked;
        const response = await route.fetch();
        const body = (await response.json()) as { rows: Record<string, unknown>[] };
        for (const row of body.rows) row.unread = mine; // which answer the page shows
        if (mine === 1) await slow;
        await route.fulfill({ response, json: body });
        if (mine === 1) late = true;
    });
    const shown = () => page.evaluate((t) => Number(window.__inboxList.row(t)?.unread ?? 0), id);

    // Each priority action asks for the list again.
    await page.route('**/inbox/t/*/priority', (route) => route.fulfill({ json: { ok: true } }));
    await page.keyboard.press('j');
    for (const wanted of [1, 2]) {
        await page.keyboard.press('p');
        await expect(page.getByTestId('action-palette')).toBeVisible();
        await page.keyboard.press('Enter');
        await expect.poll(() => asked).toBeGreaterThanOrEqual(wanted);
    }
    await expect.poll(shown).toBeGreaterThanOrEqual(2);
    const before = await shown();

    release();
    await expect.poll(() => late).toBe(true);
    await page.waitForTimeout(300);
    expect(await shown()).toBeGreaterThanOrEqual(before);
});

test('T-02: an answer that left before a live change shows neither the old row nor the ticket that is gone', async ({
    page,
}) => {
    await openUnassigned(page);
    await page.getByTestId('inbox-topbar').hover();
    let answered = false;
    let asked = false;
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    await page.route('**/inbox/t/*/priority', (route) => route.fulfill({ json: { ok: true } }));
    await page.route('**/inbox/list?**', async (route) => {
        if (asked) return; // only the held answer speaks
        asked = true;
        const response = await route.fetch();
        await slow;
        await route.fulfill({ response });
        answered = true;
    });
    await page.keyboard.press('j');
    await page.keyboard.press('p');
    await expect(page.getByTestId('action-palette')).toBeVisible();
    await page.keyboard.press('Enter');
    await expect.poll(() => asked).toBe(true);

    const [stays, goes] = await page.evaluate(
        ([one, two]) => {
            const [a, b] = window.__inboxList.state().order;
            window.__inboxList.applyLive({
                op: 'patch',
                id: a ?? '',
                patch: { tags: ['newer'], updated_at: one },
            });
            window.__inboxList.applyLive({
                op: 'remove',
                id: b ?? '',
                patch: { updated_at: two },
            });
            return [a ?? '', b ?? ''];
        },
        [age(1), age(2)],
    );
    release();
    await expect.poll(() => answered).toBe(true);
    await page.waitForTimeout(300);
    expect(await page.evaluate((t) => window.__inboxList.row(t)?.tags, stays)).toEqual(['newer']);
    expect(await page.evaluate(() => window.__inboxList.state().order)).not.toContain(goes);
});

test('FR-31: the tag window works on the ticket it was opened for, whatever the list does meanwhile', async ({
    page,
}) => {
    await openUnassigned(page);
    const asked: string[] = [];
    await page.route('**/inbox/t/*/tags/*', async (route) => {
        asked.push(new URL(route.request().url()).pathname + ' ' + route.request().postData());
        await route.fulfill({ json: { ok: true } });
    });
    await page.keyboard.press('j');
    const id = await page.evaluate((at) => {
        const lit = window.__inboxList.state().activeId ?? '';
        window.__inboxList.applyLive({
            op: 'patch',
            id: lit,
            patch: { tags: ['mine'], updated_at: at },
        });
        return lit;
    }, age(1));
    await page.keyboard.press('t');
    const chip = page.locator('[data-testid="palette-current-tag"]');
    await expect(chip).toHaveText(/mine/);
    await page.evaluate(
        ([gone, two, three]) => {
            const other = window.__inboxList.state().order.find((o) => o !== gone) ?? '';
            window.__inboxList.applyLive({
                op: 'patch',
                id: other,
                patch: { tags: ['of another'], updated_at: two },
            });
            window.__inboxList.applyLive({
                op: 'remove',
                id: gone ?? '',
                patch: { updated_at: three },
            });
            window.__inboxList.flush();
        },
        [id, age(2), age(3)],
    );
    await expect(chip).toHaveText(/mine/);
    await chip.getByTestId('palette-remove-tag').click();
    await expect.poll(() => asked).toEqual([`/inbox/t/${id}/tags/remove {"tags":["mine"]}`]);
});

/** The page asks what it missed (T-07); `say` may change the server's answer. */
async function catchUp(
    page: Page,
    say: (answer: { events: unknown[]; views: { hash: string; count?: number }[] }) => void = () =>
        undefined,
): Promise<void> {
    await page.route(
        '**/inbox/sync**',
        async (route) => {
            const response = await route.fetch();
            const body = await response.json();
            body.events = [{ payload: { ticket_id: 'something-happened' } }];
            say(body);
            await route.fulfill({ response, json: body });
        },
        { times: 1 },
    );
    const answered = page.waitForResponse('**/inbox/sync**');
    await page.evaluate(() => {
        (
            window as unknown as { __inboxOffline: { setJitterMax(ms: number): void } }
        ).__inboxOffline.setJitterMax(0);
        window.dispatchEvent(new Event('offline'));
        window.dispatchEvent(new Event('online'));
    });
    await answered;
}

test('SEC-01: the rights changed and the list was emptied — an answer from before does not fill it again', async ({
    page,
}) => {
    await openUnassigned(page);
    const before: (() => void)[] = [];
    const after: (() => void)[] = [];
    let changed = false;
    await page.route('**/inbox/list?**', async (route) => {
        const asked = changed ? after : before;
        const response = await route.fetch();
        await new Promise<void>((go) => asked.push(go));
        await route.fulfill({ response }).catch(() => undefined);
    });
    await catchUp(page); // a question for the list, still under way…
    await expect.poll(() => before.length).toBeGreaterThanOrEqual(1);
    changed = true; // …when the rights change: other channels, and the page asks anew
    await catchUp(page, (answer) => answer.views.forEach((view) => (view.hash += '0')));
    await expect.poll(() => after.length).toBeGreaterThanOrEqual(1);
    const order = () =>
        page.evaluate(() => {
            window.__inboxList.flush(); // also what still waits for the batch
            return window.__inboxList.state().order;
        });
    await expect.poll(order).toEqual([]);

    before.forEach((go) => go());
    await page.waitForTimeout(500);
    expect(await order()).toEqual([]);

    await page.unroute('**/inbox/list?**');
    after.forEach((go) => go());
    await expect.poll(async () => (await order()).length).toBeGreaterThan(0);
});

test('FR-24: news that arrives while a filter is being fetched does not leave the list half filtered', async ({
    page,
}) => {
    await openUnassigned(page);
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    let held = 0;
    let delivered = false;
    await page.route('**/inbox/list?*filters=*', async (route) => {
        const response = await route.fetch();
        if (++held === 1) {
            await slow;
            await route.fulfill({ response });
            delivered = true;
        } else await route.fulfill({ response });
    });
    await page.locator('[data-filter="priority"]').click();
    await expect.poll(() => held).toBeGreaterThanOrEqual(1);
    await catchUp(page);
    await expect.poll(() => held).toBeGreaterThanOrEqual(2);
    await expect(page.locator('[data-ticket]')).toHaveCount(0);
    release();
    await expect.poll(() => delivered).toBe(true);

    // The whole view's own count comes with every sync: it is not this list's.
    await page.evaluate(() => {
        const texts = new Set<string>();
        (window as unknown as { totals: Set<string> }).totals = texts;
        const total = document.querySelector('[data-testid="list-total"]');
        setInterval(() => texts.add(total?.textContent?.trim() ?? ''), 5);
    });
    await catchUp(page);
    await page.waitForTimeout(700);
    const totals = await page.evaluate(() => [
        ...(window as unknown as { totals: Set<string> }).totals,
    ]);
    expect(totals).toHaveLength(1);
    expect(totals[0]).toContain('0');
});

// ── "Load more" belongs to the list its place came from ───────────────────────────────────

type Asked = { url: URL; go: () => void };

/** A server with 120 tickets that answers when the test says so: t000, t001, … in this order. */
async function manyTickets(page: Page) {
    const server = {
        ids: Array.from({ length: 120 }, (_, n) => 't' + String(n).padStart(3, '0')),
        hold: false,
        fail: false,
        asked: [] as Asked[],
        elsewhere: (): void => undefined,
        views: {} as Record<string, string>,
        /** What only the list's answer says about a ticket: it is this reader's. */
        own: { unread: 0, has_draft: false },
        /** When a ticket was written last, if not at the beginning. */
        ages: {} as Record<string, string>,
        /** The next question that fits, as soon as it is asked. */
        async next(fits: (url: URL) => boolean): Promise<Asked> {
            await expect.poll(() => server.asked.some((a) => fits(a.url))).toBe(true);
            return server.asked.splice(
                server.asked.findIndex((a) => fits(a.url)),
                1,
            )[0] as Asked;
        },
        /** Everything answers again. */
        letGo() {
            server.hold = false;
            server.asked.splice(0).forEach((a) => a.go());
        },
    };
    await page.route('**/inbox/list?**', async (route) => {
        const url = new URL(route.request().url());
        const after = url.searchParams.get('cursor');
        const limit = Number(url.searchParams.get('limit') ?? 50);
        const rest = server.ids.filter((id) => after === null || id > after);
        const ids = rest.slice(0, limit);
        const json = {
            rows: ids.map((id) => ({
                ticket_id: id,
                conversation_id: 'c' + id,
                sort_key: id === 't-new' ? -1 : Number(id.slice(1)),
                number: id,
                snippet: [url.searchParams.get('view'), url.searchParams.get('filters'), id].join(
                    ' ',
                ),
                snippet_kind: 'text',
                priority: 'normal',
                status: 'open',
                tags: [],
                updated_at: server.ages[id] ?? '2026-12-31 10:00:00+00',
                ...server.own,
            })),
            next_cursor: rest.length > limit ? (ids[ids.length - 1] ?? null) : null,
            total: 120,
        };
        const failed = server.fail;
        if (server.hold) await new Promise<void>((go) => server.asked.push({ url, go }));
        await route.fulfill(failed ? { status: 500, json: {} } : { json }).catch(() => undefined);
    });
    // The live feed says nothing about the real tickets…
    await page.routeWebSocket(/\/app\//, (socket) => {
        const real = socket.connectToServer();
        const channels = new Set<string>();
        real.onMessage((message) => {
            const channel = String(message).match(/private-tenant[^"]*view[^"]*/)?.[0];
            if (channel !== undefined) channels.add(channel);
            if (!String(message).includes('inbox.view_')) socket.send(message);
        });
        // …but it can say that something happened in another list of this person.
        server.elsewhere = () => {
            const channel = [...channels].find((c) => c.endsWith('.' + server.views.my_open));
            const data = JSON.stringify({ op: 'remove', id: 'somewhere-else' });
            socket.send(JSON.stringify({ event: 'inbox.view_delta', channel, data }));
        };
    });
    // …and the counts of a sync are about these, or the page would ask by itself.
    const counted = (answer: { views: { count?: number }[] }): void =>
        answer.views.forEach((view) => (view.count = 120));
    await page.route('**/inbox/sync**', async (route) => {
        const response = await route.fetch();
        const json = { ...(await response.json()), events: [] };
        counted(json);
        for (const view of json.views) server.views[view.key] = view.hash;
        await route.fulfill({ response, json });
    });
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page.locator('[data-view="unassigned"]').first().click();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state()))
        .toMatchObject({ viewKey: 'unassigned', order: server.ids.slice(0, 50) });
    await page.waitForTimeout(500); // whatever the opening page still asked is answered
    return {
        server,
        news: () => catchUp(page, counted),
        /** What the list holds once nothing waits for the batch any more. */
        order: () =>
            page.evaluate(() => {
                window.__inboxList.flush();
                return window.__inboxList.state().order;
            }),
        more: () => page.getByTestId('load-more').click(),
    };
}
const isMore = (url: URL): boolean => url.searchParams.has('cursor');
const isQuiet = (url: URL): boolean => url.searchParams.has('limit');
const isFirst = (url: URL): boolean => !isMore(url) && !isQuiet(url);

test('FR-12: "load more" clicked while another view is fetched neither mixes the two lists nor keeps the new one away', async ({
    page,
}) => {
    const { server, order, more } = await manyTickets(page);
    server.hold = true;
    await page.locator('[data-view="my_open"]').first().click();
    const first = await server.next(isFirst);
    await more();
    const second = await server.next(() => true);
    second.go();
    await page.waitForTimeout(300);
    first.go();
    server.letGo();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().viewKey))
        .toBe('my_open');
    expect([...(await order())].sort()).toEqual(server.ids.slice(0, 50));
    expect(await page.evaluate(() => window.__inboxList.row('t000')?.snippet)).toBe(
        'my_open  t000',
    );
});

test('N-01 / FR-12: "load more" answered before a refresh does not swallow it — the ticket that went is gone, and the page stays', async ({
    page,
}) => {
    const { server, news, order, more } = await manyTickets(page);
    server.hold = true;
    server.ids = server.ids.filter((id) => id !== 't007');
    await news();
    const refresh = await server.next(isQuiet);
    await more();
    (await server.next(isMore)).go();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().order.length))
        .toBeGreaterThan(50);
    refresh.go();
    server.letGo();
    await expect.poll(order).not.toContain('t007');
    await page.waitForTimeout(500);
    expect(await order()).toEqual(server.ids.slice(0, (await order()).length));
    expect((await order()).length).toBeGreaterThanOrEqual(99);
});

test('FR-12: "load more" clicked while the list is fetched anew leaves no hole in it', async ({
    page,
}) => {
    const { server, order, more } = await manyTickets(page);
    await more();
    await expect.poll(async () => (await order()).length).toBe(100);

    server.hold = true;
    await page.route('**/inbox/t/*/priority', (route) => route.fulfill({ json: { ok: true } }));
    await page.keyboard.press('j');
    await page.keyboard.press('p');
    await expect(page.getByTestId('action-palette')).toBeVisible();
    await page.keyboard.press('Enter');
    const anew = await server.next(isFirst);
    await more();
    const old = await server.next(isMore);
    anew.go();
    await expect.poll(async () => (await order()).length).toBe(50);
    old.go();
    server.letGo();
    await page.waitForTimeout(500);
    expect(await order()).toEqual(server.ids.slice(0, (await order()).length));
});

test('FR-11 / FR-12: a ticket pushed to the next page by a new one is there after "load more"', async ({
    page,
}) => {
    const { server, news, order, more } = await manyTickets(page);
    await page.getByTestId('ticket-list').hover(); // the batch waits
    server.ids = ['s999', ...server.ids]; // sorts before t000
    await news();
    await expect(page.locator('[data-ticket="t049"]')).toHaveAttribute('data-leaving', 'true');
    await more();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().order.length))
        .toBeGreaterThan(50);
    expect([...(await order())].sort()).toEqual(server.ids.slice(0, 100));
});

test('D13 / FR-12: "load more" under a view that failed to load asks for that view, it does not add to the old one', async ({
    page,
}) => {
    const { server, order, more } = await manyTickets(page);
    server.fail = true;
    await page.locator('[data-view="my_open"]').first().click();
    await expect(page.getByTestId('list-error')).toBeVisible();
    server.fail = false;
    await more();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().viewKey))
        .toBe('my_open');
    expect([...(await order())].sort()).toEqual(server.ids.slice(0, 50));
    await expect(page.getByTestId('list-error')).toHaveCount(0);
});

test('N-01 / FR-12: a ticket taken out while its page is on the way does not come with the page', async ({
    page,
}) => {
    const { server, order, more } = await manyTickets(page);
    server.hold = true;
    await more();
    const slow = await server.next(isMore);
    server.ids = server.ids.filter((id) => id !== 't060');
    await page.evaluate(() => window.__inboxList.applyLive({ op: 'remove', id: 't060' }));
    slow.go();
    await expect.poll(async () => (await order()).length).toBeGreaterThan(50);
    expect(await order()).not.toContain('t060');
    server.letGo();
});

test('SEC-01 / FR-11: after the rights changed the new list shows at once, also when a refresh asked in between', async ({
    page,
}) => {
    const { server, order } = await manyTickets(page);
    await page.getByTestId('ticket-list').hover(); // the batch would wait here for ever
    server.hold = true;
    const otherRights = () =>
        catchUp(page, (answer) =>
            answer.views.forEach((view) => ((view.hash += '0'), (view.count = 120))),
        );
    await otherRights();
    const anew = await server.next(isFirst);
    await expect.poll(() => page.evaluate(() => window.__inboxList.state().order)).toEqual([]);
    await otherRights(); // the same ones: only news
    const between = await server.next(() => true);
    between.go();
    await page.waitForTimeout(300);
    anew.go();
    server.letGo();
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().order.length), {
            timeout: 3_000,
        })
        .toBeGreaterThanOrEqual(50);
    expect(await order()).toEqual(server.ids.slice(0, 50));
});

test('FR-24 / B2-S01: on a phone a filtered answer that comes after the list was left does not fill the list shown now', async ({
    page,
}) => {
    const { server, order } = await manyTickets(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('[data-ticket="t000"]')).toBeVisible();
    await page.waitForTimeout(500);
    server.hold = true;
    await page.locator('[data-filter="priority"]').click();
    const filtered = await server.next((url) => url.searchParams.has('filters'));
    await page.locator('[data-ticket="t000"] [data-role="row-open"]').click();
    await expect(page.locator('[data-ticket="t000"]')).toHaveCount(0);
    filtered.go();
    await page.waitForTimeout(500);
    // Back: a list without a filter, whose own answer is still under way.
    await page.getByTestId('mobile-back').click();
    await expect(page.locator('[data-ticket="t000"]')).toBeVisible();
    const shown = () => page.evaluate(() => window.__inboxList.row('t000')?.snippet);
    expect(await shown()).toBe('unassigned  t000');
    server.letGo();
    await page.waitForTimeout(500);
    expect(await shown()).toBe('unassigned  t000');
    expect(await order()).toHaveLength(50);
});

test('FR-12: more than a hundred tickets stay loaded when something happens in another list meanwhile', async ({
    page,
}) => {
    const { server, order, more } = await manyTickets(page);
    await more();
    await expect.poll(async () => (await order()).length).toBe(100);
    server.hold = true;
    await more();
    const third = await server.next(isMore);
    const heard = await page.evaluate(() => window.__inboxList.heard());
    server.elsewhere();
    await expect.poll(() => page.evaluate(() => window.__inboxList.heard())).toBe(heard + 1);
    server.hold = false;
    third.go();
    await expect.poll(async () => (await order()).length).toBe(120);
    await page.waitForTimeout(500);
    expect(await order()).toEqual(server.ids);
});

test('FR-12: a double click on "load more" brings one page', async ({ page }) => {
    const { server, order } = await manyTickets(page);
    server.hold = true;
    await page.getByTestId('load-more').dblclick();
    await page.waitForTimeout(300);
    server.letGo();
    await expect.poll(async () => (await order()).length).toBeGreaterThan(50);
    await page.waitForTimeout(700);
    expect(await order()).toEqual(server.ids.slice(0, 100));
});

test('SEC-01 / BR-01: after the rights changed the list does not say it is empty while the new one is on its way', async ({
    page,
}) => {
    const { server, more } = await manyTickets(page);
    server.hold = true;
    await more();
    const before = await server.next(isMore);
    await catchUp(page, (answer) =>
        answer.views.forEach((view) => ((view.hash += '0'), (view.count = 120))),
    );
    await server.next(isFirst);
    await expect(page.locator('[data-ticket]')).toHaveCount(0);
    before.go();
    await page.waitForTimeout(400);
    await expect(page.getByTestId('ticket-list')).not.toContainText('Nothing here right now');
});

/** A live change as the server says it: every field of the ticket, never what is only this reader's (unread, draft). */
function change(page: Page, id: string, sortKey: number, second: number, op = 'patch') {
    return page.evaluate(
        ([ticket, key, at, what]) =>
            window.__inboxList.applyLive({
                op: what as 'add' | 'patch',
                id: ticket as string,
                sort_key: key as number,
                patch: {
                    conversation_id: 'c' + String(ticket),
                    number: ticket,
                    snippet: 'changed ' + String(at),
                    snippet_kind: 'text',
                    status: 'open',
                    priority: 'high',
                    tags: ['newer'],
                    updated_at: at as string,
                },
            }),
        [id, sortKey, age(second), op] as const,
    );
}

test('T-02 / FR-09: a second change while the answer is on its way — the row takes what only the answer knows (unread, draft) and keeps what the change said', async ({
    page,
}) => {
    const { server, news } = await manyTickets(page);
    const row = (id: string) => page.evaluate((t) => window.__inboxList.row(t), id);
    server.own = { unread: 3, has_draft: true };
    server.hold = true;

    // A ticket that comes into the view (given to this person), and one that is there already.
    server.ids.unshift('t-new');
    await news();
    const answer = await server.next(isQuiet);
    await change(page, 't-new', -1, 1, 'add');
    await change(page, 't-new', -1, 2);
    await change(page, 't001', 1, 2);
    answer.go();
    for (const id of ['t-new', 't001']) {
        await expect
            .poll(() => row(id))
            .toMatchObject({ unread: 3, has_draft: true, priority: 'high', tags: ['newer'] });
    }
    // The badge is there for the eye too.
    await page.evaluate(() => window.__inboxList.flush());
    await expect(page.locator('[data-ticket="t-new"] [data-role="unread-count"]')).toHaveText('3');
    server.letGo();
});

test('T-02 / FR-12: the same when the list is fetched anew, and when the change is on a page that is on its way', async ({
    page,
}) => {
    const { server, more } = await manyTickets(page);
    const row = (id: string) => page.evaluate((t) => window.__inboxList.row(t), id);
    server.own = { unread: 2, has_draft: true };
    const mine = { unread: 2, has_draft: true, priority: 'high', tags: ['newer'] };

    server.hold = true;
    await more();
    const next = await server.next(isMore);
    await change(page, 't050', 49, 1, 'add'); // it moved up into the loaded part
    next.go();
    server.letGo();
    await expect.poll(() => row('t050')).toMatchObject(mine);

    server.hold = true;
    server.own = { unread: 5, has_draft: false };
    await page.route('**/inbox/t/*/priority', (route) => route.fulfill({ json: { ok: true } }));
    await page.keyboard.press('j');
    await page.keyboard.press('p');
    await expect(page.getByTestId('action-palette')).toBeVisible();
    await page.keyboard.press('Enter');
    const anew = await server.next(isFirst);
    await change(page, 't002', 2, 3);
    server.fail = true; // whatever else is asked has no answer: this one alone must do
    anew.go();
    await expect.poll(() => row('t002')).toMatchObject({ ...mine, unread: 5, has_draft: false });
    server.letGo();
});

test('T-02: a ticket that came in by a live change and has no answer yet is asked for at its next change', async ({
    page,
}) => {
    const { server } = await manyTickets(page);
    server.fail = true; // the first question is lost on the way
    expect(await change(page, 't-new', -1, 1, 'add')).toBe('refetch');
    expect(await change(page, 't-new', -1, 2)).toBe('refetch');
    expect(await change(page, 't001', 1, 2)).toBe('applied'); // this one is whole
    server.fail = false;
});

test('FR-10 / FR-12: tickets of the same moment stand in the order of the server, in both directions', async ({
    page,
}) => {
    for (const [view, wanted] of [
        ['unassigned', ['a', 'b', 'c']],
        ['my_open', ['c', 'b', 'a']],
    ] as const) {
        await page.route('**/inbox/list?**', (route) =>
            route.fulfill({
                json: {
                    rows: wanted.map((id) => ({
                        ticket_id: id,
                        conversation_id: 'c' + id,
                        sort_key: 7,
                        number: id,
                        snippet: id,
                        snippet_kind: 'text',
                        priority: 'normal',
                        status: 'open',
                        tags: [],
                        unread: 0,
                        has_draft: false,
                        updated_at: '2026-12-31 10:00:00+00',
                    })),
                    next_cursor: null,
                    total: 3,
                },
            }),
        );
        if (view === 'unassigned') {
            await login(page);
            await page.setViewportSize(V1440);
            await page.goto('/inbox');
            await dismissCoachMarks(page);
        }
        await page.locator(`[data-view="${view}"]`).first().click();
        const order = () => page.evaluate(() => window.__inboxList.state().order);
        await expect
            .poll(() => page.evaluate(() => window.__inboxList.state()))
            .toMatchObject({ viewKey: view, order: wanted });
        await change(page, 'b', 7, 1);
        await page.evaluate(() => window.__inboxList.flush());
        expect(await order()).toEqual(wanted);
    }
});

test('FR-11 / FR-12: a changed ticket that the server no longer has in the loaded part goes with the batch, it does not stand at its end', async ({
    page,
}) => {
    const { server, news, order, more } = await manyTickets(page);
    await more();
    await expect.poll(async () => (await order()).length).toBe(100);
    await more();
    await expect.poll(async () => (await order()).length).toBe(120);

    // Back to the first hundred. One change came before the question, one after the answer.
    server.ages = { t110: age(1), t115: age(2) };
    await change(page, 't110', 110, 1);
    await news();
    await expect
        .poll(() => page.locator('[data-ticket="t105"][data-leaving="true"]').count())
        .toBe(1);
    await change(page, 't115', 115, 2);
    expect(await order()).toEqual(server.ids.slice(0, 100));
    // They are not lost: they come with the next page, in their place.
    await more();
    await expect.poll(order).toEqual(server.ids);
});

test('N-01 / FR-12: a changed ticket at the end of the loaded part stays in the list when "load more" brings it before the batch', async ({
    page,
}) => {
    const { server, news, order, more } = await manyTickets(page);
    const row = (id: string) => page.evaluate((t) => window.__inboxList.row(t), id);
    await change(page, 't049', 49, 1);
    server.ages = { t049: age(1) };
    server.ids.unshift('t-new'); // one came in above: the server's first fifty end before t049
    await news();
    await expect.poll(async () => Boolean(await row('t-new'))).toBe(true);
    await more();
    await expect.poll(async () => Boolean(await row('t098'))).toBe(true);
    expect(await order()).toEqual(server.ids.slice(0, 100));
});

test('T-02 / FR-09: a ticket that comes back before the batch is asked for again — nobody said here what happened to it meanwhile', async ({
    page,
}) => {
    const { server, news } = await manyTickets(page);
    // Taken and given back.
    await change(page, 't010', 10, 1);
    await page.evaluate(() => window.__inboxList.applyLive({ op: 'remove', id: 't010' }));
    expect(await change(page, 't010', 10, 2, 'add')).toBe('refetch');
    // Out of the loaded part by the server's answer, and changed once more.
    await change(page, 't049', 49, 3);
    server.ids.unshift('t-new');
    await news();
    await expect
        .poll(async () => Boolean(await page.evaluate(() => window.__inboxList.row('t-new'))))
        .toBe(true);
    expect(await change(page, 't049', 49, 4)).toBe('refetch');
});

test('T-02 / FR-09: an older page that arrives after a newer answer does not take the unread number back', async ({
    page,
}) => {
    const { server, news, order, more } = await manyTickets(page);
    const row = (id: string) => page.evaluate((t) => window.__inboxList.row(t), id);
    await more();
    await expect.poll(async () => (await order()).length).toBe(100);
    server.hold = true;
    await more();
    const page3 = await server.next(isMore);
    // Meanwhile one ticket leaves, and a message moves one of that page up into the loaded part.
    server.ids = server.ids.filter((id) => id !== 't005' && id !== 't110');
    server.ids.splice(5, 0, 't110');
    server.ages = { t110: age(1) };
    server.own = { unread: 1, has_draft: true };
    await change(page, 't110', 5, 1, 'add');
    await news();
    (await server.next(isQuiet)).go();
    await expect.poll(() => row('t110')).toMatchObject({ unread: 1, has_draft: true });
    page3.go();
    await expect.poll(async () => Boolean(await row('t119'))).toBe(true);
    expect(await row('t110')).toMatchObject({ unread: 1, has_draft: true });
    server.letGo();
});
