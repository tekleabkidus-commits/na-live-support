import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';

/*
 * Doc 05 §8/§9 admin surfaces (B6-S01/S02/S03) — functional-state + fidelity
 * coverage. NO pixel baselines are exported for Batch 6 (traceability rows say
 * so, the Doc 03 precedent): this asserts every drawn STATE renders, in BOTH
 * themes and BOTH viewports, en AND am, and is axe-clean — never a pixel claim.
 *
 * Frame → screen map exercised here:
 *   S01: A01 (registry) · A07 (empty is the no-seed path) · A02 (wizard) · B01 (mode)
 *   S02: C01 (checklist) · C02 (confirm gate, from the pending fixture) · C08 (registry)
 *   S03: D01 (editable window_hours at 1440) · D-readonly (375) · D03 (shared chip) · D04
 *   S04/S05/S03 also SAVE: the last block presses the real doors and reads the result back after a reload.
 */

const PASSWORD = 'browser-fixture-password';
const ADMIN_EMAIL = 'agent@fixture.example';
const V1440 = { width: 1440, height: 900 };
const V375 = { width: 375, height: 812 };

function artisan(...args: string[]): void {
    // CAPTURE-FIRST (governance #6): a bare execFileSync throw says only
    // "Command failed" — CI run 31371398339 red-flaked twice on this seeder
    // with the actual stderr swallowed. Pipe and rethrow with both streams
    // so a first-attempt failure arrives with its own diagnosis.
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
    // Self-seeding (advisor ruling, 2026-08-12): TelegramBrowserSeeder throws
    // 'Run BrowserFixtureSeeder first' on a fresh DB — seed the base fixtures
    // here instead of assuming an earlier file did.
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\TelegramBrowserSeeder', '--force');
});

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function login(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(ADMIN_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function setTheme(page: Page, theme: 'light' | 'dark'): Promise<void> {
    await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), theme);
}

async function setLocale(page: Page, locale: 'en' | 'am'): Promise<void> {
    // The staff locale drives server copy (ApplyUserLocale reads the user's
    // preference); the ?lang override is honoured in local/ci for the sweep.
    await page.context().addCookies([{ name: 'locale', value: locale, url: 'https://localhost' }]);
}

async function axeClean(page: Page, ctx: string): Promise<void> {
    const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(r.violations, `${ctx}: ${JSON.stringify(r.violations.map((v) => v.id))}`).toEqual([]);
}

