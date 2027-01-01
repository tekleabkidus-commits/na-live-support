import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Browser, type Page, type Route } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/**
 * Doc 15 FR-10, FR-11 (B5-S01 §B … §E, B5-S02) — the supervisor's live floor in a real browser:
 *
 *  - the board at 1440 and 375, light and dark, without a sideways scroll and axe-clean;
 *  - a ticket is reassigned by dragging, by keyboard and on a phone, always through the same dialog, and taken back;
 *  - pull-in, status and message say who and how many before they run; a phone asks once more (B5-C15);
 *  - what the server leaves out is not on the page (BR-04), and nobody may do what they have no right to;
 *  - loading, quiet, stale, polling, one broken tile: the board survives each of them (B5-B11 … B17);
 *  - the floor hangs on a wall: the same queues, nobody's name, nothing to press (B5-D01);
 *  - new alerts are read out together, a missed target at once, numbers never (Doc 15 §13).
 */
function artisan(...args: string[]): void {
    execFileSync('docker', [
        'compose',
        '-f',
        'docker/compose.yaml',
        'exec',
        '-T',
        'app',
        'php',
        'artisan',
        ...args,
    ]);
}

const PASSWORD = 'browser-fixture-password';
const BOSS = 'live-boss@fixture.example';
const LEADER = 'live-leader@fixture.example';
const WIDE = { width: 1440, height: 900 };
const PHONE = { width: 375, height: 812 };
const DATA = '**/reports/live/data?*';

type Alert = Record<string, unknown>;
type Floor = {
    version: number;
    alerts: Alert[];
    tiles: Record<string, Record<string, unknown>>;
    queues: Record<string, unknown>[];
    agents: Record<string, unknown>[];
};

async function open(page: Page, email: string, path = '/reports/live'): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto(path);
}
const tile = (page: Page, name: string) => page.getByTestId(`tile-${name}`);
const queue = (page: Page, name: string) => page.locator(`[data-queue="${name}"]`);
const agent = (page: Page, name: string) => page.locator(`[data-agent="${name}"]`);

async function ready(page: Page): Promise<void> {
    await expect(tile(page, 'waiting')).not.toHaveAttribute('data-state', 'loading');
}
async function clean(page: Page, context: string): Promise<void> {
    for (const name of ['light', 'dark']) {
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), name);
        const found = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        expect(
            found.violations.map((v) => `${v.id}: ${v.nodes[0]?.html ?? ''}`),
            `${context} ${name}`,
        ).toEqual([]);
    }
    const over = await page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );
    expect(over, context).toBeLessThanOrEqual(0);
}
/** The real picture of the server, changed in one place: a state that cannot be made to order otherwise. */
async function changed(page: Page, change: (floor: Floor) => void): Promise<void> {
    await page.unroute(DATA);
    await page.route(DATA, async (route: Route) => {
        const answer = await route.fetch();
        const floor = (await answer.json()) as Floor;
        change(floor);
        await route.fulfill({ response: answer, json: floor });
    });
}
async function rowMenu(page: Page, row: ReturnType<typeof queue>, item: string): Promise<void> {
    await row.getByRole('button', { name: /^(More|Actions) for/ }).click();
    await page.getByTestId(`menu-${item}`).click();
}

test.use({ contextOptions: { reducedMotion: 'reduce' }, viewport: WIDE });
test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
    artisan('db:seed', '--class=Database\\Seeders\\LiveFloorBrowserSeeder', '--force');
});

test('FR-10: the board shows the floor as it is, at both widths and in both themes', async ({
    page,
}) => {
    await open(page, BOSS);
    await ready(page);
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText('4');
    await expect(tile(page, 'agents_online')).toContainText('2 / 3');
    await expect(page.getByTestId('no-queues')).toContainText('Verification has no queues');
    await expect(agent(page, 'አቤል ጸጋዬ')).toContainText('System away');
    await expect(agent(page, 'አቤል ጸጋዬ').getByRole('link', { name: 'Rescue' })).toHaveAttribute(
        'href',
        '/inbox?view=rescue',
    );
    await expect(page.locator('[data-alert="sla_breached"]')).toContainText('Deposits');
    await clean(page, 'board 1440');

    await page.setViewportSize(PHONE);
    await expect(queue(page, 'Deposits')).toContainText('oldest');
    await clean(page, 'board 375');
});

