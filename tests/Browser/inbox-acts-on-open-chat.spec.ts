import { execFileSync } from 'node:child_process';
import { expect, test, type Page, type Route } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 07 US-01, FR-23, FR-31 (D1 of 2026-08-13): the page works on the chat that is open. However a chat was
 * opened — a row, the keyboard, the bell, the search, the banner of a merged ticket — the keys, the ⌘K text,
 * the ticket panel and the Copilot tab belong to it. A row lit by J/K and not opened stays the keys' target.
 *
 * The action doors answer from here and only record what was asked, so no scene changes. The Copilot doors
 * answer from here too: what is tested is where an answer lands, not what the AI says.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
// Open tickets of the agent, each in a chat of its own (InboxBrowserSeeder).
const A = 4820;
const B = 4801;
const C = 4832;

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

const scenes: Record<number, { ticket: string; conversation: string }> = {};
const scene = (number: number) => scenes[number] ?? { ticket: '', conversation: '' };

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    const out = artisan(
        'tinker',
        '--execute',
        `use Illuminate\\Support\\Facades\\DB;
foreach (DB::connection('pgsql_platform')->table('tickets')->whereIn('number', [${A}, ${B}, ${C}])->get(['id', 'number', 'conversation_id']) as $row) {
    echo 'scene='.$row->number.'='.$row->id.'='.$row->conversation_id.PHP_EOL;
}`,
    );
    for (const line of out.split('\n')) {
        const [mark, number, ticket, conversation] = line.trim().split('=');
        if (mark === 'scene' && ticket && conversation) {
            scenes[Number(number)] = { ticket, conversation };
        }
    }
    expect(Object.keys(scenes)).toHaveLength(3);
});

/** The action doors asked so far, in order. */
let asked: string[] = [];

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

test.beforeEach(async ({ page }) => {
    artisan('auth:session-inspect', 'clear-throttle');
    asked = [];
    await page.route(
        /\/inbox\/(t|thread)\/[^/]+\/(claim|assign|priority|tags\/add|tags\/remove|transition|subject)$/,
        async (route: Route) => {
            asked.push(new URL(route.request().url()).pathname);
            await route.fulfill({ json: { ok: true } });
        },
    );
    await page.route('**/inbox/tags/suggest?*', (route) =>
        route.fulfill({ json: { tags: ['fixture-tag'] } }),
    );
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect(rowOf(page, A)).toBeVisible();
});

const rowOf = (page: Page, number: number) =>
    page.locator('[data-ticket]', { hasText: `#${number}` });
const panelNumber = (page: Page) => page.getByTestId('ticket-panel-number');

const openRow = (page: Page, number: number) =>
    rowOf(page, number).locator('[data-role="row-open"]').click();

async function byMouse(page: Page, number: number): Promise<void> {
    await openRow(page, number);
    await expect(panelNumber(page)).toHaveText(`#${number}`);
}

/** J until this row is lit; nothing is opened. */
async function lightByKeys(page: Page, number: number): Promise<void> {
    await page.keyboard.press('Escape');
    for (let step = 0; step < 60; step++) {
        const lit = await page.evaluate(() => window.__inboxList.state().activeId);
        if (lit === scene(number).ticket) return;
        await page.keyboard.press('j');
    }
    throw new Error(`#${number} was never lit`);
}

/** The first bell row that is about a ticket, made to be about this one. */
async function byBell(page: Page, number: number): Promise<void> {
    await page.route('**/inbox/notifications', async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as {
            notifications: { ticket_id: string | null; conversation_id: string | null }[];
        };
        for (const row of body.notifications) {
            if (row.ticket_id !== null) {
                row.ticket_id = scene(number).ticket;
                row.conversation_id = scene(number).conversation;
            }
        }
        await route.fulfill({ response, json: body });
    });
    await page.getByTestId('notification-bell').click();
    await page.locator('[data-bell-row="notify.inbox.assignment"]').first().click();
}

async function search(page: Page, words: string): Promise<void> {
    await page.keyboard.press('ControlOrMeta+k');
    await page.getByTestId('palette-input').fill(words);
}

