import { execFileSync } from 'node:child_process';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * S07 step 12 — FR-28's status UI: the Online/Away/Offline menu through the
 * real door (views.manage — the R-26 sixth sibling), BR-06's 60 s CANCELABLE
 * countdown toast (scripted via the same hook the idle timer calls), and the
 * forced-status render WITH attribution ("set by …") — routing truth, not
 * surveillance theater.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const READ_ONLY_EMAIL = 'readonly-fixture@fixture.example';
const V1440 = { width: 1440, height: 900 };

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

test.beforeAll(() => {
    artisan('db:seed', '--class=Database\\Seeders\\BrowserFixtureSeeder', '--force');
    artisan('db:seed', '--class=Database\\Seeders\\InboxBrowserSeeder', '--force');
});

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function openInbox(page: Page, email = AGENT_EMAIL): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await expect(page.getByTestId('views-rail')).toBeVisible();
}

/**
 * The page "slept": its heartbeat key died and a routing read set the agent
 * Away server-side (the REAL AgentStatus service, the real key).
 */
function loseHeartbeat(): void {
    artisan(
        'tinker',
        '--execute',
        `
        $tenant = \\Illuminate\\Support\\Facades\\DB::connection('pgsql_platform')->table('tenants')->where('name','Fixture Operator A')->first();
        app(\\App\\Support\\Tenancy\\TenantContext::class)->bind($tenant->id, \\App\\Support\\Tenancy\\ResolutionSource::Console);
        app(\\App\\Support\\Tenancy\\RlsSession::class)->set($tenant->id);
        $agent = \\App\\Models\\User::query()->where('email','agent@fixture.example')->firstOrFail();
        \\Illuminate\\Support\\Facades\\Redis::connection('volatile')->del('t:'.$tenant->id.':agent_heartbeat:'.$agent->identifier());
        app(\\App\\Domain\\Inbox\\Status\\AgentStatus::class)->current($agent->identifier());
        `,
    );
}

async function goOnline(page: Page): Promise<void> {
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
}

declare global {
    interface Window {
        __inboxStatus: {
            startCountdown: () => void;
            beat: () => Promise<void>;
            current: () => { status: string; setByName: string | null; countdown: number | null };
            refresh: () => Promise<void>;
        };
    }
}

test('FR-28: the menu sets Away then Online through the real door — the label round-trips server truth', async ({
    page,
}) => {
    await openInbox(page);

    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="away"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Away');

    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
});

test('BR-06: the away countdown toast is CANCELABLE — it counts down, cancel keeps the agent online and the toast leaves', async ({
    page,
}) => {
    await openInbox(page);

    // Be online first (the countdown only arms while online).
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');

    // The scripted hook — the SAME function the idle timer calls after
    // inbox.away.idle_minutes of silence.
    await page.evaluate(() => window.__inboxStatus.startCountdown());
    const toast = page.getByTestId('away-countdown-toast');
    await expect(toast).toBeVisible();

    const first = await page.evaluate(() => window.__inboxStatus.current().countdown);
    await page.waitForTimeout(2100);
    const later = await page.evaluate(() => window.__inboxStatus.current().countdown);
    expect(later, 'the countdown must actually count down').toBeLessThan(first ?? 61);

    await page.getByTestId('away-countdown-cancel').click();
    await expect(toast).toHaveCount(0);
    await expect(page.getByTestId('agent-status')).toContainText('Online');
});

test('FR-28: a supervisor FORCE renders with attribution — "set by …" appears on the control', async ({
    page,
}) => {
    await openInbox(page);

    // The force door itself is Pest-proven (StatusNotificationsTest); here a
    // supervisor-attributed row is written through the REAL AgentStatus
    // service and the control must RENDER the attribution.
    artisan(
        'tinker',
        '--execute',
        `
        $tenant = \\Illuminate\\Support\\Facades\\DB::connection('pgsql_platform')->table('tenants')->where('name','Fixture Operator A')->first();
        app(\\App\\Support\\Tenancy\\TenantContext::class)->bind($tenant->id, \\App\\Support\\Tenancy\\ResolutionSource::Console);
        app(\\App\\Support\\Tenancy\\RlsSession::class)->set($tenant->id);
        $agent = \\App\\Models\\User::query()->where('email','agent@fixture.example')->firstOrFail();
        $supervisor = \\App\\Models\\User::query()->firstOrCreate(
            ['email' => 'supervisor-fixture@fixture.example'],
            ['name' => 'Fixture Supervisor', 'password' => \\Illuminate\\Support\\Facades\\Hash::make('browser-fixture-password')]
        );
        app(\\App\\Domain\\Inbox\\Status\\AgentStatus::class)->force($supervisor, $agent->identifier(), 'away');
        `,
    );

    await page.evaluate(async () => window.__inboxStatus.refresh());
    await expect(page.getByTestId('agent-status')).toContainText('Away');
    await expect(page.getByTestId('status-forced-attribution')).toContainText(
        'set by Fixture Supervisor',
    );

    // Leave the fixture online for later specs (routing truth restored).
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
});