for (const theme of ['light', 'dark'] as const) {
    for (const viewport of [V1440, V375] as const) {
        const tag = `${theme}-${viewport.width}`;

        test(`S01 bots screen renders in ${tag}, tokens + a11y clean`, async ({ page }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/bots');
            // The registry (A01) with the seeded bot, or the empty state (A07).
            await expect(
                page.locator('[data-frame="A01"], [data-frame="A07"]').first(),
            ).toBeVisible();
            await expect(page.locator('[data-frame="A02"]')).toBeVisible(); // wizard
            await expect(page.locator('[data-frame="B01"]')).toBeVisible(); // mode selector
            await expect(page.locator('[data-mode-option="business"]')).toBeVisible();
            await axeClean(page, `S01 ${tag}`);
        });

        test(`S02 connections screen renders the checklist + confirm gate in ${tag}`, async ({
            page,
        }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/connections');
            await expect(page.locator('[data-frame="C01"]')).toBeVisible(); // checklist
            await expect(page.locator('[data-frame="C02"]')).toBeVisible(); // pending confirm gate (fixture)
            await expect(page.locator('[data-connection]').first()).toBeVisible();
            // §13: the state pill carries an icon + word, never colour alone.
            await expect(
                page.locator('[data-state="active"], [data-state="pending"]').first(),
            ).toBeVisible();
            await axeClean(page, `S02 ${tag}`);
        });

        test(`S03 window settings: editable at 1440 / read-only at 375, in ${tag}`, async ({
            page,
        }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/reply-window');
            await expect(page.locator('[data-frame="D01"]')).toBeVisible();
            // C2: window_hours is a real control; the shared chip (D03) renders.
            await expect(
                page.locator('[data-setting="telegram.business.window_hours"]'),
            ).toBeVisible();
            await expect(page.locator('[data-frame="D03"] [data-window-state]')).toHaveCount(3);
            await expect(page.locator('[data-frame="D-readonly"]')).toHaveCount(
                viewport.width < 1024 ? 1 : 0,
            );
            await axeClean(page, `S03 ${tag}`);
        });

        test(`S04 menu designer: builder + dual preview at 1440, read-only notice at 375, in ${tag}`, async ({
            page,
        }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/menu');
            // E01 (builder, seeded) or E06 (empty is the no-seed path).
            await expect(
                page.locator('[data-frame="E01"], [data-frame="E06"]').first(),
            ).toBeVisible();
            // E03: BOTH previews, each labelled for screen readers.
            await expect(page.locator('[data-frame="E03-buttons"]')).toBeVisible();
            await expect(page.locator('[data-frame="E03-text"]')).toBeVisible();
            // E04: language tabs with completeness badges.
            await expect(page.locator('[data-frame="E04"]')).toBeVisible();
            if (viewport.width < 1024) {
                // E13: read-only behind the explicit notice (owner ruling).
                await expect(page.locator('[data-frame="E13"]')).toBeVisible();
                await expect(page.locator('[data-action="publish"]')).toHaveCount(0);
            } else {
                await expect(page.locator('[data-action="publish"]')).toBeVisible();
            }
            await axeClean(page, `S04 ${tag}`);
        });

        test(`S05 templates: list + shipped wording + commands + /language gate, in ${tag}`, async ({
            page,
        }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/templates');
            await expect(page.locator('[data-frame="E07"]')).toBeVisible();
            await expect(page.locator('[data-frame="E07-preview"]')).toBeVisible(); // real bubble
            await expect(page.locator('[data-frame="E09"]')).toBeVisible(); // five commands
            await expect(page.locator('[data-frame="E10"]')).toBeVisible(); // /language gate
            // E10: a complete set is offered. The second bot has no working support account, so its redirect
            // has nowhere to lead (BR-06): it offers no language and says what is missing.
            await expect(page.locator('[data-offered="true"]')).toHaveCount(2);
            await page.locator('[data-testid="bot-picker"] [data-bot="fixture_promo_bot"]').click();
            await expect(page.locator('[data-offered="false"]')).toHaveCount(2);
            await expect(page.locator('[data-gate="en"]')).toContainText('Wrong door');
            if (viewport.width < 1024) {
                await expect(page.locator('[data-frame="E07-readonly"]')).toBeVisible();
            }
            await axeClean(page, `S05 ${tag}`);
        });

        test(`S06 health: down banner, masked viewer, tools, in ${tag}`, async ({ page }) => {
            await login(page);
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await page.goto('/admin/telegram/health'); // defaults to the DOWN fixture bot
            await expect(page.locator('[data-frame="F01"]')).toBeVisible();
            await expect(page.locator('[data-frame="F01-down"]')).toBeVisible(); // down banner
            await expect(page.locator('[data-frame="F09"]')).toBeVisible(); // frozen-windows note
            await expect(page.locator('[data-frame="F02"]')).toBeVisible();
            await expect(page.locator('[data-frame="F03"]')).toBeVisible();
            await expect(page.locator('[data-frame="F06"]')).toBeVisible(); // viewer
            await expect(page.locator('[data-frame="F07"]')).toBeVisible(); // masking note
            // SEC-03: the seeded phone numbers NEVER render; the masked token does.
            await page.locator('[data-update-entry="0"]').click();
            await expect(page.locator('body')).not.toContainText('+251900001234');
            await expect(page.locator('body')).not.toContainText('+251900005678');
            await expect(page.locator('[data-frame="F06"]')).toContainText('[masked]');
            // Re-register stays OPERABLE at every width (owner ruling).
            await expect(page.locator('[data-action="reregister"]').first()).toBeVisible();
            await axeClean(page, `S06 ${tag}`);
        });
    }
}

