// Doc 12 SEC-02 / EC-13 — the webhook destinations screen (frozen B9-S13 M05, the show-once box B7-S07 G04).
// The destinations are made through the screen by the proofs themselves; each name carries [WH] and a number.
import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Locator, type Page } from '@playwright/test';

const PAGE = '/admin/workflow/webhook-destinations';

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
function tinker(code: string): void {
    artisan(
        'tinker',
        '--execute',
        `use Illuminate\\Support\\Facades\\DB;
$t = DB::connection('pgsql_platform')->table('tenants')->where('name','Fixture Operator A')->value('id');
DB::statement("SELECT set_config('app.tenant_id', ?, false)", [(string) $t]);
${code}`,
    );
}
function setAgentLocale(locale: 'en' | 'am'): void {
    tinker(
        `DB::table('users')->where('email','agent@fixture.example')->update(['locale' => '${locale}']);`,
    );
}

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
});
test.beforeEach(() => artisan('auth:session-inspect', 'clear-throttle'));
test.afterAll(() => setAgentLocale('en'));

async function open(page: Page, width = 1440, height = 900): Promise<void> {
    await page.setViewportSize({ width, height });
    await page.goto('/login');
    await page.locator('#login-email').fill('agent@fixture.example');
    await page.locator('#login-password').fill('browser-fixture-password');
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.goto(PAGE);
    await expect(page.getByTestId('wf-webhook-check')).toBeVisible();
}
async function add(page: Page, name: string, url: string): Promise<string> {
    await page.getByTestId('wf-webhook-new').click();
    await page.getByTestId('wf-webhook-name').fill(name);
    await page.getByTestId('wf-webhook-url').fill(url);
    await page.getByTestId('wf-webhook-create').click();
    await expect(page.getByTestId('wf-webhook-secret')).toBeVisible();
    return (await page.getByTestId('wf-webhook-secret-value').textContent()) ?? '';
}
async function store(page: Page): Promise<void> {
    await expect(page.getByTestId('wf-webhook-secret-done')).toBeDisabled();
    await page.getByTestId('wf-webhook-secret-stored').check();
    await page.getByTestId('wf-webhook-secret-done').click();
    await expect(page.getByTestId('wf-webhook-secret')).toHaveCount(0);
}
const row = (page: Page, name: string): Locator =>
    page.locator('[data-destination-row]', { hasText: name });