test('B5-B03, C09: a depth opens the tickets behind it, each with the reason it is here', async ({
    page,
}) => {
    await open(page, BOSS);
    const depth = queue(page, 'Deposits').getByTestId('queue-depth');
    await depth.click();
    await expect(depth).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('[data-ticket]')).toHaveCount(2);
    await expect(page.locator('[data-ticket]', { hasText: 'Fixture A' })).toContainText('Telegram');
    await clean(page, 'tickets 1440');
    await depth.click();
    await expect(page.locator('[data-ticket]')).toHaveCount(0);
});

test('B5-C01, C02, C14: dragging is a short way into the dialog; Undo takes the step back', async ({
    page,
}) => {
    await open(page, BOSS);
    await queue(page, 'Deposits').getByTestId('queue-depth').click();
    const row = page.locator('[data-ticket]', { hasText: 'Fixture B' });
    const drag = async (to: string): Promise<void> => {
        const from = await row.locator('.lf-grip').boundingBox();
        if (!from) throw new Error('nothing to hold');
        await page.mouse.move(from.x + 4, from.y + 6);
        await page.mouse.down();
        await page.mouse.move(from.x + 30, from.y + 30, { steps: 4 });
        // while a ticket is in the hand the people come up to it and say whether they have room
        await expect(agent(page, 'Sara Bekele')).toContainText('Has room');
        const target = await agent(page, to).boundingBox();
        if (!target) throw new Error('nobody to give it to');
        await page.mouse.move(target.x + 120, target.y + 18, { steps: 8 });
        await page.mouse.up();
    };

    await drag('አቤል ጸጋዬ');
    await expect(page.getByTestId('toast')).toContainText('is not online');
    await expect(page.getByTestId('reassign-dialog')).toHaveCount(0);

    await drag('Sara Bekele');
    const dialog = page.getByTestId('reassign-dialog');
    await expect(dialog.getByTestId('router-pick')).toContainText('next in round robin');
    await expect(dialog.getByRole('radio', { name: /Sara Bekele/ })).toBeChecked();
    await expect(dialog).toContainText('This bypasses the round robin of Deposits');
    await clean(page, 'reassign 1440');
    await dialog.getByTestId('reassign-do').click();

    await expect(page.getByTestId('toast')).toContainText('reassigned to Sara Bekele');
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText('3');
    await expect(row).toHaveCount(0);
    // Where the ticket stands afterwards is the router's business again: it may give it to somebody at once.
    const back = page.waitForResponse((r) => r.url().endsWith('/unassign'));
    await page.getByTestId('undo').click();
    expect((await back).status()).toBe(200);
    await expect(page.getByTestId('toast')).toContainText('Taken back');
});

test('Doc 11 §13: the same step without a mouse', async ({ page }) => {
    await open(page, BOSS);
    await queue(page, 'Deposits').getByTestId('queue-depth').focus();
    await page.keyboard.press('Enter');
    const more = page
        .locator('[data-ticket]')
        .first()
        .getByRole('button', { name: /^Actions for/ });
    await more.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('menu-open')).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(page.getByTestId('menu-reassign')).toBeFocused();
    await page.keyboard.press('Enter');
    const dialog = page.getByTestId('reassign-dialog');
    await expect(dialog.getByRole('radio').first()).toBeVisible();
    await dialog.getByRole('radio', { name: /Sara Bekele/ }).focus();
    await page.keyboard.press('Space');
    await expect(dialog.getByTestId('reassign-do')).toHaveText('Reassign to Sara Bekele');
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(more).toBeFocused();
});

test('B5-C15: on a phone every step asks once more, with 48 px buttons, and names who is affected', async ({
    page,
}) => {
    await page.setViewportSize(PHONE);
    await open(page, BOSS);
    await queue(page, 'Deposits').click();
    await rowMenu(
        page,
        page.getByTestId('queue-sheet').locator('[data-ticket]').first(),
        'reassign',
    );
    await page.locator('[data-person="Sara Bekele"]').click();
    await clean(page, 'reassign 375');
    await page.getByTestId('reassign-do').click();
    const ask = page.getByTestId('confirm');
    await expect(ask).toHaveAttribute('data-weight', 'reversible');
    await expect(ask).toContainText('Reassign to Sara Bekele?');
    await expect(ask).toContainText('whose load becomes');
    for (const button of ['confirm-yes', 'confirm-no']) {
        const box = await page.getByTestId(button).boundingBox();
        expect(box?.height ?? 0, button).toBeGreaterThanOrEqual(48);
    }
    await clean(page, 'confirm 375');
    await page.getByTestId('confirm-no').click();
    await expect(ask).toHaveCount(0);
    for (const layer of ['reassign-dialog', 'queue-sheet']) {
        await page.keyboard.press('Escape');
        await expect(page.getByTestId(layer)).toHaveCount(0);
    }

    // the message cannot be taken back: another weight, and the way back goes to the text
    await queue(page, 'Deposits').click();
    await page.getByRole('button', { name: 'Message queue members' }).click();
    await page.getByTestId('broadcast-note').fill('[FIXTURE] please keep replies short');
    await expect(page.getByTestId('broadcast-preview')).toHaveText(
        '[FIXTURE] please keep replies short',
    );
    await page.getByTestId('broadcast-do').click();
    await expect(ask).toHaveAttribute('data-weight', 'others');
    await expect(ask).toContainText('Send this note to 3 agents?');
    await expect(page.getByTestId('confirm-no')).toHaveText('Back to edit');
});