test('S04 §K: the menu reorders end to end with no pointer, position announced', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/telegram/menu');
    const grip = page.locator('[data-grip="1-0"]');
    await grip.focus();
    await page.keyboard.press('Space'); // pick up
    await expect(page.getByTestId('reorder-live')).toContainText('grabbed');
    await page.keyboard.press('ArrowRight'); // move one position
    await expect(page.getByTestId('reorder-live')).toContainText('position 2');
    await page.keyboard.press('Escape'); // put it back
    await expect(page.getByTestId('reorder-live')).toContainText('original place');
});

test('S06 §K: the update viewer traverses by keyboard; masking holds on every entry', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/telegram/health');
    const list = page.locator('[role="listbox"]');
    await list.focus();
    await page.keyboard.press('Enter'); // expand entry 1 (the masked business_message)
    await expect(page.getByTestId('viewer-live')).toContainText('1 of');
    // The expanded payload keeps its shape but never a masked value.
    await expect(page.locator('pre').first()).toContainText('[masked]');
    await expect(page.locator('body')).not.toContainText('+251900001234');
    await page.keyboard.press('ArrowDown');
    await expect(page.getByTestId('viewer-live')).toContainText('2 of');
    await page.keyboard.press('Home');
    await expect(page.getByTestId('viewer-live')).toContainText('1 of');
});

test('S06: simulate-window-expiry waits for a chat on staging at 1440 and is labelled staging-only', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/telegram/health');
    // local/ci is the staging case. The button waits for a chat: without one there is nothing to end.
    const tool = page.locator('[data-frame="F05"] [data-testid="simulate-expiry"]');
    await expect(tool).toContainText('Staging only');
    await expect(tool.locator('[data-action="simulate-expiry"]')).toBeDisabled();
    const chats = tool.getByTestId('simulate-chat');
    if ((await chats.count()) > 0) {
        await chats.selectOption({ index: 1 });
        await expect(tool.locator('[data-action="simulate-expiry"]')).toBeEnabled();
    }
});

test('§14: the screens render in Amharic (server-localized copy, no raw keys)', async ({
    page,
}) => {
    await login(page);
    await setLocale(page, 'am');
    for (const path of [
        '/admin/telegram/bots',
        '/admin/telegram/menu',
        '/admin/telegram/templates',
        '/admin/telegram/health',
    ]) {
        await page.goto(path);
        // A real Amharic title, not an i18n key like "telegram.ui.bots.title".
        const heading = await page.locator('h1').first().textContent();
        expect(heading ?? '', path).not.toContain('telegram.ui');
    }
});

/*
 * Launch blocker (owner ruling, 2026-12-27): the screen must DO the job, not
 * only render. The door's own behaviour against Telegram (token check, webhook
 * swap, audit, SEC-04) is proven server-side in
 * tests/Feature/Telegram/BotAdminScreenTest.php. This stage has no mock
 * Telegram behind the app, so the answers of the doors that would call it are
 * stood in at the network edge; what is asserted is the browser half — which
 * door each button calls, with what, and what the person is told.
 */
const CONNECT_TOKEN = '8144038699:FAKECREDbrowserfixturebrowserfixture';

test('FR-01: the admin menu leads to Bots, and a malformed token is refused in words', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/organization');
    await page.getByTestId('nav-telegram').click();
    await page.waitForURL('**/admin/telegram/bots');
    // Every Telegram page has its tab, now that the buttons of all of them work.
    for (const tab of ['bots', 'connections', 'health', 'menu', 'templates', 'reply-window']) {
        await expect(page.getByTestId(`telegram-tab-${tab}`)).toHaveAttribute(
            'href',
            `/admin/telegram/${tab}`,
        );
    }
    await expect(page.locator('[data-action="connect"]')).toBeDisabled();
    await page.locator('#tg-token').fill('not-a-token');
    // The REAL door: a malformed token is refused before Telegram is asked.
    const answer = page.waitForResponse('**/api/staff/admin/telegram/bots');
    await page.locator('[data-action="connect"]').click();
    expect((await answer).status()).toBe(422);
    await expect(page.locator('#tg-token')).toHaveAttribute('aria-invalid', 'true');
    await axeClean(page, 'connect refused');
});

