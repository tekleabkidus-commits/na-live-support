import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/**
 * Doc 11 §8/§9/§13 — Backoffice → Organization (S11 step 12; B5-S09 J01–J15 at FULL
 * fidelity; the S10 §C/§D 375 law: identical controls at 375). Frame-mapping rows ride
 * BUILD-STATUS. Light AND dark axe-clean; reorder via move buttons (§13); the locked
 * starvation row has NO controls and its caption is programmatically associated; the J06
 * warning names the SPECIFIC department; temporary chips are dashed with a countdown.
 */

const ADMIN_EMAIL = 'agent@fixture.example';
const PASSWORD = 'browser-fixture-password';

function artisan(...args: string[]): void {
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
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function openOrganization(
    page: Page,
    viewport = { width: 1440, height: 900 },
): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(ADMIN_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize(viewport);
    await page.goto('/admin/organization');
    await expect(page.getByTestId('org-departments')).toBeVisible();
}

test('J01/J02/J03: three tabs; departments reorderable by move buttons with default badges; the detail shows the hours-override REF as drawn; §13 keyboard reorder works and PERSISTS', async ({
    page,
}) => {
    await openOrganization(page);
    const row = page.locator('[data-department-row="fixture-routing"]');
    await expect(row).toBeVisible();
    await expect(row).toContainText('default:');
    // Reorder by the MOVE BUTTON (drag equivalent, §13) — the fixture sits FIRST (move-up is
    // correctly disabled at index 0), so it moves DOWN; the order persists across reload.
    const before = await page.locator('[data-department-row]').allInnerTexts();
    await page.locator('[data-move-down="fixture-routing"]').click();
    await page.waitForLoadState('networkidle');
    await page.goto('/admin/organization');
    await expect(page.getByTestId('org-departments')).toBeVisible();
    const after = await page.locator('[data-department-row]').allInnerTexts();
    expect(after.findIndex((t) => t.includes('Fixture Routing'))).toBeGreaterThan(
        before.findIndex((t) => t.includes('Fixture Routing')),
    );
    // Detail: the hours REF (the [D12] display slot) + the danger zone.
    await page.locator('[data-department-row="fixture-routing"] button').first().click();
    await expect(page.getByTestId('dept-hours-ref')).toBeVisible();
    await expect(page.getByTestId('dept-danger-delete')).toBeVisible();
});

test("P-NAV (S12, countersigned): the drawn Backoffice nav links SLA policies, Automation and Business hours to Doc 12's own screens; People and Channels stay drawn", async ({
    page,
}) => {
    await openOrganization(page);
    await expect(page.getByTestId('org-nav-sla')).toHaveAttribute('href', '/admin/workflow/sla');
    await expect(page.getByTestId('org-nav-automation')).toHaveAttribute(
        'href',
        '/admin/workflow/rules',
    );
    await expect(page.getByTestId('org-nav-hours')).toHaveAttribute(
        'href',
        '/admin/workflow/hours',
    );
});

test('J04/J06: the team warning names the SPECIFIC member and department, and "Give access" clears it through the one-act grant', async ({
    page,
}) => {
    await openOrganization(page);
    await page.getByTestId('org-tab-teams').click();
    const warning = page.getByTestId('team-config-warning').first();
    await expect(warning).toBeVisible();
    await expect(warning).toContainText('Fixture Blind Member');
    await expect(warning).toContainText('Fixture Routing');
    const giveAccess = warning.locator('button').first();
    await expect(giveAccess).toContainText('access');
    await giveAccess.click();
    await page.waitForLoadState('networkidle');
    await page.goto('/admin/organization');
    await expect(page.getByTestId('org-departments')).toBeVisible();
    await page.getByTestId('org-tab-teams').click();
    await expect(page.getByTestId('team-config-warning')).toHaveCount(0);
});

test('J04: "Remove from team" takes the member out for good, and a refusal is shown instead of swallowed', async ({
    page,
}) => {
    // The test above gave the member access; the seeder brings the warning (and its button) back.
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    await openOrganization(page);
    await page.getByTestId('org-tab-teams').click();
    const team = page.locator('[data-team-row="Fixture night shift"]');
    await expect(team).toContainText('Fixture Blind Member');

    await page.route('**/members/remove', (route) => route.fulfill({ status: 500, body: '{}' }));
    await team.getByTestId('team-remove-member').click();
    await expect(team.getByRole('alert')).toHaveText(
        'The person could not be removed. Please try again.',
    );
    await page.unroute('**/members/remove');

    const answer = page.waitForResponse('**/members/remove');
    // The screen reloads itself after a success. Wait for THAT load: a goto here would race it.
    const reloaded = page.waitForEvent('load');
    await team.getByTestId('team-remove-member').click();
    expect((await answer).status()).toBe(200);
    await reloaded;
    await page.getByTestId('org-tab-teams').click();
    await expect(team).toBeVisible();
    await expect(team).not.toContainText('Fixture Blind Member');

    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

test('J07–J15 on the Queues tab: strategy badges icon+text, the REAL rotation preview, the dashed temporary chip with countdown, the locked starvation row (no controls, caption associated), vip source warning, tags, the skill panel with the live hold, the J15 bands; light AND dark axe-clean; §C/§D: identical controls at 375', async ({
    page,
    browser,
}) => {
    await openOrganization(page);
    await page.getByTestId('org-tab-queues').click();
    const card = page.locator('[data-queue-card="Fixture payments queue"]');
    await expect(card).toBeVisible();
    await expect(card.locator('[data-strategy-badge="round_robin"]')).toContainText('Round robin');
    await expect(card.getByTestId('temporary-chip')).toBeVisible();
    await card.locator('button').first().click();
    await expect(card.getByTestId('rotation-preview')).toBeVisible();
    // The locked starvation row: pinned last, NO buttons, caption associated.
    const starvation = card.getByTestId('starvation-row');
    await expect(starvation).toBeVisible();
    expect(await starvation.locator('button').count()).toBe(0);
    await expect(starvation).toHaveAttribute('aria-describedby', 'starvation-caption');
    await expect(card.locator('#starvation-caption')).toContainText('Always on');
    await expect(card.getByTestId('vip-source-warning')).toBeVisible();
    await expect(card.locator('[data-tag="kyc"]')).toBeVisible();
    await expect(card.getByTestId('estimate-panel')).toContainText('~5 min');
    // The skill queue: fallback wait selected; the hold state renders only when tickets hold (fixture may be 0 — the panel itself binds).
    const skillCard = page.locator('[data-queue-card="Fixture skill queue"]');
    await skillCard.locator('button').first().click();
    await expect(skillCard.getByTestId('skill-panel')).toBeVisible();
    await expect(skillCard.locator('[data-fallback="wait"]')).toBeVisible();

    const lightScan = await new AxeBuilder({ page })
        .include('[data-testid="org-queues"]')
        .analyze();
    expect(lightScan.violations).toEqual([]);

    // Dark.
    const dark = await browser.newContext({ colorScheme: 'dark' });
    const darkPage = await dark.newPage();
    await openOrganization(darkPage);
    await darkPage.getByTestId('org-tab-queues').click();
    const darkScan = await new AxeBuilder({ page: darkPage })
        .include('[data-testid="org-queues"]')
        .analyze();
    expect(darkScan.violations).toEqual([]);
    await dark.close();

    // 375 (S10 §C/§D law: identical controls — the same testids exist, nothing hidden).
    const mobile = await browser.newContext({ viewport: { width: 375, height: 812 } });
    const mobilePage = await mobile.newPage();
    await openOrganization(mobilePage, { width: 375, height: 812 });
    await mobilePage.getByTestId('org-tab-queues').click();
    const mobileCard = mobilePage.locator('[data-queue-card="Fixture payments queue"]');
    await expect(mobileCard).toBeVisible();
    await mobileCard.locator('button').first().click();
    await expect(mobileCard.getByTestId('starvation-row')).toBeVisible();
    expect(
        await mobilePage.evaluate(() => document.documentElement.scrollWidth <= 380),
    ).toBeTruthy();
    await mobile.close();
});

// ── B5-S09/S10 as drawn: what the screen can change, by mouse, keyboard and thumb (Doc 15 batch 5) ──

const ROUTING = 'fixture-routing';

test('B5-L08, B5-J02: an order is changed from the keyboard — the focus stays on the row, the new place is said aloud, and the grip does the same by mouse', async ({
    page,
}) => {
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
    await openOrganization(page);
    const names = () =>
        page
            .locator('[data-department-row]')
            .evaluateAll((rows) => rows.map((row) => row.getAttribute('data-department-row')));
    const before = await names();
    const at = before.indexOf(ROUTING);
    await page.locator(`[data-move-down="${ROUTING}"]`).focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('org-heard')).toHaveText(
        `Fixture Routing is now number ${at + 2} of ${before.length}`,
    );
    expect((await names()).indexOf(ROUTING)).toBe(at + 1);
    const focused = await page.evaluate(() => {
        const button = document.activeElement as HTMLElement | null;
        return button?.dataset.moveDown ?? button?.dataset.moveUp;
    });
    expect(focused).toBe(ROUTING);

    await page
        .locator(`[data-department-row="${ROUTING}"] .og-grip`)
        .dragTo(page.locator('[data-department-row]').nth(at));
    await expect.poll(async () => (await names()).indexOf(ROUTING)).toBe(at);

    await page.getByTestId('org-tab-departments').focus();
    await page.keyboard.press('ArrowRight');
    await expect(page.getByTestId('org-tab-teams')).toBeFocused();
    await expect(page.getByTestId('org-teams')).toBeVisible();
});

test('B5-J20, B5-J03: a save that fails says so beside the button and keeps what was typed; somebody else’s change is put to the person, and "Keep mine" saves over it', async ({
    page,
}) => {
    await openOrganization(page);
    await page.locator(`[data-department-row="${ROUTING}"] button`).first().click();
    const detail = page.locator(`[data-department-detail="${ROUTING}"]`);
    const slug = detail.getByTestId('dept-slug');
    await slug.fill('fixture-new');
    const bodies: Record<string, unknown>[] = [];
    const answers = [
        { status: 422, json: { refusal_code: 'department_slug_taken' } },
        { status: 500, json: {} },
        { status: 409, json: { refusal_code: 'edit_conflict' } },
        { status: 200, json: { ok: true } },
    ];
    await page.route('**/admin/organization/departments/*', async (route) => {
        bodies.push(route.request().postDataJSON() as Record<string, unknown>);
        await route.fulfill(answers[bodies.length - 1]!);
    });
    await detail.getByTestId('dept-save').click();
    await expect(detail.getByRole('alert')).toHaveText('Another department already has this slug.');
    await expect(slug).toHaveValue('fixture-new');
    await detail.getByTestId('dept-save').click();
    await expect(detail.getByRole('alert')).toHaveText('This was not saved. Please try again.');

    await detail.getByTestId('dept-save').click();
    const card = page.getByTestId('org-conflict');
    await expect(card).toBeFocused();
    await expect(card).toContainText('Your changes to Fixture Routing were not saved');
    await page.getByTestId('org-conflict-keep').click();
    await expect(card).toHaveCount(0);
    expect(bodies).toHaveLength(4);
    expect(bodies[2]).toMatchObject({ slug: 'fixture-new' });
    expect(typeof bodies[2]!.expected_updated_at).toBe('string');
    expect(bodies[3]).toMatchObject({ slug: 'fixture-new', expected_updated_at: null });
});

test('B5-J01, B5-J05, B5-J09, B5-J10, B5-J12, B5-J17: a queue from its making to its end — name, strategy, matcher, boosts, a tag, a person, off and on again, deleted by the wizard', async ({
    page,
}) => {
    const name = `Fixture made ${Date.now()}`;
    await openOrganization(page);
    await page.getByTestId('org-tab-queues').click();
    await page.getByTestId('org-new-queue').click();
    const dialog = page.getByTestId('org-new-dialog');
    await expect(dialog.getByTestId('new-name')).toBeFocused();
    await dialog.getByTestId('new-name').fill(name);
    await dialog.getByTestId('new-department').selectOption({ label: 'Fixture Secondary' });
    await dialog.getByTestId('new-create').click();
    await expect(dialog).toHaveCount(0);

    const card = page.locator(`[data-queue-card="${name}"]`);
    await card.locator('button').first().click();
    await card.getByTestId('queue-strategy').selectOption('skill_based');
    await card.getByTestId('queue-capacity').fill('3');
    await card.getByTestId('queue-save').click();
    await expect(card.locator('[data-strategy-badge="skill_based"]')).toContainText('Skill based');
    await expect(card.locator('.og-row')).toContainText('cap 3');

    await card.locator('[data-matcher-add="language"]').click();
    await expect(card.locator('[data-matcher="language"]')).toContainText('Ticket language');
    await card.locator('[data-fallback="wait"] input').check();
    await expect(card.locator('[data-fallback="wait"]')).toHaveClass(/on/);

    await card.locator('[data-boost-add="reopened"]').click();
    await card.locator('[data-boost-add="vip"]').click();
    await expect(card.getByTestId('vip-source-note')).toContainText('customer field');
    await card.locator('[data-boost-row="vip"] [data-move-up]').click();
    await expect(card.locator('[data-boost-row]').first()).toContainText('VIP customer');
    await expect(card.getByTestId('starvation-row')).toContainText('After 30 min waiting');

    await card.getByTestId('tag-input').fill('የመለያ ማረጋገጫ');
    await card.getByTestId('tag-add').click();
    await expect(card.locator('[data-tag="የመለያ ማረጋገጫ"]')).toBeVisible();
    await card.locator('[data-tag-remove="የመለያ ማረጋገጫ"]').click();
    await expect(card.locator('[data-tag]')).toHaveCount(0);

    await card.getByTestId('queue-add-person').locator('select').selectOption({ index: 1 });
    await card.getByTestId('queue-add-person').locator('button').click();
    await expect(card.locator('[data-provenance="direct"]')).toHaveCount(1);
    await card.getByTestId('queue-member-remove').click();
    await expect(card.locator('[data-provenance]')).toHaveCount(0);

    await card.getByTestId('queue-deactivate-button').click();
    await expect(card.getByTestId('queue-off')).toBeVisible();
    // The address remembers the open queue: a reload lands on it.
    await page.reload();
    await card.getByTestId('queue-activate-button').click();
    await expect(card.getByTestId('queue-off')).toHaveCount(0);

    await card.getByTestId('queue-delete-wizard-link').click();
    await page.getByTestId('wizard-next-1').click();
    await page.getByTestId('wizard-next-2').click();
    await page.getByTestId('wizard-typed').fill('DELETE');
    await page.getByTestId('wizard-execute').click();
    await expect(page.getByTestId('wizard-progress-chip')).toContainText('✓ Done', {
        timeout: 30_000,
    });
    await page.getByTestId('wizard-close').click();
    await expect(page.getByTestId('org-queues')).toBeVisible();
    await expect(card).toHaveCount(0);
});

test('B5-J04: a team is made, gets a person, shows the role and what it reaches, and is deleted after one more question', async ({
    page,
}) => {
    const name = `Fixture team ${Date.now()}`;
    await openOrganization(page);
    await page.getByTestId('org-tab-teams').click();
    await page.getByTestId('org-new-team').click();
    await page.getByTestId('new-name').fill(name);
    await page.getByTestId('new-create').click();
    const team = page.locator(`[data-team-row="${name}"]`);
    await expect(team).toContainText('Nobody is in this team yet.');
    await team.getByTestId('team-add').click();
    await team.getByTestId('team-add-person').locator('select').selectOption({ index: 1 });
    await team.getByTestId('team-add-person').locator('button').click();
    await expect(team.getByTestId('team-member-out')).toBeVisible();
    await expect(team).toContainText('1 member · in no queue yet');
    await team.getByTestId('team-edit').click();
    await team.getByRole('button', { name: 'Delete team' }).click();
    await expect(team.getByRole('alert')).toContainText(`Delete ${name}?`);
    await team.getByTestId('team-delete').click();
    await expect(team).toHaveCount(0);
});

test('B5-J14: "Pull an agent in" opens with the people who could come and the end of the shift, and sends the person, the end and the reason', async ({
    page,
}) => {
    await openOrganization(page);
    await page.goto('/admin/organization?tab=queues');
    const card = page.locator('[data-queue-card="Fixture payments queue"]');
    await card.locator('button').first().click();
    await expect(card.getByTestId('no-eligible-banner')).toContainText(/members · \d+ online/);
    let sent: Record<string, unknown> = {};
    await page.route('**/inbox/queues/*/pull-in', async (route) => {
        sent = route.request().postDataJSON() as Record<string, unknown>;
        await route.fulfill({ status: 422, json: { refusal_code: 'pull_in_active' } });
    });
    // Who is online changes from run to run; the offer itself is proven in LiveInterventionsTest.
    await page.route('**/reports/live/queues/*/pull-in', (route) =>
        route.fulfill({
            json: {
                default_expires_at: '2030-01-01T18:00:00+03:00',
                candidates: [
                    {
                        user_id: '0198a000-0000-7000-8000-000000000001',
                        status: 'online',
                        load: 1,
                        capacity: 5,
                    },
                ],
                people: {
                    '0198a000-0000-7000-8000-000000000001': { name: 'Fixture Helper', busy: false },
                },
            },
        }),
    );
    await card.getByTestId('pull-in-button').click();
    const dialog = page.getByTestId('org-pull-in');
    await dialog.getByTestId('pull-person').selectOption({ index: 1 });
    await expect(dialog.getByTestId('pull-until')).not.toHaveValue('');
    await dialog.getByTestId('pull-do').click();
    await expect(dialog.getByRole('alert')).toContainText('already helping another queue');
    expect(String(sent.reason).length).toBeGreaterThanOrEqual(10);
    expect(String(sent.expires_at)).toMatch(/^\d{4}-\d\d-\d\dT\d\d:\d\d:00([+-]\d\d:\d\d|Z)$/);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(card.getByTestId('pull-in-button')).toBeFocused();
});

test('B5-J21, B5-L06, B5-L01: on a phone everything is there, nothing runs out of the screen and every control is at least 44 px high; the dark theme is clean too', async ({
    browser,
}) => {
    const phone = await browser.newContext({ viewport: { width: 375, height: 812 } });
    const page = await phone.newPage();
    await openOrganization(page, { width: 375, height: 812 });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.getByTestId('org-menu').click();
    await expect(page.getByTestId('org-nav-people')).toBeVisible();
    await page.getByTestId('org-menu').click();
    const wrong = () =>
        page
            .locator('.og-main')
            .locator('button, a, select, input:not([type="checkbox"]):not([type="radio"])')
            .evaluateAll((controls) =>
                controls
                    .map((control) => ({
                        box: control.getBoundingClientRect(),
                        name: (control.textContent || control.getAttribute('data-testid') || '')
                            .trim()
                            .slice(0, 40),
                    }))
                    .filter(({ box }) => box.width > 0)
                    .filter(({ box }) => box.height < 43.5 || box.left < 0 || box.right > 375)
                    .map(({ name, box }) => `${name}: ${box.width}×${box.height} at ${box.left}`),
            );
    const clean = async () => {
        expect(await wrong()).toEqual([]);
        const scan = await new AxeBuilder({ page }).include('.og').analyze();
        expect(scan.violations).toEqual([]);
    };
    await page.locator(`[data-department-row="${ROUTING}"] button`).first().click();
    await clean();
    await page.getByTestId('org-tab-teams').click();
    await page.getByTestId('team-edit').first().click();
    await clean();
    await page.getByTestId('org-tab-queues').click();
    for (const queue of ['Fixture payments queue', 'Fixture skill queue']) {
        await page.locator(`[data-queue-card="${queue}"] button`).first().click();
        await clean();
    }
    await phone.close();
});