test('B5-C03 … C06: pull-in and status say who, until when, and can be taken back', async ({
    page,
}) => {
    await open(page, BOSS);
    await queue(page, 'Bonuses').getByTestId('pull-in').click();
    const pull = page.getByTestId('pull-in-dialog');
    await pull.locator('[data-person="Sara Bekele"]').click();
    await expect(pull).toContainText('Sara Bekele keeps Deposits.');
    await pull.getByRole('radio', { name: '2 hours' }).check();
    await clean(page, 'pull-in 1440');
    await pull.getByTestId('pull-do').click();
    await expect(page.getByTestId('toast')).toContainText('Sara Bekele helps in Bonuses until');
    await expect(queue(page, 'Bonuses')).toContainText('+1 temporary');
    await expect(agent(page, 'Sara Bekele').getByTestId('temporary-chip')).toContainText('Bonuses');
    await page.getByTestId('undo').click();
    await expect(queue(page, 'Bonuses')).not.toContainText('temporary');

    // C05: the third time in one week the floor asks whether this should be for good
    for (const time of [2, 3]) {
        await queue(page, 'Bonuses').getByTestId('pull-in').click();
        await pull.locator('[data-person="Sara Bekele"]').click();
        await pull.getByTestId('pull-do').click();
        if (time === 3) {
            const again = page.getByTestId('recurring-dialog');
            await expect(again).toContainText('three times this week');
            await clean(page, 'recurring 1440');
            await again.getByRole('button', { name: 'Keep it temporary' }).click();
        }
        await expect(page.getByTestId('toast')).toContainText('helps in Bonuses until');
        await page.getByTestId('undo').click();
        await expect(page.getByTestId('toast')).toContainText('Taken back');
    }

    await rowMenu(page, agent(page, 'ሃና ግርማ'), 'status');
    await page.getByTestId('status-dialog').getByRole('radio', { name: /Away/ }).check();
    await page.getByTestId('status-do').click();
    await expect(agent(page, 'ሃና ግርማ')).toContainText('set by Marta Gebre');
    await expect(page.getByTestId('toast')).toContainText('ሃና ግርማ is Away now');
});

test('B5-C08: watching is the ordinary chat with a strip that says so; a whisper is an internal note', async ({
    page,
}) => {
    await open(page, BOSS);
    await agent(page, 'Sara Bekele').getByTestId('monitor').click();
    await page.getByTestId('agent-sheet').getByTestId('monitor-ticket').first().click();
    await dismissCoachMarks(page);
    const strip = page.getByTestId('monitor-banner');
    await expect(strip).toContainText('You are watching Sara Bekele work.');
    await strip.getByTestId('whisper').click();
    await expect(page.getByText('Internal note — never delivered to the customer')).toBeVisible();
    await strip.getByTestId('monitor-stop').click();
    await expect(page).toHaveURL(/\/reports\/live$/);
});

test('BR-04: without the individual-metrics right the figures are absent, and so is every step', async ({
    page,
}) => {
    await open(page, LEADER);
    await ready(page);
    await expect(page.getByTestId('people-right')).toContainText(
        'need the individual-metrics permission',
    );
    await expect(agent(page, 'Sara Bekele')).toContainText('Online');
    for (const column of ['Handled', 'Resolved', 'CSAT']) {
        await expect(page.getByRole('columnheader', { name: column })).toHaveCount(0);
    }
    await expect(page.locator('[data-queue]')).toHaveCount(1); // one department of three
    await expect(page.getByTestId('pull-in')).toHaveCount(0);
    await expect(page.getByTestId('monitor')).toHaveCount(0);
    await clean(page, 'leader 1440');
});