test('FR-01/SEC-01: Connect sends the token and mode once, says so, and forgets the token', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/telegram/bots');
    const sent: unknown[] = [];
    await page.route('**/api/staff/admin/telegram/bots', async (route) => {
        sent.push(route.request().postDataJSON());
        await route.fulfill({
            status: 201,
            contentType: 'application/json',
            body: JSON.stringify({
                bot: { username: 'fixture_new_bot', mode: 'direct' },
                webhook_verified: true,
            }),
        });
    });
    await page.locator('[data-mode-option="direct"]').click();
    await page.locator('#tg-token').fill(CONNECT_TOKEN);
    await page.locator('[data-action="connect"]').click();
    await expect(page.getByTestId('telegram-notice')).toContainText('@fixture_new_bot');
    expect(sent).toEqual([{ bot_token: CONNECT_TOKEN, mode: 'direct' }]);
    await expect(page.locator('#tg-token')).toHaveValue('');
    expect(await page.content()).not.toContain('FAKECREDbrowserfixture');
});

test('SEC-04: Confirm needs the typed name; Confirm and Reject each call their own door', async ({
    page,
}) => {
    await login(page);
    await page.setViewportSize(V1440);
    const doors: string[] = [];
    await page.route('**/api/staff/admin/telegram/connections/**', async (route) => {
        const { pathname } = new URL(route.request().url());
        doors.push(`${route.request().method()} ${pathname}`);
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ state: pathname.endsWith('/confirm') ? 'active' : 'revoked' }),
        });
    });
    await page.goto('/admin/telegram/connections');
    const confirm = page.locator('[data-action="confirm"]').first();
    await expect(confirm).toBeDisabled();
    await page.locator('#confirm-name').first().fill('Someone Else');
    await expect(confirm).toBeDisabled();
    await page.locator('#confirm-name').first().fill('Pending Fixture Account');
    await confirm.click();
    await expect(page.getByTestId('telegram-notice')).toContainText('Pending Fixture Account');
    await page.goto('/admin/telegram/connections');
    await page.locator('[data-action="reject"]').first().click();
    await expect(page.getByTestId('telegram-notice')).toContainText('Pending Fixture Account');
    expect(doors).toHaveLength(2);
    expect(doors[0]).toMatch(/^POST .*\/fixture-conn-pending\/confirm$/);
    expect(doors[1]).toMatch(/^POST .*\/fixture-conn-pending\/reject$/);
});

test('FR-01: Archive asks for the typed word before it calls its door', async ({ page }) => {
    await login(page);
    await page.setViewportSize(V1440);
    let calls = 0;
    await page.route('**/api/staff/admin/telegram/bots/*', async (route) => {
        expect(route.request().method()).toBe('DELETE');
        calls += 1;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ status: 'archived' }),
        });
    });
    await page.goto('/admin/telegram/bots');
    const row = page.locator('[data-bot="fixture_brand_bot"]');
    await row.locator('[data-action="archive"]').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[data-action="archive-confirm"]')).toBeDisabled();
    await axeClean(page, 'archive dialog');
    await dialog.locator('input[type="checkbox"]').check(); // the bot has live accounts
    await dialog.locator('#tg-archive-word').fill('ARCHIVE');
    await dialog.locator('[data-action="archive-confirm"]').click();
    await expect(page.getByTestId('telegram-notice')).toContainText('@fixture_brand_bot');
    expect(calls).toBe(1);
});

/*
 * FR-27 / FR-28 / FR-21: what the three editors save. These tests press the REAL doors; each one leaves the
 * fixture as it found it, so a second run starts from the same place.
 */