/** I, P, T, S, E: every key that acts on one ticket goes to this one. */
async function keysActOn(page: Page, number: number): Promise<void> {
    const { ticket, conversation } = scene(number);
    const pick = page.getByTestId('action-palette-item').first();
    asked = [];
    await page.keyboard.press('i');
    await expect.poll(() => asked).toEqual([`/inbox/t/${ticket}/claim`]);
    await page.keyboard.press('p');
    await pick.click();
    await expect.poll(() => asked.slice(1)).toEqual([`/inbox/t/${ticket}/priority`]);
    await page.keyboard.press('t');
    await pick.click();
    await expect.poll(() => asked.slice(2)).toEqual([`/inbox/t/${ticket}/tags/add`]);
    await page.keyboard.press('s');
    await pick.click();
    await expect.poll(() => asked.slice(3)).toEqual([`/inbox/thread/${conversation}/transition`]);
    await page.keyboard.press('e');
    await expect.poll(() => asked.slice(4)).toEqual([`/inbox/thread/${conversation}/transition`]);
}

test('the mouse after the keyboard: J and O open one chat, a click opens another — the keys go to the one on the screen', async ({
    page,
}) => {
    await lightByKeys(page, A);
    await page.keyboard.press('o');
    await expect(panelNumber(page)).toHaveText(`#${A}`);
    await byMouse(page, C);
    await keysActOn(page, C);
});

test('the bell after the mouse: the keys go to the chat the bell opened', async ({ page }) => {
    await byMouse(page, A);
    await byBell(page, B);
    await expect(panelNumber(page)).toHaveText(`#${B}`);
    await keysActOn(page, B);
});

test('a ticket found in the search: the keys go to it', async ({ page }) => {
    await byMouse(page, A);
    await search(page, 'withdrawal');
    await page.locator('[data-role="search-ticket"]', { hasText: `#${B}` }).click();
    await expect(panelNumber(page)).toHaveText(`#${B}`);
    await keysActOn(page, B);
});

test('a message found in the search: the keys go to its chat, and the bell then opens the next chat whole', async ({
    page,
}) => {
    await byMouse(page, C);
    await search(page, 'receipt');
    await page.locator('[data-role="search-message"]').first().click();
    await expect(page.locator('[data-search-highlight="1"]')).toBeVisible();
    await expect(panelNumber(page)).toHaveText(`#${A}`);
    await keysActOn(page, A);

    await byBell(page, B);
    await expect(panelNumber(page)).toHaveText(`#${B}`);
    await expect(page.getByTestId('thread-scope-lost')).toHaveCount(0);
    await expect(page.locator('[data-search-highlight="1"]')).toHaveCount(0);
    await expect(page.getByTestId('composer')).toBeVisible();
});

test('the banner of a merged ticket: the keys go to the ticket it leads to', async ({ page }) => {
    // The chat of A answers as merged into B.
    await page.route(
        (url) => url.pathname === `/inbox/thread/${scene(A).conversation}`,
        async (route) => {
            const response = await route.fetch();
            const body = (await response.json()) as { tickets: Record<string, unknown>[] };
            for (const ticket of body.tickets) {
                Object.assign(ticket, {
                    merged_into: scene(B).ticket,
                    merged_into_number: B,
                    final_survivor_id: scene(B).ticket,
                    final_survivor_number: B,
                    final_survivor_conversation_id: scene(B).conversation,
                });
            }
            await route.fulfill({ response, json: body });
        },
    );
    await byMouse(page, A);
    await page.getByTestId('merged-open-survivor').click();
    await expect(panelNumber(page)).toHaveText(`#${B}`);
    await keysActOn(page, B);
});

test('a row that leaves the list while its action window is open: the choice still goes to its ticket', async ({
    page,
}) => {
    await byMouse(page, C);
    await lightByKeys(page, A);
    await page.keyboard.press('p');
    await expect(page.getByTestId('action-palette')).toBeVisible();
    await page.evaluate((id) => {
        window.__inboxList.applyDelta({ op: 'remove', id });
        window.__inboxList.flush();
    }, scene(A).ticket);
    await expect
        .poll(() => page.evaluate(() => window.__inboxList.state().activeId))
        .not.toBe(scene(A).ticket);
    await page.getByTestId('action-palette-item').first().click();
    await expect.poll(() => asked).toEqual([`/inbox/t/${scene(A).ticket}/priority`]);
});

