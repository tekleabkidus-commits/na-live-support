// Doc 07 FR-04 / FR-29 / T-02 / T-03 / T-07 / SEC-01 — the inbox updates BY ITSELF.
//
// Real browsers, the real WebSocket server, the real workers. Nothing here reloads a page,
// clicks to refresh or drives a scripted hook: a customer writes (through the same inbound
// job a Telegram message takes), a colleague acts, and the OTHER screens must change.
import { execFileSync } from 'node:child_process';
import { type Browser, expect, type Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

const PASSWORD = 'browser-fixture-password';
const COMPANY = 'Fixture Live A';
const OTHER_COMPANY = 'Fixture Live B';
const RUN = Date.now();
// A new ticket waits for the list's 5 s batch (FR-11), behind the relay and the projector.
const ARRIVES = { timeout: 20_000 };

type Live = {
    status: string;
    connected: boolean;
    channels: string[];
    refused: string[];
} | null;

declare global {
    interface Window {
        __inboxLive: () => Live;
    }
}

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

/** PHP in the company's own context, through the platform's own doors. */
function inCompany(company: string, code: string): string {
    return artisan(
        'tinker',
        '--execute',
        `use Illuminate\\Support\\Facades\\DB;
$t = (string) DB::connection('pgsql_platform')->table('tenants')->where('name','${company}')->value('id');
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
 * Customers write, each in their own chat, all in one go: the job a Telegram message takes,
 * then — for a chat without an open ticket — CreateTicket, the door the AI's handover uses
 * (the AI itself is never called from a test).
 */
function customersWrite(messages: { chat: number; text: string }[], company = COMPANY): void {
    const jobs = messages.map(({ chat, text }) => {
        const id = RUN * 100 + ++sequence;
        return `dispatch_sync(new App\\Jobs\\Conversations\\NormalizeInbound('telegram', 'fixture_live_bot', ['update_id' => ${id}, 'message' => ['message_id' => ${id}, 'date' => ${Math.floor(RUN / 1000)}, 'text' => '${text}', 'from' => ['id' => ${chat}, 'first_name' => 'Fixture Player ${chat}'], 'chat' => ['id' => ${chat}, 'type' => 'private']]]));
$inCompany();
$c = App\\Models\\Conversation::query()->where('external_chat_id', '${chat}')->firstOrFail();
if ($c->open_ticket_id === null) { DB::transaction(fn () => app(App\\Domain\\Tickets\\Creation\\CreateTicket::class)->create(new App\\Domain\\Tickets\\Creation\\NewTicket(conversation: $c, source: App\\Domain\\Tickets\\Creation\\TicketSource::AiHandoff))); }`;
    });
    inCompany(company, jobs.join('\n'));
}
let chats = 0;
const newChat = (): number => (RUN % 1_000_000_000) * 10 + ++chats;

const email = (name: string): string => `live-${name}-fixture@fixture.example`;

/** One person at one computer: their own browser profile. */
async function signIn(browser: Browser, name: string): Promise<Page> {
    artisan('auth:session-inspect', 'clear-throttle');
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    await page.goto('/login');
    await page.locator('#login-email').fill(email(name));
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await openInbox(page);
    return page;
}

async function openInbox(page: Page): Promise<void> {
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await listening(page);
    await page.locator('[data-view="unassigned"]').first().click();
}

const live = (page: Page): Promise<Live> => page.evaluate(() => window.__inboxLive());

async function listening(page: Page): Promise<void> {
    await expect.poll(async () => (await live(page))?.status, { timeout: 15_000 }).toBe('up');
}

async function openThread(page: Page, text: string): Promise<void> {
    await page
        .locator('[data-ticket]', { hasText: text })
        .locator('[data-role="row-open"]')
        .click(ARRIVES);
    await expect(page.locator('[data-message]').first()).toBeVisible();
    // To the conversation, like somebody reading it: under a pointer that rests on the list
    // the rows wait behind "List updated" (FR-11, proven in inbox-live-list.spec.ts).
    await page.locator('[data-message]').last().hover();
    // The thread's own channel, not only the page's.
    await expect
        .poll(async () => (await live(page))?.channels.some((c) => c.includes('.conversation.')))
        .toBe(true);
}

const row = (page: Page, text: string) => page.locator('[data-ticket]', { hasText: text });
const bubble = (page: Page, text: string) => page.locator('[data-message]', { hasText: text });

async function railCount(page: Page): Promise<number> {
    const text = await page.locator('[data-view="unassigned"]').first().innerText();
    return Number(/(\d+)\s*$/.exec(text.trim())?.[1] ?? NaN);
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

/** Everything the WebSocket server sends this page from now on. */
function listenIn(page: Page): string[] {
    const frames: string[] = [];
    page.on('websocket', (socket) =>
        socket.on('framereceived', (frame) => frames.push(String(frame.payload))),
    );
    return frames;
}

/** A connection that says nothing about who it is — an old widget, or a stranger. */
async function namelessConnection(browser: Browser, socketUrl: string): Promise<Page> {
    const page = await (await browser.newContext()).newPage();
    await page.goto('/login');
    await page.evaluate(
        (url) =>
            new Promise<void>((resolve, reject) => {
                const ws = new WebSocket(url);
                (window as unknown as { nameless: WebSocket }).nameless = ws;
                ws.onerror = () => reject(new Error('no connection'));
                ws.onmessage = (message) => {
                    const frame = String(message.data);
                    if (frame.includes('connection_established')) {
                        ws.send(
                            '{"event":"pusher:subscribe","data":{"channel":"fixture-public-channel"}}',
                        );
                    }
                    if (frame.includes('subscription_succeeded')) resolve();
                };
            }),
        socketUrl,
    );
    return page;
}

/**
 * "Your rights changed, ask again" on a person's own channel, and nothing else in it: no word, no id of
 * a customer, a conversation or a ticket. A new try of the close sends it once more.
 */
function onlyAskAgain(frame: string): boolean {
    const { event, channel, data, ...more } = JSON.parse(frame) as Record<string, string>;
    return (
        event === 'access.changed' &&
        /^private-tenant\.[0-9a-f-]{36}\.user\.[0-9a-f-]{36}$/.test(channel ?? '') &&
        data === '{"v":1}' &&
        Object.keys(more).length === 0
    );
}

test.describe.configure({ timeout: 90_000 });

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\RealtimeBrowserSeeder', '--force');
});

test.afterEach(async ({ browser }) => {
    // An answer can still be under way when a test ends; it belongs to no later one.
    const pages = browser.contexts().flatMap((context) => context.pages());
    await Promise.all(pages.map((page) => page.unrouteAll({ behavior: 'ignoreErrors' })));
    await Promise.all(browser.contexts().map((context) => context.close()));
});

test('NFR-02 / T-02: a new ticket, the next message, a reply, a note, a new owner and a new status each reach the other screen — nobody refreshes, and nothing shows twice', async ({
    browser,
}) => {
    const [one, two] = [await signIn(browser, 'one'), await signIn(browser, 'two')];
    const before = await railCount(two);
    const chat = newChat();

    // A NEW TICKET enters Unassigned on both screens, and the count is the server's.
    customersWrite([{ chat, text: `first words ${chat}` }]);
    for (const page of [one, two])
        await expect(row(page, `first words ${chat}`)).toBeVisible(ARRIVES);
    await expect.poll(() => railCount(two), ARRIVES).toBe(before + 1);

    // THE NEXT MESSAGE lands in the open thread, and in the colleague's list.
    await openThread(one, `first words ${chat}`);
    customersWrite([{ chat, text: `second words ${chat}` }]);
    await expect(bubble(one, `second words ${chat}`)).toBeVisible(ARRIVES);
    await expect(row(two, `second words ${chat}`)).toBeVisible(ARRIVES);

    // A REPLY and an internal NOTE show for the colleague who has the same thread open.
    await openThread(two, `second words ${chat}`);
    await one.getByTestId('composer-input').fill(`our answer ${chat}`);
    await one.getByTestId('composer-send').click();
    await expect(bubble(two, `our answer ${chat}`)).toBeVisible(ARRIVES);
    const conversationId = (await live(one))?.channels
        .find((channel) => channel.includes('.conversation.'))
        ?.split('.')
        .pop();
    expect(
        await call(one, 'POST', `/inbox/thread/${conversationId}/note`, {
            body: `careful ${chat}`,
        }),
    ).toBe(201);
    await expect(bubble(two, `careful ${chat}`)).toBeVisible(ARRIVES);

    // Who answers has the ticket: it leaves Unassigned on the other screen by itself, and the
    // open ticket shows its new owner — and then its new status.
    const ticketId = new URL(two.url()).pathname.split('/').pop();
    await expect(two.locator(`[data-ticket="${ticketId}"]`)).toHaveCount(0, ARRIVES);
    await expect(two.getByTestId('ticket-panel')).toContainText('Live One', ARRIVES);
    await expect.poll(() => railCount(two), ARRIVES).toBe(before);
    const pending = two.getByTestId('panel-status-pending');
    await expect(pending).toHaveAttribute('aria-pressed', 'false');
    expect(
        await call(one, 'POST', `/inbox/thread/${conversationId}/transition`, {
            to: 'pending_customer',
            pending_reason: 'awaiting_customer',
        }),
    ).toBe(200);
    await expect(pending).toHaveAttribute('aria-pressed', 'true', ARRIVES);

    // EXACTLY ONCE, each of them, on both screens.
    for (const page of [one, two]) {
        for (const text of ['first words', 'second words', 'our answer', 'careful']) {
            await expect(bubble(page, `${text} ${chat}`)).toHaveCount(1);
        }
    }
});

test('Doc 04 FR-15: a reply that newer ones may pass says so in the open conversation by itself, and after a reload', async ({
    browser,
}) => {
    const page = await signIn(browser, 'one');
    const chat = newChat();
    customersWrite([{ chat, text: `a question ${chat}` }]);
    await openThread(page, `a question ${chat}`);

    // It has failed for eleven minutes and its next try is an hour away. The worker of the lanes does the rest.
    const at = (minutes: number): string => new Date(Date.now() + minutes * 60_000).toISOString();
    inCompany(
        COMPANY,
        `$c = App\\Models\\Conversation::query()->where('external_chat_id', '${chat}')->firstOrFail();
$m = App\\Models\\Message::query()->forceCreate(['conversation_id' => $c->identifier(), 'direction' => 'out', 'author_type' => 'agent', 'kind' => 'text', 'body' => 'a late answer ${chat}', 'delivery_state' => 'failed_retryable', 'delivery_error' => ['reason' => 'network_error', 'attempts' => 5, 'first_failed_at' => '${at(-11)}', 'next_attempt_at' => '${at(60)}']]);
app(App\\Domain\\Conversations\\Outbound\\OutboundLanes::class)->push($c->identifier(), $m->identifier());`,
    );

    const note = bubble(page, `a late answer ${chat}`).locator('[data-role="set-aside"]');
    const words =
        'A stuck message was set aside so newer replies could send; it will keep retrying.';
    await expect(note).toHaveText(words, ARRIVES);

    // A reload opens the inbox without a conversation: open it again.
    await openInbox(page);
    await expect(note).toHaveCount(0);
    await openThread(page, `a question ${chat}`);
    await expect(note).toHaveText(words, ARRIVES);
});

test('T-03: two tickets that arrive together are counted as two', async ({ browser }) => {
    const page = await signIn(browser, 'one');
    const before = await railCount(page);
    const pair = [newChat(), newChat()];

    customersWrite(pair.map((chat) => ({ chat, text: `together ${chat}` })));

    await expect.poll(() => railCount(page), ARRIVES).toBe(before + 2);
    for (const chat of pair) await expect(row(page, `together ${chat}`)).toBeVisible(ARRIVES);
    await expect(page.getByTestId('list-total')).toContainText(String(before + 2));
});

test('FR-29 / T-07 / EC-08: the connection is lost, the pill says so, and after the return nothing is missing and nothing is double', async ({
    browser,
}) => {
    const page = await signIn(browser, 'one');
    const chat = newChat();
    customersWrite([{ chat, text: `before the cut ${chat}` }]);
    await openThread(page, `before the cut ${chat}`);
    const before = await railCount(page);

    // The SERVER drops the connection; the page's network is fine.
    const syncs: number[] = [];
    page.on('request', (request) => {
        if (request.url().includes('/inbox/sync')) syncs.push(Date.now());
    });
    inCompany(
        COMPANY,
        `echo json_encode(app(App\\Support\\Realtime\\LiveConnections::class)->close([(string) App\\Models\\User::query()->where('email','${email('one')}')->value('id')]));`,
    );
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible({ timeout: 5_000 });
    await expect(page.getByTestId('reconnecting-pill')).toBeHidden({ timeout: 15_000 }); // ≤ 10 s random delay
    expect(syncs.length).toBeGreaterThan(0);
    await listening(page);

    // Now the whole network, and life goes on without us.
    await page.context().setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible({ timeout: 2_000 });
    const other = newChat();
    customersWrite([
        { chat, text: `during the cut ${chat}` },
        { chat: other, text: `a stranger ${other}` },
    ]);
    await page.waitForTimeout(3_000);
    await expect(bubble(page, 'during the cut')).toHaveCount(0);

    await page.context().setOffline(false);
    await expect(bubble(page, `during the cut ${chat}`)).toBeVisible({ timeout: 25_000 });
    await expect(row(page, `a stranger ${other}`)).toBeVisible(ARRIVES);
    await expect.poll(() => railCount(page), ARRIVES).toBe(before + 1);

    // And live again, not only caught up.
    await listening(page);
    customersWrite([{ chat, text: `after the cut ${chat}` }]);
    await expect(bubble(page, `after the cut ${chat}`)).toBeVisible(ARRIVES);
    for (const when of ['before', 'during', 'after']) {
        await expect(bubble(page, `${when} the cut ${chat}`)).toHaveCount(1);
    }
});

test('T-07: with no WebSocket at all the page still learns what happened — from the ids in the sync answer', async ({
    browser,
}) => {
    artisan('auth:session-inspect', 'clear-throttle');
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    await page.routeWebSocket(/\/app\//, (socket) => socket.close());
    const chat = newChat();
    customersWrite([{ chat, text: `slow road ${chat}` }]);
    // The ticket reaches the lists through the queue. Without a WebSocket a page that opens
    // before that sees it at its next look, 20 s later: this test starts with a ticket that IS
    // in the list, and measures the slow road with the message that follows.
    await expect
        .poll(
            () =>
                inCompany(
                    COMPANY,
                    `echo DB::table('ticket_list_items')->whereIn('conversation_id', DB::table('conversations')->where('external_chat_id','${chat}')->select('id'))->count();`,
                ),
            ARRIVES,
        )
        .toBe('1');
    await page.goto('/login');
    await page.locator('#login-email').fill(email('one'));
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible(ARRIVES);
    await page.locator('[data-view="unassigned"]').first().click();
    await row(page, `slow road ${chat}`).locator('[data-role="row-open"]').click(ARRIVES);
    await expect(bubble(page, `slow road ${chat}`)).toBeVisible();
    // Past every reconnect attempt of the page's own, so that only the slice can bring it.
    await expect
        .poll(() => page.evaluate(() => window.__inboxOffline.state().state), ARRIVES)
        .toBe('online');

    customersWrite([{ chat, text: `slow answer ${chat}` }]);
    await expect(bubble(page, `slow answer ${chat}`)).toBeVisible({ timeout: 55_000 });
    await expect(bubble(page, `slow answer ${chat}`)).toHaveCount(1);
    // It says that it is slow, and it does not stop anybody from answering.
    await expect(page.getByTestId('reconnecting-pill')).toBeVisible();
    await expect(page.getByTestId('offline-send-strip')).toHaveCount(0);
});

test('N-01: another company’s page receives nothing of ours, and the server refuses it our channels', async ({
    browser,
}) => {
    const ours = await signIn(browser, 'one');
    const chat = newChat();
    customersWrite([{ chat, text: `our secret ${chat}` }]);
    await openThread(ours, `our secret ${chat}`);
    const ourChannels = (await live(ours))?.channels ?? [];
    const ourTenant = ourChannels[0]?.split('.')[1] ?? 'missing';
    expect(ourChannels.length).toBeGreaterThanOrEqual(9); // seven views, the inbox, the person, the thread

    artisan('auth:session-inspect', 'clear-throttle');
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const theirs = await context.newPage();
    const frames = listenIn(theirs);
    await theirs.goto('/login');
    await theirs.locator('#login-email').fill(email('other'));
    await theirs.locator('#login-password').fill(PASSWORD);
    await theirs.getByTestId('login-submit').click();
    await theirs.waitForURL((url) => !url.pathname.startsWith('/login'));
    await openInbox(theirs);

    customersWrite([{ chat, text: `our second secret ${chat}` }]);
    await expect(bubble(ours, `our second secret ${chat}`)).toBeVisible(ARRIVES);
    // Theirs is alive: their own customer does arrive.
    const own = newChat();
    customersWrite([{ chat: own, text: `their customer ${own}` }], OTHER_COMPANY);
    await expect(row(theirs, `their customer ${own}`)).toBeVisible(ARRIVES);
    await expect(row(theirs, 'secret')).toHaveCount(0);
    expect(frames.length).toBeGreaterThan(0);
    expect(frames.filter((f) => f.includes(ourTenant) || f.includes('secret'))).toEqual([]);

    // Asking for them by name does not help (N-01, C-10).
    for (const channel of ourChannels) {
        expect(
            await call(theirs, 'POST', '/broadcasting/auth', {
                socket_id: '1.1',
                channel_name: channel,
            }),
            channel,
        ).toBe(403);
    }
});

test('FR-04: four tabs of one person share ONE connection, and when its tab closes another one takes over', async ({
    browser,
}) => {
    const first = await signIn(browser, 'one');
    const tabs = [first];
    for (let i = 0; i < 3; i++) {
        const tab = await first.context().newPage();
        await openInbox(tab);
        tabs.push(tab);
    }
    const connected = async (pages: Page[]): Promise<boolean[]> =>
        Promise.all(pages.map(async (page) => (await live(page))?.connected ?? false));
    expect((await connected(tabs)).filter(Boolean)).toHaveLength(1);

    const chat = newChat();
    customersWrite([{ chat, text: `for every tab ${chat}` }]);
    for (const tab of tabs) await expect(row(tab, `for every tab ${chat}`)).toBeVisible(ARRIVES);
    // Each tab has its OWN open thread, over the one connection.
    await openThread(tabs[2]!, `for every tab ${chat}`);

    const holder = (await connected(tabs)).indexOf(true);
    const left = tabs.filter((_, index) => index !== holder);
    await tabs[holder]!.close();
    await expect
        .poll(async () => (await connected(left)).filter(Boolean).length, { timeout: 10_000 })
        .toBe(1);
    for (const tab of left) await listening(tab);

    customersWrite([{ chat, text: `after the change ${chat}` }]);
    for (const tab of left) await expect(row(tab, `after the change ${chat}`)).toBeVisible(ARRIVES);
    if (holder !== 2) {
        await expect(bubble(tabs[2]!, `after the change ${chat}`)).toHaveCount(1, ARRIVES);
    }
});

test('SEC-01: an agent loses a right with the page open, while a nameless connection blocks the server’s close — and gets nothing more', async ({
    browser,
}) => {
    artisan('auth:session-inspect', 'clear-throttle');
    const boss = await signIn(browser, 'two');
    let socketUrl = '';
    boss.on('websocket', (socket) => (socketUrl = socket.url()));
    await openInbox(boss);
    const nameless = await namelessConnection(browser, socketUrl);

    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    const frames = listenIn(page);
    await page.goto('/login');
    await page.locator('#login-email').fill(email('limited'));
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await openInbox(page);
    const chat = newChat();
    customersWrite([{ chat, text: `still allowed ${chat}` }]);
    await openThread(page, `still allowed ${chat}`);

    // From "all tickets" to "my own tickets", through the real roles page's route.
    const [roleId, version] = inCompany(
        COMPANY,
        `$r = App\\Models\\Role::query()->where('name','Fixture Live Limited')->firstOrFail(); echo $r->getKey().' '.$r->version;`,
    ).split(' ');
    const saved = await call(boss, 'PUT', `/api/staff/admin/roles/${roleId}`, {
        name: 'Fixture Live Limited',
        description: null,
        color: 'role-agent',
        permissions: ['tickets.view', 'conversations.view', 'tickets.reply'],
        scopes: { tickets: 'Own', conversations: 'Own', customers: 'Own', reports: 'Own' },
        version: Number(version),
        reason: 'browser proof',
    });
    expect(saved).toBe(200);

    // The page notices by itself: the thread and the list are gone.
    await expect(page.getByTestId('thread-scope-lost')).toBeVisible(ARRIVES);
    await expect(page.locator('[data-message]')).toHaveCount(0);
    await expect(row(page, `still allowed ${chat}`)).toHaveCount(0, ARRIVES);
    await listening(page);
    expect((await live(page))?.channels.filter((c) => c.includes('.conversation.'))).toEqual([]);

    // The proof with the nameless connection is done: the thread is gone although it blocked the close.
    // Without it the next try of the close works, and no try is left to fall into a later test.
    await nameless.context().close();

    // Life goes on for the others; NOTHING of it reaches this browser.
    frames.length = 0;
    const later = newChat();
    customersWrite([
        { chat, text: `not for you ${chat}` },
        { chat: later, text: `nor this ${later}` },
    ]);
    await expect(row(boss, `nor this ${later}`)).toBeVisible(ARRIVES);
    await page.waitForTimeout(3_000);
    expect(frames.filter((frame) => !frame.includes('pusher') && !onlyAskAgain(frame))).toEqual([]);
    await expect(row(page, `nor this ${later}`)).toHaveCount(0);
});

test('FR-12: a disabled person is cut off at once, also while a nameless connection blocks the server’s close', async ({
    browser,
}) => {
    const boss = await signIn(browser, 'two');
    let socketUrl = '';
    boss.on('websocket', (socket) => (socketUrl = socket.url()));
    await openInbox(boss);
    await namelessConnection(browser, socketUrl);
    const leaver = await signIn(browser, 'leaver');
    const userId = inCompany(
        COMPANY,
        `echo App\\Models\\User::query()->where('email','${email('leaver')}')->value('id');`,
    );

    expect(await call(boss, 'POST', `/api/staff/admin/users/${userId}/disable`)).toBe(200);

    await expect(leaver).toHaveURL(/\/login/, { timeout: 15_000 });
    const chat = newChat();
    customersWrite([{ chat, text: `after they left ${chat}` }]);
    await expect(row(boss, `after they left ${chat}`)).toBeVisible(ARRIVES);
});

test('FR-11 / SEC-01: another session of the same person ends — the list under the mouse neither empties nor jumps, and a waiting ticket is not lost', async ({
    browser,
}) => {
    const page = await signIn(browser, 'one');
    const [here, waiting] = [newChat(), newChat()];
    customersWrite([{ chat: here, text: `already here ${here}` }]);
    await expect(row(page, `already here ${here}`)).toBeVisible(ARRIVES);

    // The mouse rests on the list; a new ticket arrives and waits for the batch.
    await page.getByTestId('ticket-list').hover();
    const before = await railCount(page);
    const order = await page.evaluate(() => window.__inboxList.state().order);
    await page.evaluate(() => {
        const seen = new Set<string>();
        (window as unknown as { orders: Set<string> }).orders = seen;
        setInterval(() => seen.add(window.__inboxList.state().order.join()), 20);
        // The pill can come and go while the console command below is still ending.
        const watch = window as unknown as { pillSeen: boolean };
        watch.pillSeen = false;
        new MutationObserver(() => {
            watch.pillSeen ||= !!document.querySelector('[data-testid="reconnecting-pill"]');
        }).observe(document.body, { childList: true, subtree: true });
    });
    customersWrite([{ chat: waiting, text: `still waiting ${waiting}` }]);
    await expect.poll(() => railCount(page), ARRIVES).toBe(before + 1);

    const seenBefore = await page.evaluate(
        () => (window as unknown as { pillSeen: boolean }).pillSeen,
    );
    // Every ended session (a sign-in too many, a sign-out on another computer) tells ALL pages
    // of the person to check their rights. That signal is queued: on a busy server it arrives
    // when the page is long open and listening.
    inCompany(
        COMPANY,
        `app(App\\Support\\Realtime\\LiveConnections::class)->recheck($t, (string) App\\Models\\User::query()->where('email','${email('one')}')->value('id'));`,
    );
    const pillSeen = () =>
        page.evaluate(() => (window as unknown as { pillSeen: boolean }).pillSeen);
    expect(seenBefore, 'the pill was there before the signal').toBe(false);
    await expect.poll(pillSeen, { timeout: 5_000 }).toBe(true);
    await expect(page.getByTestId('reconnecting-pill')).toBeHidden({ timeout: 15_000 });
    await page.waitForTimeout(1_500); // and the quiet refresh that follows
    await expect(page.getByTestId('resort-affordance')).toBeVisible(ARRIVES);

    // Nobody lost a right: not one frame showed another list than this.
    expect(
        await page.evaluate(() => [...(window as unknown as { orders: Set<string> }).orders]),
    ).toEqual([order.join()]);
    await page.getByTestId('inbox-topbar').hover();
    await expect(row(page, `still waiting ${waiting}`)).toBeVisible();
    await expect(row(page, `already here ${here}`)).toBeVisible();
});

test('FR-10 / FR-29: another session of this person ends — a page that is still signed in goes on without a break; the page of the ended session stops', async ({
    browser,
}) => {
    // A person of this test alone, and a new one for each repeat: the sixth sign-in of one person ends the
    // oldest session (FR-10) and closes the connections of all, and `two` signs in for four other tests.
    const who = `sessions-${Date.now()}`;
    inCompany(
        COMPANY,
        `(new Database\\Seeders\\BrowserFixtureSeeder)->authorizedScenarioAgent('${COMPANY}', '${email(who)}');
app(App\\Domain\\Org\\Seeding\\OrganizationSeeder::class)->seed();`,
    );
    const [stays, ends] = [await signIn(browser, who), await signIn(browser, who)];
    // Its session is gone; nobody closed its connection (LiveConnections: a close can fail).
    await ends.context().clearCookies();
    await stays.evaluate(() => {
        const seen = new Set<string>();
        (window as unknown as { states: Set<string> }).states = seen;
        setInterval(() => seen.add(window.__inboxOffline.state().state), 20);
    });
    const asked = stays.waitForRequest((r) => r.url().endsWith('/broadcasting/auth'));

    // What a sign-in too many sends to every page of the person — the newest one included.
    inCompany(
        COMPANY,
        `App\\Events\\Realtime\\AccessChanged::dispatch($t, (string) App\\Models\\User::query()->where('email','${email(who)}')->value('id'), 'session_ended');`,
    );
    await expect(ends).toHaveURL(/\/login/, { timeout: 15_000 });
    await asked; // it did hear the signal, and asked the server
    await stays.waitForTimeout(1_000);
    expect(
        await stays.evaluate(() => [...(window as unknown as { states: Set<string> }).states]),
    ).toEqual(['online']);
    expect((await live(stays))?.status).toBe('up');

    // The question gets no answer at all: then the page stops listening, and does not wait for ever.
    await stays.route('**/broadcasting/auth', () => undefined);
    inCompany(
        COMPANY,
        `App\\Events\\Realtime\\AccessChanged::dispatch($t, (string) App\\Models\\User::query()->where('email','${email(who)}')->value('id'), 'session_ended');`,
    );
    await expect(stays.getByTestId('reconnecting-pill')).toBeVisible({ timeout: 12_000 });
    await stays.unroute('**/broadcasting/auth');
});

test('T-02: an answer that is older than a live change does not undo it', async ({ browser }) => {
    const [page, two] = [await signIn(browser, 'one'), await signIn(browser, 'two')];
    const [talks, leaves] = [newChat(), newChat()];
    customersWrite([
        { chat: talks, text: `keeps talking ${talks}` },
        { chat: leaves, text: `will leave ${leaves}` },
    ]);
    await expect(row(page, `keeps talking ${talks}`)).toBeVisible(ARRIVES);
    const gone = row(page, `will leave ${leaves}`);
    await expect(gone).toBeVisible(ARRIVES);
    const ticketId = await gone.getAttribute('data-ticket');
    await page.getByTestId('inbox-topbar').hover();

    // The server answers a list request NOW; the answer reaches the page much later.
    let release = (): void => undefined;
    const slow = new Promise<void>((resolve) => (release = resolve));
    let held = false;
    let delivered = false;
    await page.route('**/inbox/list?**', async (route) => {
        if (held) return route.continue();
        held = true;
        const response = await route.fetch();
        await slow;
        await route.fulfill({ response });
        delivered = true;
    });
    customersWrite([{ chat: talks, text: `one more word ${talks}` }]);
    await expect.poll(() => held, ARRIVES).toBe(true);
    await page.waitForTimeout(500);

    // Meanwhile a colleague takes the other ticket, and it leaves this list.
    expect(await call(two, 'POST', `/inbox/t/${ticketId}/claim`)).toBe(200);
    const leaving = page.locator(`[data-ticket="${ticketId}"]`);
    await expect(leaving).toHaveCount(0, ARRIVES);

    release();
    await expect.poll(() => delivered).toBe(true);
    await page.waitForTimeout(6_000); // longer than FR-11's batch
    await expect(leaving).toHaveCount(0);
});

test('FR-29: a page that finds itself signed out does not interrupt a page change already under way', async ({
    browser,
}) => {
    const page = await signIn(browser, 'one');
    await page.context().clearCookies();
    await page.route('**/login', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 2_000));
        await route.continue();
    });

    const answered = page.waitForResponse((response) => response.url().includes('/inbox/sync'));
    await page.evaluate(() => {
        window.__inboxOffline.setJitterMax(0);
        setTimeout(() => window.__inboxOffline.drop(), 500);
    });
    const going = page.goto('/login'); // rejects when another navigation gets in its way
    await Promise.all([going, answered]);
    await expect(page.locator('#login-email')).toBeVisible();
});