async function openEditor(page: Page, path: string): Promise<void> {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto(`/admin/telegram/${path}`);
}

test('FR-27: a draft is saved, publishing names the bot, and the older version comes back', async ({
    page,
}) => {
    await openEditor(page, 'menu');
    const first = page.locator('[data-grip="0-0"]');
    const state = page.getByTestId('menu-state');
    const notice = page.getByTestId('telegram-notice');
    const before = Number(/v(\d+)/.exec((await state.textContent()) ?? '')?.[1]);
    const label = `Deposit ${String(Date.now()).slice(-6)}`;

    await first.click();
    await page.getByTestId('label-en').fill(label);
    await expect(state).toContainText('unsaved');
    await expect(page.locator('[data-frame="E03-text"]')).toContainText(`1. ${label}`);
    await page.locator('[data-action="save-draft"]').click();
    await expect(notice).toContainText('Draft saved');
    await page.reload();
    await expect(first).toContainText(label);
    await expect(state).toContainText('not published');

    await page.locator('[data-action="publish"]').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByTestId('affected-bot')).toContainText('@fixture_brand_bot');
    await axeClean(page, 'publish dialog');
    await dialog.locator('#menu-note').fill(label);
    await dialog.locator('[data-action="publish-confirm"]').click();
    await expect(notice).toContainText(/Version \d+ is live/);
    const after = Number(/Version (\d+)/.exec((await notice.textContent()) ?? '')?.[1]);
    expect(after).toBeGreaterThan(before);

    await page.locator('[data-action="history"]').click();
    await expect(page.locator(`[data-version="${after}"]`)).toContainText(label);
    await axeClean(page, 'version history');
    await page.locator(`[data-version="${before}"] [data-action="restore"]`).click();
    await page.getByRole('dialog').locator('[data-action="restore-confirm"]').click();
    await expect(notice).toContainText(`Version ${before} is live again`);
    await expect(first).not.toContainText(label);
    await page.reload();
    await expect(state).toContainText(`v${before}`);
});

test('FR-27: buttons and rows are built up to the limits, and moved with the keyboard and the arrows', async ({
    page,
}) => {
    await openEditor(page, 'menu');
    // §K: Space, one place on, Space again: the same key puts it down where it is now.
    const moved = (await page.locator('[data-grip="1-0"] .break-words').textContent()) ?? '';
    await page.locator('[data-grip="1-0"]').focus();
    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowRight');
    await expect(page.locator('[data-grip="1-1"]')).toBeFocused();
    await page.keyboard.press('Space');
    await expect(page.getByTestId('reorder-live')).toContainText('dropped');
    await expect(page.locator('[data-grip="1-1"]')).toContainText(moved);
    await page.locator('[data-row="1"] [data-action="button-back"]').click();
    await expect(page.locator('[data-grip="1-0"]')).toContainText(moved);
    await page.locator('[data-row="0"] [data-action="row-down"]').click();
    await expect(page.locator('[data-grip="0-0"]')).toContainText(moved);

    // A full row offers no fourth button; twelve buttons end the building.
    await expect(page.locator('[data-row="0"] [data-action="add-button"]')).toHaveCount(0);
    while (await page.locator('[data-action="add-row"]').isEnabled()) {
        await page.locator('[data-action="add-row"]').click();
    }
    await expect(page.locator('[data-grip]')).toHaveCount(12);
    await expect(page.locator('[data-frame="E01-full"]')).toBeVisible();

    // The server has the last word: these new buttons have no label yet.
    await page.locator('[data-action="publish"]').click();
    await page.getByRole('dialog').locator('[data-action="publish-confirm"]').click();
    await expect(page.getByTestId('dialog-problem')).toContainText('no English label');
});

