import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page, type Route } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 08 FR-21, FR-12 beside Doc 07 FR-15: the Customer tab always belongs to the chat that is open NOW.
 * The page asks which customer a chat belongs to; until the answer is there, and when it never comes, the
 * tab shows no person at all — no name, no note, no responsible-gambling banner, no dot on the tab.
 *
 * Scenes of CustomerBrowserSeeder, all three assigned to the viewer: 8803 has the flag, 8807 and 8809 do not.
 */

const PASSWORD = 'browser-fixture-password';
const VIEWER = 'customers-agent@fixture.example';
const FLAGGED = 8803;
const ABEL = 8807;
const SELAM = 8809;
const ABEL_NAME = 'አቤል ተስፋዬ';
const SELAM_NAME = 'Selam Detected';
const LOOK_UP = '**/api/staff/customers/tab-badge?*';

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

/** ticket number → its conversation and its customer */
const scenes: Record<number, { conversation: string; customer: string }> = {};
const scene = (ticket: number) => scenes[ticket] ?? { conversation: '', customer: '' };

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\CustomerBrowserSeeder', '--force');
    const out = artisan(
        'tinker',
        '--execute',
        `use Illuminate\\Support\\Facades\\DB;
$t = DB::connection('pgsql_platform')->table('tenants')->where('name','Fixture Operator A')->value('id');
DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $t]);
foreach (DB::table('tickets')->whereIn('number', [${FLAGGED}, ${ABEL}, ${SELAM}])->get(['number', 'conversation_id', 'customer_id']) as $row) {
    echo 'scene='.$row->number.'='.$row->conversation_id.'='.$row->customer_id.PHP_EOL;
}`,
    );
    for (const line of out.split('\n')) {
        const [mark, number, conversation, customer] = line.trim().split('=');
        if (mark === 'scene' && conversation && customer) {
            scenes[Number(number)] = { conversation, customer };
        }
    }
});

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

test.beforeEach(async ({ page }) => {
    artisan('auth:session-inspect', 'clear-throttle');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('#login-email').fill(VIEWER);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
});

/** Open a chat by its address and its Customer tab. */
async function startAt(page: Page, ticket: number): Promise<void> {
    await page.goto(`/inbox/c/${scene(ticket).conversation}`);
    await dismissCoachMarks(page);
    await page.getByTestId('tab-customer').click();
}

/** Switch to another chat in the list; the chat itself is there when this returns. */
async function switchTo(page: Page, ticket: number): Promise<void> {
    await page
        .locator('[data-ticket]', { hasText: `#${ticket}` })
        .locator('[data-role="row-open"]')
        .click();
    // Only in the open chat: the list can show the same text as its preview.
    await expect(
        page.getByTestId('thread-scroll').getByText(`fixture inbound for scene ${ticket}`),
    ).toBeVisible();
}

const panel = (page: Page) => page.getByTestId('customer-panel-fill');
const personName = (page: Page) => page.getByTestId('field-display_name');

async function noPersonShown(page: Page): Promise<void> {
    await expect(page.getByTestId('customer-rg-banner')).toHaveCount(0);
    await expect(page.getByTestId('badge-customer')).toHaveCount(0);
    await expect(personName(page)).toHaveCount(0);
    await expect(page.getByTestId('shell-head')).toHaveCount(0);
}

/** Holds the requests an address matches until `release`; `asked` resolves with the first. */
async function hold(page: Page, address: string | RegExp) {
    let release = (): void => undefined;
    const released = new Promise<void>((resolve) => (release = resolve));
    const asked = page.waitForRequest(address);
    const answered = page.waitForResponse(address);
    await page.route(address, async (route: Route) => {
        await released;
        await route.continue();
    });

    return { asked, answered, release: () => release() };
}

const lookUpOf = (ticket: number) =>
    new RegExp(`/api/staff/customers/tab-badge\\?conversation_id=${scene(ticket).conversation}`);