test('repair (FR-28): after the server set the agent Away for a lost heartbeat, the next heartbeat makes the dot TRUE and offers "Go online" — one tap brings the agent back', async ({
    page,
}) => {
    await openInbox(page);

    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="online"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
    await expect(page.getByTestId('status-dropped-notice')).toHaveCount(0);

    loseHeartbeat();

    // The page wakes and beats — the same function the 30 s timer calls.
    await page.evaluate(async () => window.__inboxStatus.beat());

    await expect(page.getByTestId('agent-status')).toContainText('Away');
    const notice = page.getByTestId('status-dropped-notice');
    await expect(notice).toBeVisible();
    await expect(notice).toContainText('You will not get new tickets');

    await page.getByTestId('status-go-online').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
    await expect(notice).toHaveCount(0);
});

test('review B: two inbox tabs — a tab that saw Away learns that the agent went Online in the other tab, and sends heartbeats again', async ({
    page,
    context,
}) => {
    await openInbox(page);
    await goOnline(page);

    const second = await context.newPage();
    await second.setViewportSize(V1440);
    await second.goto('/inbox');
    await dismissCoachMarks(second);
    await expect(second.getByTestId('agent-status')).toContainText('Online');

    // Tab A: Away, by the agent's own choice.
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="away"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Away');

    // Tab B's next beat: the dot is true — and it is NOT a warning (review C:
    // the agent chose Away; nothing was taken from them).
    await second.evaluate(async () => window.__inboxStatus.beat());
    await expect(second.getByTestId('agent-status')).toContainText('Away');
    await expect(second.getByTestId('status-dropped-notice')).toHaveCount(0);

    // Tab A: back Online.
    await goOnline(page);

    // Tab B learns it on its next beat, without setting anything itself…
    await second.evaluate(async () => window.__inboxStatus.beat());
    await expect(second.getByTestId('agent-status')).toContainText('Online');

    // …and from then on it keeps the agent alive again (tab A may be closed).
    const heartbeat = second.waitForRequest(
        (r) => r.url().endsWith('/inbox/status/heartbeat') && r.method() === 'POST',
    );
    await second.evaluate(async () => window.__inboxStatus.beat());
    await heartbeat;
});

test('review C: the "not online" notice can be closed and never covers Send; the agent\'s own Set Away from the command palette shows no notice', async ({
    page,
}) => {
    await openInbox(page);
    await page.setViewportSize({ width: 1024, height: 768 });
    await goOnline(page);
    await page.locator('[data-view="unassigned"]').first().click();
    await page.locator('[data-ticket] [data-role="row-open"]').first().click();
    const send = page.getByTestId('composer-send');
    await expect(send).toBeVisible();

    loseHeartbeat();
    await page.evaluate(async () => window.__inboxStatus.beat());
    const notice = page.getByTestId('status-dropped-notice');
    await expect(notice).toBeVisible();

    const a = await notice.boundingBox();
    const b = await send.boundingBox();
    expect(a && b).toBeTruthy();
    if (a && b) {
        const apart =
            a.x + a.width <= b.x ||
            b.x + b.width <= a.x ||
            a.y + a.height <= b.y ||
            b.y + b.height <= a.y;
        expect(apart, 'the notice lies over the Send button').toBe(true);
    }

    await page.getByTestId('status-dropped-dismiss').click();
    await expect(notice).toHaveCount(0);
    await expect(page.getByTestId('agent-status')).toContainText('Away'); // closing changes nothing

    // The agent's own choice, made outside the status menu (the palette's door).
    await goOnline(page);
    await page.evaluate(async () => {
        const xsrf = decodeURIComponent(/XSRF-TOKEN=([^;]+)/.exec(document.cookie)?.[1] ?? '');
        await fetch('/inbox/status', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': xsrf,
            },
            body: JSON.stringify({ status: 'away', reason: 'manual' }),
        });
    });
    await page.evaluate(async () => window.__inboxStatus.beat());
    await expect(page.getByTestId('agent-status')).toContainText('Away');
    await expect(notice).toHaveCount(0);
});