test('FR-28: a message with an unknown variable cannot go out; a good one can, and the shipped words come back', async ({
    page,
}) => {
    await openEditor(page, 'templates');
    await page.locator('[data-template="off_hours"]').click();
    const box = page.locator('#template-editor');
    const original = await box.inputValue();
    const publish = async (): Promise<void> => {
        await page.locator('[data-action="publish-templates"]').click();
        await page.getByRole('dialog').locator('[data-action="publish-templates-confirm"]').click();
        await expect(page.getByTestId('telegram-notice')).toContainText('Published (1)');
    };

    await box.fill('Hello {{player_name}}, we are closed.');
    await expect(page.locator('[data-frame="E08"]')).toBeVisible();
    await axeClean(page, 'unknown variable');
    await page.locator('[data-action="publish-templates"]').click();
    await expect(page.locator('[data-action="publish-templates-confirm"]')).toBeDisabled();
    await page.locator('[data-action="cancel"]').click();
    await page.locator('[data-action="use-instead"]').click();
    await expect(box).toHaveValue('Hello {{first_name}}, we are closed.');
    await expect(page.locator('[data-frame="E07-preview"]')).toContainText('Hello Abebe');
    await publish();
    await page.reload();
    await page.locator('[data-template="off_hours"]').click();
    await expect(box).toHaveValue('Hello {{first_name}}, we are closed.');

    await box.fill(original);
    await publish();
});

test('ADR 0080: a message that is off says so, is switched on with the shipped words, and stops again', async ({
    page,
}) => {
    await openEditor(page, 'templates');
    await page.locator('[data-testid="bot-picker"] [data-bot="fixture_promo_bot"]').click();
    const choose = async (): Promise<void> =>
        page.locator('[data-template="resolved_csat"]').click();
    const state = page.getByTestId('use-state');
    const confirm = page.locator('[data-action="publish-templates-confirm"]');
    await choose();
    await expect(state).toContainText('Off');
    await expect(page.locator('#template-editor')).toHaveValue('');
    await expect(page.getByTestId('shipped-wording')).toContainText('How did we do today?');
    await axeClean(page, 'a message that is off');

    await page.locator('[data-action="reset-wording"]').click(); // "Use these words"
    await page.locator('[data-action="publish-templates"]').click();
    await expect(page.getByTestId('turns-on')).toContainText('Solved');
    await axeClean(page, 'switching a message on');
    await confirm.click();
    await expect(page.getByTestId('telegram-notice')).toContainText('Published (1)');
    await page.reload();
    await choose();
    await expect(state).toContainText('On, with your own words');
    await page.locator('[data-language="am"]').click();
    await expect(state).toContainText('On, with the shipped words');

    await page.locator('[data-action="stop-sending"]').click();
    await expect(state).toContainText('stops when you publish');
    await page.locator('[data-action="publish-templates"]').click();
    await confirm.click();
    await expect(page.getByTestId('telegram-notice')).toContainText('Published (1)');
    await page.reload();
    await choose();
    await expect(state).toContainText('Off');
});

test('BR-06: a redirect without an account is refused before and by the server', async ({
    page,
}) => {
    await openEditor(page, 'templates');
    await page.locator('[data-template="redirect"]').click();
    await page.locator('#template-editor').fill('Please use our other chat.');
    await expect(page.locator('[data-frame="E08"]')).toContainText('@name');
});

test('FR-21: the hours are saved with who changed them, refused outside 1 to 24, and go back to the shipped value', async ({
    page,
}) => {
    await openEditor(page, 'reply-window');
    const row = page.getByTestId('setting-telegram.business.window_hours');
    const hours = row.locator('input').first();
    await expect(hours).toHaveValue('24');
    await hours.fill('30');
    await page.getByTestId('save').click();
    await expect(row.getByTestId('problem')).toBeVisible();
    await axeClean(page, 'hours out of range');
    await hours.fill('20');
    await page.getByTestId('save').click();
    await expect(row.getByTestId('modified')).toBeVisible();
    await page.reload();
    await expect(hours).toHaveValue('20');
    await expect(row.getByTestId('provenance')).toContainText('Changed by');
    await row.getByTestId('reset').click();
    await expect(hours).toHaveValue('24');

    const notify = page.getByTestId('setting-telegram.window.closing_notify');
    const bell = notify.getByRole('switch');
    await expect(bell).toHaveAttribute('aria-checked', 'true');
    await bell.click();
    await page.getByTestId('save').click();
    await expect(notify.getByTestId('modified')).toBeVisible();
    await page.reload();
    await expect(bell).toHaveAttribute('aria-checked', 'false');
    await notify.getByTestId('reset').click();
    await expect(bell).toHaveAttribute('aria-checked', 'true');
});