test('US-01: a row lit by J/K and not opened is the target of the keys, beside an open chat', async ({
    page,
}) => {
    await byMouse(page, C);
    await lightByKeys(page, A);
    await expect(panelNumber(page)).toHaveText(`#${C}`);
    await keysActOn(page, A);
});

test('FR-31: the light and the keyboard go together: click one row, then J and O - the keys act on the row that is lit and open', async ({
    page,
}) => {
    await byMouse(page, A);
    // As the agent plays it: no Escape first, the clicked row still has the keyboard.
    await page.keyboard.press('j');
    const lit = await page.evaluate(() => window.__inboxList.state().activeId);
    expect(lit).not.toBe(scene(A).ticket);
    const row = page.locator(`[data-ticket="${lit}"]`);
    await expect(row).toBeFocused();

    await page.keyboard.press('x');
    await expect(row).toHaveAttribute('aria-selected', 'true');
    await expect(rowOf(page, A)).toHaveAttribute('aria-selected', 'false');
    await page.keyboard.press('x');

    const opened = page.waitForRequest((request) =>
        /^\/inbox\/thread\/[^/]+$/.test(new URL(request.url()).pathname),
    );
    await page.keyboard.press('o');
    const conversation = new URL((await opened).url()).pathname.split('/').pop();
    expect(conversation).not.toBe(scene(A).conversation);
    await expect(row).toHaveAttribute('data-active', 'true');
    await page.keyboard.press('e');
    await expect.poll(() => asked).toEqual([`/inbox/thread/${conversation}/transition`]);

    // … and Enter, from the row the keyboard is on now.
    await page.keyboard.press('k');
    await page.keyboard.press('Enter');
    await expect(panelNumber(page)).toHaveText(`#${A}`);
    await expect(rowOf(page, A)).toHaveAttribute('data-active', 'true');
});

test('§13: a window that closes gives the keyboard back to the row it came from, also when no row is lit', async ({
    page,
}) => {
    await byMouse(page, A);
    const keyboardInRow = () =>
        expect
            .poll(() =>
                page.evaluate(
                    () =>
                        document.activeElement
                            ?.closest('[data-ticket]')
                            ?.getAttribute('data-ticket') ?? '',
                ),
            )
            .toBe(scene(A).ticket);
    for (const [key, name] of [
        ['p', 'action-palette'],
        ['t', 'action-palette'],
        ['a', 'action-palette'],
        ['s', 'action-palette'],
        ['?', 'shortcut-overlay'],
    ] as const) {
        await rowOf(page, A).focus();
        await page.keyboard.press('Escape'); // the light goes out, the keyboard stays in the row
        await expect
            .poll(() => page.evaluate(() => window.__inboxList.state().activeId))
            .toBeNull();
        await page.keyboard.press(key);
        await expect(page.getByTestId(name)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByTestId(name)).toHaveCount(0);
        await keyboardInRow();
    }
});

test('FR-31: a live change or J/K never takes the keyboard out of the reply box', async ({
    page,
}) => {
    await byMouse(page, A);
    await page.getByTestId('notification-bell').focus();
    await page.keyboard.press('j');
    await expect(page.getByTestId('notification-bell')).toBeFocused();
});