test('review D: when "Go online" does not reach the server the notice STAYS and says so; the next try works', async ({
    page,
}) => {
    await openInbox(page);
    await goOnline(page);
    loseHeartbeat();
    await page.evaluate(async () => window.__inboxStatus.beat());
    const notice = page.getByTestId('status-dropped-notice');
    await expect(notice).toBeVisible();

    await page.route('**/inbox/status', (route) =>
        route.request().method() === 'POST'
            ? route.fulfill({ status: 500, contentType: 'application/json', body: '{}' })
            : route.fallback(),
    );
    await page.getByTestId('status-go-online').click();
    await expect(page.getByTestId('status-go-online-failed')).toBeVisible();
    await expect(notice).toBeVisible();
    await expect(page.getByTestId('agent-status')).toContainText('Away');

    await page.unroute('**/inbox/status');
    await page.getByTestId('status-go-online').click();
    await expect(page.getByTestId('agent-status')).toContainText('Online');
    await expect(notice).toHaveCount(0);
});

test('review E: a heartbeat answer that was asked BEFORE the agent chose Away does not put them back Online', async ({
    page,
}) => {
    await openInbox(page);
    await goOnline(page);

    // The heartbeat is held on its way back…
    let release: () => void = () => undefined;
    const held = new Promise<void>((resolve) => (release = resolve));
    await page.route('**/inbox/status/heartbeat', async (route) => {
        await held;
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                projector_stale_seconds: null,
                projector_pending: false,
                status: 'online',
                reason: 'manual',
                since: null,
                set_by_name: null,
            }),
        });
    });
    const asked = page.waitForRequest((r) => r.url().endsWith('/inbox/status/heartbeat'));
    const beat = page.evaluate(async () => window.__inboxStatus.beat());
    await asked;

    // …the agent chooses Away meanwhile…
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="away"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Away');

    // …and the old answer arrives. The choice stands.
    release();
    await beat;
    await page.unroute('**/inbox/status/heartbeat');
    await expect(page.getByTestId('agent-status')).toContainText('Away');
    await expect(page.getByTestId('status-dropped-notice')).toHaveCount(0);
});

/** The server's own answer to an Away or read-only person, with a list that is a minute old. */
async function listIsOld(page: Page, old: () => boolean): Promise<string[]> {
    const beats: string[] = [];
    page.on('request', (r) => {
        if (r.url().endsWith('/inbox/status/heartbeat')) beats.push(r.method());
    });
    await page.route('**/inbox/status', async (route) => {
        if (route.request().method() !== 'GET') return route.continue();
        const response = await route.fetch();
        const body = (await response.json()) as Record<string, unknown>;
        await route.fulfill({
            response,
            json: { ...body, projector_stale_seconds: old() ? 60 : 2, projector_pending: old() },
        });
    });
    return beats;
}

test('FS-01/BR-01: an agent who is AWAY is told too that the list is old — stays Away, sends no heartbeat, and the banner goes when the updates are back', async ({
    page,
}) => {
    await openInbox(page);
    await page.getByTestId('agent-status').click();
    await page.locator('[data-status-option="away"]').click();
    await expect(page.getByTestId('agent-status')).toContainText('Away');
    let old = true;
    const beats = await listIsOld(page, () => old);
    await expect(page.getByTestId('projector-stale-banner')).toHaveCount(0);

    await page.evaluate(async () => window.__inboxStatus.beat());
    await expect(page.getByTestId('projector-stale-banner')).toBeVisible();
    await expect(page.getByTestId('projector-stale-banner')).toContainText('Live updates delayed');
    await expect(page.getByTestId('agent-status')).toContainText('Away');

    old = false;
    await page.evaluate(async () => window.__inboxStatus.beat());
    await expect(page.getByTestId('projector-stale-banner')).toHaveCount(0);
    expect(beats, 'only looking at the list sent a sign of presence').toEqual([]);
});

test('FS-01/BR-01: a person who may only READ is told too that the list is old', async ({
    page,
}) => {
    await openInbox(page, READ_ONLY_EMAIL);
    const beats = await listIsOld(page, () => true);

    await page.evaluate(async () => window.__inboxStatus.beat());
    await expect(page.getByTestId('projector-stale-banner')).toBeVisible();
    expect(beats).toEqual([]);
});