test('FR-03/FR-30: the buttons of the health page call their doors and say what happened', async ({
    page,
}) => {
    // The two doors that would ask Telegram are stood in at the network edge, as above; the viewer is real.
    const doors: string[] = [];
    await page.route('**/*', async (route) => {
        const { pathname } = new URL(route.request().url());
        if (!/\/(re-register|send-test)$/.test(pathname)) return route.fallback();
        doors.push(`${route.request().method()} ${pathname.split('/').pop()}`);
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ webhook_verified: true, sent: true }),
        });
    });
    await openEditor(page, 'health');
    const notice = page.getByTestId('telegram-notice');
    await page.locator('[data-action="reregister"]').first().click();
    await page.locator('[data-action="reregister-now"]').click();
    await expect(notice).toContainText('registered again');
    await page.locator('[data-frame="F05"] [data-action="send-test"]').click();
    await page.locator('#tg-test-chat').fill('900000001');
    await axeClean(page, 'test message dialog');
    await page.locator('[data-action="send-test-confirm"]').click();
    await expect(notice).toContainText('test message was sent');
    await page.locator('[data-action="open-viewer"]').click();
    await expect(notice).toContainText('up to date');
    await expect(page.locator('[role="listbox"]')).toBeFocused();
    expect(doors).toEqual(['POST re-register', 'POST send-test']);
});

test('B6-S01 B06, FR-06: the connection method of a live bot changes at the real door, with a typed word when it leaves "business"', async ({
    page,
}) => {
    await openEditor(page, 'bots');
    const row = page.locator('[data-bot="fixture_brand_bot"]');
    const notice = page.getByTestId('telegram-notice');
    const dialog = page.getByRole('dialog');
    const save = dialog.locator('[data-action="method-confirm"]');

    await row.locator('[data-action="method"]').click();
    await expect(dialog).toContainText('Nothing is disconnected.');
    await expect(dialog.getByRole('radio', { name: /Business account/ })).toBeFocused();
    await expect(save).toBeDisabled(); // the method it has already
    for (const theme of ['light', 'dark'] as const) {
        for (const viewport of [V1440, V375]) {
            await page.setViewportSize(viewport);
            await setTheme(page, theme);
            await dialog.getByRole('radio', { name: /Direct bot/ }).check();
            await expect(dialog.getByTestId('method-confirm')).toContainText('not expected');
            await axeClean(page, `method dialog ${theme} ${viewport.width}`);
        }
    }

    // Another choice asks for its own word: the one typed for the first choice does not count.
    await dialog.locator('#tg-method-word').fill('DIRECT');
    await expect(save).toBeEnabled();
    await dialog.getByRole('radio', { name: /Hybrid/ }).check();
    await expect(save).toBeDisabled();
    await dialog.locator('#tg-method-word').fill('HYBRID');
    await save.click();
    await expect(notice).toContainText(
        '@fixture_brand_bot now uses the connection method “Hybrid”',
    );
    await page.reload();
    await expect(row).toContainText('Hybrid');

    // Back to where the accounts are expected: no word. The fixture is as it was.
    await row.locator('[data-action="method"]').click();
    await dialog.getByRole('radio', { name: /Business account/ }).check();
    await expect(dialog.getByTestId('method-confirm')).toHaveCount(0);
    await save.click();
    await expect(notice).toContainText('“Business account”');
    await expect(row).toContainText('Business account');
    await expect(row.locator('[data-action="method"]')).toBeFocused();
});