test('B5-B11, B12, B17: loading, a quiet floor, and one tile that fails alone', async ({
    page,
}) => {
    await open(page, BOSS);
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => (release = resolve));
    await page.route(DATA, async (route) => {
        await held;
        await route.continue();
    });
    await page.reload();
    await expect(tile(page, 'waiting')).toHaveAttribute('data-state', 'loading');
    await clean(page, 'loading');
    release();
    await ready(page);

    await changed(page, (floor) => {
        floor.queues.forEach((one) =>
            Object.assign(one, { depth: 0, oldest_wait_seconds: null, starved: 0 }),
        );
        floor.tiles.waiting = { key: 'live.waiting', state: 'ok', value: 0 };
        floor.tiles.sla_at_risk = { key: 'live.sla_at_risk', state: 'error' };
    });
    await page.reload();
    await expect(page.getByTestId('quiet-floor')).toContainText('The board is quiet, not broken.');
    await expect(tile(page, 'sla_at_risk')).toContainText('live.sla_at_risk');
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText('0');
    await clean(page, 'quiet');

    await page.unroute(DATA);
    await tile(page, 'sla_at_risk').getByRole('button', { name: 'Retry' }).click();
    await expect(tile(page, 'sla_at_risk')).toHaveAttribute('data-state', 'ok');
});

test('B5-B16, FS-03: without the live connection the board polls and says so; Reconnect brings it back', async ({
    page,
}) => {
    let refuse = true;
    await page.routeWebSocket(/\/app\//, (socket) => {
        if (refuse) void socket.close();
        else socket.connectToServer();
    });
    await open(page, BOSS);
    await expect(page.getByTestId('degraded')).toContainText('Refreshing every 30 s instead.');
    await expect(page.getByTestId('board-mark')).toHaveText('POLLING');
    await expect(page.getByTestId('polite')).toContainText('Live updates lost.');
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText(/^\d+$/);
    await clean(page, 'polling');
    refuse = false;
    await page.getByTestId('reconnect').click();
    await expect(page.getByTestId('degraded')).toHaveCount(0);
    await expect(page.getByTestId('board-mark')).toHaveText('LIVE');
    await expect(page.getByTestId('polite')).toContainText('Live updates are back.');
});

test('B5-B15, FS-02: numbers older than ten seconds step back and say how old they are', async ({
    page,
}) => {
    await open(page, BOSS);
    await ready(page);
    const last = await tile(page, 'waiting').getByTestId('tile-value').innerText();
    await page.route(DATA, (route) =>
        route.fulfill({ status: 503, contentType: 'application/json', body: '{}' }),
    );
    await expect(tile(page, 'waiting')).toContainText(/This number is 1\d seconds old/, {
        timeout: 20_000,
    });
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText(last);
    await expect(page.getByTestId('degraded')).toHaveAttribute('data-trouble', 'door');
    await clean(page, 'stale');
});

test('Doc 15 §13: a missed target is said at once, other alerts together after five seconds, numbers never', async ({
    page,
}) => {
    await open(page, BOSS);
    await ready(page);
    const [polite, urgent] = [page.getByTestId('polite'), page.getByTestId('assertive')];
    const alert = (id: string, kind: string, title: string, urgency: number): Alert => ({
        id,
        kind,
        title,
        urgency,
        tone: 'warning',
        at: new Date().toISOString(),
        text: `[FIXTURE] ${id}`,
        hidden: false,
        over: false,
        link: null,
    });
    await changed(page, (floor) => {
        floor.version += 1_000;
        floor.tiles.waiting = { key: 'live.waiting', state: 'ok', value: 9 };
        floor.alerts = [
            alert('a', 'ai_anomaly', 'AI anomaly', 12),
            alert('b', 'starved', 'Starvation boost', 9),
            alert('c', 'heartbeat_lost', 'Rescue', 1),
            alert('d', 'sla_breached', 'SLA breached', 0),
            ...floor.alerts,
        ];
    });
    await expect(urgent).toHaveText('SLA breached. [FIXTURE] d', { timeout: 15_000 });
    await expect(tile(page, 'waiting').getByTestId('tile-value')).toHaveText('9');
    await expect(polite).toBeEmpty();
    await expect(polite).toHaveText('3 new alerts. Most urgent: Rescue. [FIXTURE] c', {
        timeout: 7_000,
    });
});