test('a slow look-up: the player before is gone AT ONCE, the tab waits, then the right person comes', async ({
    page,
}) => {
    await startAt(page, FLAGGED);
    await expect(page.getByTestId('customer-rg-banner')).toBeVisible();
    await expect(page.getByTestId('badge-customer')).toBeVisible();

    const lookUp = await hold(page, lookUpOf(ABEL));
    await switchTo(page, ABEL);
    await lookUp.asked;
    await noPersonShown(page);
    await expect(panel(page).getByTestId('panel-loading')).toBeVisible();

    lookUp.release();
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(page.getByTestId('customer-rg-banner')).toHaveCount(0);
    await expect(page.getByTestId('badge-customer')).toHaveCount(0);

    // And back: the flag comes with its own chat.
    await switchTo(page, FLAGGED);
    await expect(page.getByTestId('customer-rg-banner')).toBeVisible();
    await expect(page.getByTestId('badge-customer')).toBeVisible();
});

for (const [how, fail] of [
    ['refused', (route: Route) => route.fulfill({ status: 403, body: '{}' })],
    ['answered with a 500', (route: Route) => route.fulfill({ status: 500, body: '{}' })],
    ['failed on the way', (route: Route) => route.abort()],
] as const) {
    test(`a look-up that is ${how}: an error with Retry, never the player before`, async ({
        page,
    }) => {
        await startAt(page, FLAGGED);
        await expect(page.getByTestId('customer-rg-banner')).toBeVisible();

        await page.route(LOOK_UP, fail);
        await switchTo(page, ABEL);
        await noPersonShown(page);
        await expect(panel(page).getByText('This section failed to load.')).toBeVisible();
        const axe = await new AxeBuilder({ page })
            .include('[data-testid="customer-panel-fill"]')
            .withTags(['wcag2a', 'wcag2aa'])
            .analyze();
        expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);

        await page.unroute(LOOK_UP);
        await panel(page).getByRole('button', { name: 'Retry' }).click();
        await expect(personName(page)).toHaveText(ABEL_NAME);
    });
}

test('two quick switches: the late answer for the chat in the middle changes nothing', async ({
    page,
}) => {
    await startAt(page, SELAM);
    await expect(personName(page)).toHaveText(SELAM_NAME);

    const middle = await hold(page, lookUpOf(FLAGGED));
    await switchTo(page, FLAGGED);
    await middle.asked;
    await switchTo(page, ABEL);
    await expect(personName(page)).toHaveText(ABEL_NAME);

    const middlePanel = page
        .waitForRequest(`**/customers/${scene(FLAGGED).customer}/panel`, { timeout: 1500 })
        .then(
            () => 'asked for the wrong person',
            () => 'not asked',
        );
    middle.release();
    await (await middle.answered).finished();
    const wrongPerson = await middlePanel;
    await expect(page.getByTestId('badge-customer')).toHaveCount(0);
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(page.getByTestId('customer-rg-banner')).toHaveCount(0);
    expect(wrongPerson).toBe('not asked');
});

test('a slow panel of the chat before does not come up beside the chat that is open now', async ({
    page,
}) => {
    const before = await hold(
        page,
        new RegExp(`/api/staff/customers/${scene(FLAGGED).customer}/panel$`),
    );
    await startAt(page, FLAGGED);
    await before.asked;
    await switchTo(page, ABEL);
    await expect(personName(page)).toHaveText(ABEL_NAME);

    const sections = page
        .waitForRequest(`**/customers/${scene(ABEL).customer}/panel/files`, { timeout: 1500 })
        .catch(() => null);
    before.release();
    await (await before.answered).finished();
    await sections;
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(page.getByTestId('customer-rg-banner')).toHaveCount(0);
});

test('a slow section of the chat before does not come up beside the chat that is open now', async ({
    page,
}) => {
    const before = await hold(
        page,
        new RegExp(`/api/staff/customers/${scene(FLAGGED).customer}/panel/tickets$`),
    );
    await startAt(page, FLAGGED);
    await before.asked;
    await switchTo(page, ABEL);
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(panel(page)).toContainText('Collision fixture');

    before.release();
    await (await before.answered).finished();
    await page.waitForTimeout(300); // the page has drawn whatever it does with the answer
    await expect(panel(page)).toContainText('Collision fixture');
    await expect(panel(page)).not.toContainText('Deposit question');
});

test('a name typed for one player is never offered for the next one', async ({ page }) => {
    await startAt(page, SELAM);
    await personName(page).click();
    await page.getByTestId('edit-display_name').fill('Typed for Selam');

    await switchTo(page, ABEL);
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(page.getByTestId('edit-display_name')).toHaveCount(0);
});