async function axeClean(page: Page, label: string): Promise<void> {
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(
        results.violations.map(
            (v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(' | ')}`,
        ),
        `axe violations — ${label}`,
    ).toEqual([]);
}
async function bothThemes(page: Page, label: string): Promise<void> {
    for (const theme of ['light', 'dark']) {
        await page.evaluate((t) => document.documentElement.setAttribute('data-theme', t), theme);
        await axeClean(page, `${label} (${theme})`);
    }
}
async function noOverflow(page: Page): Promise<void> {
    const overflow = await page
        .getByTestId('backoffice-shell')
        .evaluate((el) => el.scrollWidth - el.clientWidth);
    expect(overflow).toBeLessThanOrEqual(0);
}

test('an admin adds a destination, sees its secret once, and pauses it, switches it on, renames and removes it', async ({
    page,
}) => {
    const stamp = Date.now();
    const name = `[WH] CRM ${stamp}`;
    await open(page);

    // A refused address says so under its own field, and the form keeps what was typed.
    await page.getByTestId('wf-webhook-new').click();
    await page.getByTestId('wf-webhook-name').fill(name);
    await page.getByTestId('wf-webhook-url').fill('https://10.0.0.1/hook');
    await page.getByTestId('wf-webhook-create').click();
    await expect(page.getByTestId('wf-webhook-url-hint')).toContainText('not an IP address');
    await expect(page.getByTestId('wf-webhook-name')).toHaveValue(name);
    await page.getByTestId('wf-webhook-url').fill(`https://hooks.example.test/${stamp}`);
    await page.getByTestId('wf-webhook-create').click();

    const first = (await page.getByTestId('wf-webhook-secret-value').textContent()) ?? '';
    expect(first).toMatch(/^whs_[0-9a-f]{64}$/);
    await expect(page.getByTestId('wf-webhook-secret')).toBeFocused();
    await bothThemes(page, 'the secret that is shown once');
    await store(page);
    await page.reload();
    await expect(row(page, name)).toBeVisible();
    expect(await page.content()).not.toContain(first);

    await row(page, name).getByTestId('wf-webhook-pause').click();
    await expect(row(page, name)).toContainText('Paused');
    await row(page, name).getByTestId('wf-webhook-resume').click();
    await expect(row(page, name)).toContainText('Active');

    await row(page, name).getByTestId('wf-webhook-rename').click();
    await page.getByTestId('wf-webhook-rename-input').fill(`${name} two`);
    await page.getByTestId('wf-webhook-rename-save').click();
    await expect(row(page, `${name} two`)).toBeVisible();

    // A new secret: Escape leaves everything as it was and gives the focus back.
    await row(page, name).getByTestId('wf-webhook-rotate').click();
    await expect(page.getByTestId('wf-webhook-dialog')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('wf-webhook-dialog')).toHaveCount(0);
    await expect(row(page, name).getByTestId('wf-webhook-rotate')).toBeFocused();
    await row(page, name).getByTestId('wf-webhook-rotate').click();
    await page.getByTestId('wf-webhook-confirm').click();
    await expect(page.getByTestId('wf-webhook-secret-value')).not.toHaveText(first);
    await store(page);
    await expect(row(page, name).getByTestId('wf-webhook-old-secret')).toBeVisible();

    await row(page, name).getByTestId('wf-webhook-remove').click();
    await expect(page.getByTestId('wf-webhook-remove-rules')).toContainText('No rule uses it');
    await bothThemes(page, 'the remove dialog');
    await page.getByTestId('wf-webhook-confirm').click();
    await expect(row(page, name)).toHaveCount(0);
});

test('a test message stands in the list of deliveries; the rule editor offers the destination, and the page names the rule', async ({
    page,
}) => {
    const stamp = Date.now();
    const name = `[WH] Ledger ${stamp}`;
    await open(page);
    await add(page, name, `https://hooks.example.test/log-${stamp}`);
    await store(page);

    await row(page, name).getByTestId('wf-webhook-test').click();
    await expect(page.getByTestId('wf-webhook-said')).toContainText(name);
    const log = page.getByTestId('wf-webhook-log');
    await expect(log.locator('[data-delivery-row]')).toHaveCount(1);
    await expect(log.locator('[data-delivery-row]')).toContainText('Test');
    await page.getByTestId('wf-webhook-log-filter').selectOption('delivered');
    await expect(page.getByTestId('wf-webhook-log-empty')).toBeVisible();
    await page.getByTestId('wf-webhook-log-filter').selectOption('');
    await expect(log.locator('[data-delivery-row]')).toHaveCount(1);
    await bothThemes(page, 'the list of deliveries');

    await page.goto('/admin/workflow/rules');
    await expect(page.getByTestId('wf-webhooks-link')).toBeVisible();
    await page.getByTestId('wf-rule-new').click();
    await page.getByTestId('wf-rule-name').fill(`[WH] rule ${stamp}`);
    await page.getByTestId('wf-rule-create').click();
    await page.waitForURL(/\/admin\/workflow\/rules\/[0-9a-f-]+$/);
    await page.getByTestId('wf-action-add').selectOption('webhook_out');
    await expect(page.getByTestId('wf-webhook-manage')).toBeVisible();
    const pick = page.getByTestId('wf-webhook-destination');
    const value = await pick.locator('option', { hasText: name }).getAttribute('value');
    await pick.selectOption(value ?? '');
    const saved = page.waitForResponse(
        (r) => r.request().method() === 'POST' && /\/rules\/[0-9a-f-]+$/.test(r.url()),
    );
    const anew = page.waitForEvent('load');
    await page.getByTestId('wf-save-draft').click();
    expect((await saved).ok()).toBe(true);
    await anew; // the editor loads itself anew after a save

    await page.goto(PAGE);
    await expect(row(page, name).getByTestId('wf-webhook-used')).toContainText(
        `[WH] rule ${stamp}`,
    );
});

test('a destination that switched itself off stands amber with its reason and Re-enable; 375 pixels and Amharic: read, no overflow', async ({
    page,
}) => {
    const stamp = Date.now();
    const name = `[WH] Broken ${stamp}`;
    await open(page);
    await add(page, name, `https://hooks.example.test/broken-${stamp}`);
    await store(page);
    tinker(
        `DB::table('automation_webhook_destinations')->where('name', '${name}')->update(['auto_disabled_at' => DB::raw('clock_timestamp()'), 'failure_streak' => 8, 'last_error' => 'http_502', 'last_failed_at' => DB::raw('clock_timestamp()')]);`,
    );
    await page.reload();
    await expect(row(page, name).getByTestId('wf-webhook-auto-disabled')).toContainText(
        'Auto-disabled after 8 failed deliveries',
    );
    await expect(row(page, name)).toContainText('HTTP 502');
    await bothThemes(page, 'auto-disabled');

    setAgentLocale('am');
    await page.setViewportSize({ width: 375, height: 812 });
    await page.reload();
    await expect(row(page, name)).toContainText('በራሱ ተሰናክሏል');
    await expect(page.getByTestId('wf-webhook-new')).toHaveCount(0);
    await expect(row(page, name).getByTestId('wf-webhook-remove')).toHaveCount(0);
    await expect(row(page, name).getByTestId('wf-webhook-deliveries')).toBeVisible();
    await noOverflow(page);
    await bothThemes(page, '375 am');

    setAgentLocale('en');
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.reload();
    await row(page, name).getByTestId('wf-webhook-resume').click();
    await expect(row(page, name)).toContainText('Active');
});