for (const [name, key, id] of [
    ['priority window', 'p', 'action-palette'],
    ['shortcut help', '?', 'shortcut-overlay'],
] as const) {
    test(`§13: closing the ${name} does not light the row the agent has left`, async ({ page }) => {
        await byMouse(page, A);
        await page.keyboard.press(key);
        const window = page.getByTestId(id);
        await expect(window).toBeVisible();
        // The search opens - and not behind the other window.
        await search(page, String(B));
        await expect(window).toHaveCount(0);
        await page.locator('[data-role="search-ticket"]', { hasText: `#${B}` }).click();
        await expect(panelNumber(page)).toHaveText(`#${B}`);
        await expect(rowOf(page, B)).toHaveAttribute('data-active', 'true');
        await expect(rowOf(page, A)).not.toHaveAttribute('data-active', 'true');
        await keysActOn(page, B);
    });

    test(`§13: closing the ${name} leaves the light on the row that J has lit`, async ({
        page,
    }) => {
        await byMouse(page, A);
        await rowOf(page, A).focus();
        await page.keyboard.press('j');
        const lit = await page.evaluate(() => window.__inboxList.state().activeId);
        expect(lit).not.toBe(scene(A).ticket);
        await page.keyboard.press(key);
        await expect(page.getByTestId(id)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.getByTestId(id)).toHaveCount(0);
        expect(await page.evaluate(() => window.__inboxList.state().activeId)).toBe(lit);
        await page.keyboard.press('i');
        await expect.poll(() => asked).toEqual([`/inbox/t/${lit}/claim`]);
    });
}

test('⌘K: "Resolve ticket" comes in above the chosen line when the chat has loaded - Enter does what was chosen', async ({
    page,
}) => {
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => (release = resolve));
    await page.route(`**/inbox/thread/${scene(A).conversation}`, async (route) => {
        await held;
        await route.fallback();
    });
    await openRow(page, A);
    await page.keyboard.press('ControlOrMeta+k');
    const palette = page.getByTestId('command-palette');
    await expect(palette.locator('[data-action="toggle-density"]')).toBeVisible();
    await expect(palette.locator('[data-action="resolve-active"]')).toHaveCount(0);
    release();
    await expect(palette.locator('[data-action="resolve-active"]')).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(palette).toHaveCount(0);
    await page.waitForTimeout(500);
    expect(asked).toEqual([]);
});

test('⌘K names the ticket of the open chat, and none while that chat is still loading', async ({
    page,
}) => {
    await byMouse(page, A);
    let release = (): void => undefined;
    const released = new Promise<void>((resolve) => (release = resolve));
    await page.route(
        (url) => url.pathname === `/inbox/thread/${scene(B).conversation}`,
        async (route) => {
            await released;
            await route.continue();
        },
    );
    await byBell(page, B);
    await page.keyboard.press('ControlOrMeta+k');
    const actions = page.getByTestId('palette-actions');
    await expect(actions).toBeVisible();
    await expect(actions).not.toContainText('Resolve ticket');
    release();
    await expect(actions).toContainText(`Resolve ticket #${B}`);
    await actions.getByText(`Resolve ticket #${B}`).click();
    await expect.poll(() => asked).toEqual([`/inbox/thread/${scene(B).conversation}/transition`]);
});

test('the ticket panel starts new for every ticket: no open subject, no half-typed tag, no busy button, no refusal of the ticket before', async ({
    page,
}) => {
    await byMouse(page, A);
    await page.getByTestId('panel-tag-input').fill('half-typed');
    await page.getByTestId('panel-subject-edit').click();
    await page.getByTestId('panel-subject-input').fill('A subject for the first ticket');
    // Its save is still on the way, and will be refused, when the next chat is opened.
    let release = (): void => undefined;
    const released = new Promise<void>((resolve) => (release = resolve));
    const saveOfA = `/inbox/t/${scene(A).ticket}/subject`;
    await page.route(`**${saveOfA}`, async (route) => {
        await released;
        await route.fulfill({ status: 422, json: { detail: 'refused for the first ticket' } });
    });
    const onItsWay = page.waitForRequest(`**${saveOfA}`);
    await page.getByTestId('panel-subject-save').click();
    await onItsWay;

    await byMouse(page, C);
    await expect(page.getByTestId('panel-subject-input')).toHaveCount(0);
    await expect(page.getByTestId('panel-tag-input')).toHaveValue('');
    const answered = page.waitForResponse(`**${saveOfA}`);
    release();
    await answered;
    await page.getByTestId('panel-subject-edit').click();
    await expect(page.getByTestId('panel-subject-save')).toBeEnabled();
    await expect(page.getByTestId('panel-refusal')).toHaveCount(0);
});