test('the chosen inner tab stays chosen for the next customer', async ({ page }) => {
    await startAt(page, SELAM);
    await page.getByTestId('tab-files').click();
    await switchTo(page, ABEL);
    await expect(personName(page)).toHaveText(ABEL_NAME);
    await expect(page.getByTestId('tab-files')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('files-section')).toBeVisible();

    await page.getByTestId('tab-notes').click();
    await switchTo(page, SELAM);
    await expect(personName(page)).toHaveText(SELAM_NAME);
    await expect(page.getByTestId('tab-notes')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByTestId('notes-section')).toBeVisible();
});

test.describe('a name whose save ends after a switch', () => {
    const NEW_NAME = 'Selam Renamed';
    test.afterEach(() => {
        artisan('db:seed', '--class=Database\\Seeders\\CustomerBrowserSeeder', '--force');
    });

    /** Types the new name in Selam's panel; its save waits on the way to the server. */
    async function saveOnItsWay(page: Page) {
        const save = await hold(
            page,
            new RegExp(`/api/staff/customers/${scene(SELAM).customer}/profile$`),
        );
        await startAt(page, SELAM);
        await expect(personName(page)).toHaveText(SELAM_NAME);
        await personName(page).click();
        await page.getByTestId('edit-display_name').fill(NEW_NAME);
        await page.keyboard.press('Enter');
        await save.asked;

        return save;
    }

    test('back in the same chat: the panel and the head of the chat take the new name', async ({
        page,
    }) => {
        const save = await saveOnItsWay(page);
        await switchTo(page, ABEL);
        await expect(personName(page)).toHaveText(ABEL_NAME);
        await switchTo(page, SELAM);
        await expect(personName(page)).toHaveText(SELAM_NAME);

        save.release();
        await expect(personName(page)).toHaveText(NEW_NAME);
        await expect(page.getByTestId('thread-customer-name')).toHaveText(NEW_NAME);
    });

    test('in another chat of the same customer, with the older answer still on its way', async ({
        page,
    }) => {
        // The page is told that the other chat belongs to the same customer.
        await page.route(lookUpOf(ABEL), (route) =>
            route.fulfill({ json: { customer: false, customer_id: scene(SELAM).customer } }),
        );
        const save = await saveOnItsWay(page);
        // The panel's answer is read before the save and arrives after it.
        let read = (): void => undefined;
        let deliver = (): void => undefined;
        const isRead = new Promise<void>((resolve) => (read = resolve));
        const delivered = new Promise<void>((resolve) => (deliver = resolve));
        await page.route(`**/customers/${scene(SELAM).customer}/panel`, async (route) => {
            const response = await route.fetch();
            read();
            await delivered;
            await route.fulfill({ response });
        });
        await switchTo(page, ABEL);
        await isRead;
        save.release();
        await (await save.answered).finished();
        deliver();
        await expect(personName(page)).toHaveText(NEW_NAME);
    });

    test('in the chat of another customer nothing changes', async ({ page }) => {
        const save = await saveOnItsWay(page);
        await switchTo(page, ABEL);
        await expect(personName(page)).toHaveText(ABEL_NAME);
        save.release();
        await (await save.answered).finished();
        await page.waitForTimeout(300); // the page has drawn whatever it does with the answer
        await expect(personName(page)).toHaveText(ABEL_NAME);
        await expect(page.getByTestId('thread-customer-name')).toHaveText(ABEL_NAME);
    });
});

for (const [where, width, open] of [
    ['drawer', 1100, 'context-drawer-toggle'],
    ['sheet', 375, 'mobile-context-trigger'],
] as const) {
    test(`the same in the ${where} (${width})`, async ({ page }) => {
        await page.setViewportSize({ width, height: 812 });
        await page.route(LOOK_UP, (route) => route.abort());
        await page.goto(`/inbox/c/${scene(ABEL).conversation}`);
        await dismissCoachMarks(page);
        await page.getByTestId(open).click();
        await page.getByTestId('tab-customer').click();
        await expect(panel(page).getByText('This section failed to load.')).toBeVisible();
        await noPersonShown(page);

        await page.unroute(LOOK_UP);
        await panel(page).getByRole('button', { name: 'Retry' }).click();
        await expect(personName(page)).toHaveText(ABEL_NAME);
    });
}