/** The floor's wall, opened by the boss and looked at on a screen of its own. */
async function hang(
    page: Page,
    browser: Browser,
    first?: (wall: Page) => Promise<unknown>,
): Promise<Page> {
    await open(page, BOSS);
    await ready(page);
    await page.getByTestId('tv').click();
    await page.getByTestId('wall-label').fill('Ops room');
    await page.getByTestId('wall-open').click();
    const { pathname } = new URL(await page.getByTestId('wall-url').inputValue());

    const context = await browser.newContext({
        ignoreHTTPSErrors: true,
        viewport: { width: 1920, height: 1080 },
        reducedMotion: 'reduce',
    });
    const wall = await context.newPage();
    await first?.(wall);
    await wall.goto(new URL(page.url()).origin + pathname);
    return wall;
}

/** The cards of a wall that hold more than they show. */
const cut = (wall: Page): Promise<(string | undefined)[]> =>
    wall.evaluate(() =>
        [...document.querySelectorAll<HTMLElement>('.wall-w')]
            .filter(
                (one) =>
                    one.scrollHeight > one.clientHeight + 1 ||
                    one.scrollWidth > one.clientWidth + 1,
            )
            .map((one) => one.dataset.widget),
    );

test('B5-D01, US-05, SEC-04: the floor on a wall has the six numbers, the queues and a lock, no name and nothing to press', async ({
    page,
    browser,
}) => {
    const wall = await hang(page, browser);
    await expect(wall.locator('[data-widget="waiting"]')).toContainText('3'); // without the protected queue
    for (const name of ['oldest_wait', 'active_chats', 'agents_online', 'sla_at_risk']) {
        await expect(wall.locator(`[data-widget="${name}"]`)).toContainText(/\d/);
    }
    await expect(wall.getByTestId('wall-queues')).toContainText('Deposits');
    await expect(wall.locator('[data-widget="attention"]')).toContainText('SLA breached');
    await expect(wall.locator('[data-widget="people"]').getByTestId('wall-lock')).toBeVisible();

    // Without the styles: a color can begin with #1 too.
    const html = (await wall.content()).replace(/<style[\s\S]*?<\/style>/g, '');
    for (const secret of ['Sara', 'Hana', 'አቤል', '#1', '/inbox/'])
        expect(html).not.toContain(secret);
    expect(
        await wall
            .locator('a, button, input, select, textarea, summary, [tabindex], [onclick]')
            .count(),
    ).toBe(0);

    // read from four metres: no word smaller than 24 px, nothing cut off
    const small = await wall.evaluate(() =>
        [...document.querySelectorAll('.wall *')]
            .filter((one) =>
                [...one.childNodes].some((n) => n.nodeType === 3 && n.textContent?.trim()),
            )
            .filter((one) => !one.closest('.sr-only') && one.getClientRects().length > 0)
            .filter((one) => parseFloat(getComputedStyle(one).fontSize) < 24)
            .map((one) => `${one.className} ${one.textContent?.trim()}`),
    );
    expect(small).toEqual([]);
    expect(await cut(wall)).toEqual([]);
    const found = await new AxeBuilder({ page: wall }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(found.violations.map((v) => v.id)).toEqual([]);
    await wall.context().close();
});

test('B5-D01: on a busy floor with long names nothing on the wall is cut off', async ({
    page,
    browser,
}) => {
    const wall = await hang(page, browser, (wall) =>
        wall.route('**/numbers?*', async (route) => {
            const answer = await route.fetch();
            const body = (await answer.json()) as {
                panels: Record<string, { title?: string; feed?: { id: string; text: string }[] }>;
            };
            const feed = body.panels.attention?.feed ?? [];
            const first = feed[0];
            if (first && body.panels.attention)
                body.panels.attention.feed = [1, 2, 3, 4, 5, 6].map((n) => ({
                    ...first,
                    id: `long-${n}`,
                    text: 'የክፍያ ጥያቄዎች እና ተመላሽ ገንዘብ — a ticket waited longer than the promised 30 minutes',
                }));
            if (body.panels.breaches_today)
                body.panels.breaches_today.title = 'Promises broken since this morning';
            await route.fulfill({ response: answer, json: body });
        }),
    );
    await expect(wall.locator('[data-widget="attention"]')).toContainText('the promised 30');
    expect(await cut(wall)).toEqual([]);
    await expect(wall.locator('[data-widget="breaches_today"]')).toContainText('this morning');
    await wall.context().close();
});