/**
 * The Copilot doors. The first chat's draft and insert wait, and its panel too when asked; the next chat's
 * panel answers at once.
 */
async function copilotDoors(page: Page, holdPanel = false) {
    const held: Record<string, () => void> = {};
    const answer = async (route: Route, name: string, json: unknown): Promise<void> => {
        await new Promise<void>((resolve) => (held[name] = resolve));
        await route.fulfill({ json });
    };
    const artifact = {
        artifact_id: '00000000-0000-7000-8000-000000000001',
        kind: 'reply_draft',
        text: 'draft for the first chat',
    };
    await page.route(/\/inbox\/ai\/copilot\//, async (route) => {
        const path = new URL(route.request().url()).pathname;
        if (path.endsWith('/panel')) {
            const ofA = path.includes(scene(A).conversation);
            const json = {
                chips: null,
                summary: ofA ? 'summary of the first chat' : 'summary of the next chat',
                summary_state: 'fresh',
                kb: [],
                similar_tickets: [],
                notices: [],
                macros: { seam: '', items: [] },
            };
            return ofA && holdPanel ? answer(route, 'panel', json) : route.fulfill({ json });
        }
        if (path.endsWith('/switch')) return route.fulfill({ json: { off: false } });
        if (path.endsWith('/draft')) return route.fulfill({ json: { request_id: 'r1' } });
        if (path.includes('/requests/')) {
            return answer(route, 'draft', { ...artifact, state: 'artifact', confidence: 0.9 });
        }
        return answer(route, 'insert', artifact);
    });

    return {
        waiting: (name: string) => expect.poll(() => name in held).toBe(true),
        /** Lets a waiting answer go, and gives the page the time to take it. */
        letGo: async (name: string, address: RegExp): Promise<void> => {
            await expect.poll(() => name in held).toBe(true);
            const there = page.waitForResponse((response) => address.test(response.url()));
            held[name]?.();
            await (await there).finished();
            await page.waitForTimeout(300);
        },
    };
}

test('the Copilot tab: a summary of the chat before that comes late does not replace the one of the open chat', async ({
    page,
}) => {
    const doors = await copilotDoors(page, true);
    await byMouse(page, A);
    await page.getByTestId('tab-copilot').click();
    await doors.waiting('panel');
    await openRow(page, C);
    await expect(page.getByTestId('copilot-summary')).toContainText('summary of the next chat');
    await doors.letGo('panel', /\/panel$/);
    await expect(page.getByTestId('copilot-summary')).toContainText('summary of the next chat');
});

test('the Copilot tab: a draft for the chat before that comes late is not shown in the open chat', async ({
    page,
}) => {
    const doors = await copilotDoors(page);
    await byMouse(page, A);
    await page.getByTestId('tab-copilot').click();
    await page.getByTestId('copilot-regenerate').click();
    await doors.waiting('draft');
    await openRow(page, C);
    await expect(page.getByTestId('copilot-summary')).toContainText('summary of the next chat');
    await doors.letGo('draft', /\/requests\//);
    await expect(page.getByTestId('copilot-tab')).not.toContainText('draft for the first chat');
    await expect(page.getByTestId('copilot-regenerate')).toBeEnabled();
});

test('the Copilot tab: an insert for the chat before that comes late does not go into the reply box of the open chat', async ({
    page,
}) => {
    const doors = await copilotDoors(page);
    await byMouse(page, A);
    await page.getByTestId('tab-copilot').click();
    await page.getByTestId('copilot-regenerate').click();
    await doors.letGo('draft', /\/requests\//);
    await expect(page.getByTestId('card-text')).toHaveText('draft for the first chat');
    await page.getByTestId('copilot-insert').click();
    await doors.waiting('insert');
    await openRow(page, B); // a chat with a reply box
    await expect(page.getByTestId('copilot-summary')).toContainText('summary of the next chat');
    await expect(page.getByTestId('composer-input')).toBeVisible();
    await doors.letGo('insert', /\/insert$/);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
});
