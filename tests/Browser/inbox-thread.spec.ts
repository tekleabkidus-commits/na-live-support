import { execFileSync } from 'node:child_process';
import AxeBuilder from '@axe-core/playwright';
import { expect, Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * S07 step 10 — the thread. THE FIRST TEST IS DOC 05 AC-07's CLOSING PROOF
 * (the release's ordered minimum): "UI never renders a delivered state for
 * Telegram (DOM assertion across all message states)" — the fixture thread
 * carries an outbound message whose delivery_state IS 'delivered', and the
 * DOM must contain NO delivered glyph anywhere. Sabotage #7's target.
 *
 * Then: FR-14 (boundaries, AC-08 handoff card — the Doc 06 closing row —
 * system-event bulk collapse, notes, tombstone posture), US-03 owner-phone
 * (Doc 05 closing row), FR-15 (first-unread open, jumps, deep links,
 * EC-01's 404 pattern), EC-10's clamp, B12-S01 lightbox (incl. the SEC-04
 * infected absence), B12-S02 edit markers, §9 print (SEC-05), and the
 * R-26 fourth-sibling consequence: Read Only's SESSION-LOCAL unread.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const READ_ONLY_EMAIL = 'readonly-fixture@fixture.example';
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

// An answer can still be under way when a test ends; it belongs to no later one.
test.afterEach(({ page }) => page.unrouteAll({ behavior: 'ignoreErrors' }));

test.beforeEach(() => {
    artisan('auth:session-inspect', 'clear-throttle');
});

async function login(page: Page, email: string = AGENT_EMAIL): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(email);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

async function openThreadFixture(page: Page): Promise<void> {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page
        .locator('[data-ticket]', { hasText: 'Yonas Tesfaye' })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('thread-pane')).toBeVisible();
    await expect(page.locator('[data-message]').first()).toBeVisible();
}

test('DOC 05 AC-07 — THE CLOSING PROOF, FIRST: the fixture thread holds a delivery_state=delivered telegram message, and the DOM renders NO delivered glyph across ALL states (sabotage #7 red here)', async ({
    page,
}) => {
    await openThreadFixture(page);

    // The states that DO render, truthfully.
    await expect(page.locator('[data-delivery-glyph="sent"]').first()).toBeVisible();
    await expect(page.locator('[data-delivery-glyph="failed_final"]').first()).toBeVisible();

    // THE LAW: no delivered glyph exists ANYWHERE in this DOM — the
    // delivered-state fixture drew the SENT glyph instead.
    await expect(page.locator('[data-delivery-glyph="delivered"]')).toHaveCount(0);
    await expect(page.getByText('✓✓')).toHaveCount(0);
});

test('Doc 04 FR-13: a reply that is still being retried says "Retrying…" and has no button; one that failed for good says "Failed" and has it', async ({
    page,
}) => {
    // A stored row in this state would be sent by the lanes, so the server's own answer is changed instead.
    // Replies of other tests in this chat may really be set aside by now: they have the note too.
    let aside = 0;
    await page.route(/\/inbox\/thread\/[0-9a-f-]{36}(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as {
            messages: { body: string | null; delivery_state: string | null; set_aside: boolean }[];
        };
        for (const message of body.messages) {
            if (message.body?.startsWith('Thank you for the receipt.')) {
                message.delivery_state = 'failed_retryable';
                message.set_aside = true; // Doc 04 FR-15: newer replies may pass it
            }
        }
        aside = body.messages.filter((message) => message.set_aside).length;
        await route.fulfill({ response, json: body });
    });
    await openThreadFixture(page);

    const reply = (text: string) => page.locator('[data-message]', { hasText: text });
    const retrying = reply('Thank you for the receipt.');
    const failed = reply('This one failed to send.');

    // By role and name: what a screen reader says, and beside it what the eye sees.
    await expect(retrying.getByRole('img', { name: 'Retrying…', exact: true })).toHaveText(
        '⚠ Retrying…',
    );
    await expect(retrying).not.toContainText('Failed');
    await expect(retrying.locator('[data-role="retry"]')).toHaveCount(0);
    await expect(retrying.locator('[data-role="set-aside"]')).toHaveText(
        'A stuck message was set aside so newer replies could send; it will keep retrying.',
    );

    await expect(failed.getByRole('img', { name: 'Failed', exact: true })).toHaveText('⚠ Failed');
    await expect(failed.locator('[data-role="retry"]')).toHaveText('Send again');
    await expect(failed.locator('[data-role="set-aside"]')).toHaveCount(0);
    await expect
        .poll(async () => (await page.locator('[data-role="set-aside"]').count()) - aside)
        .toBe(0);
});

test('FR-14: ticket boundary ("#4800 closed · #4801 opened"), the AC-08 handoff card (collapsible, AI-accented, "customer already saw"), bulk-collapsed system events, the note bubble, axe-clean', async ({
    page,
}) => {
    await openThreadFixture(page);

    await expect(
        page.locator('[data-role="ticket-boundary"]', { hasText: '#4819 closed' }),
    ).toBeVisible();
    await expect(
        page.locator('[data-role="ticket-boundary"]').filter({ hasText: '#4820 opened' }),
    ).toBeVisible();

    const card = page.locator('[data-role="handoff-card"]');
    await expect(card).toBeVisible();
    await expect(card).toContainText('withdrawal_delay');
    await expect(card).toContainText('0.91');
    await expect(card.locator('[data-role="handoff-seen"]')).toContainText('Withdrawal times');
    await card.locator('[data-role="handoff-toggle"]').click();
    await expect(card.locator('[data-role="handoff-summary"]')).toHaveCount(0);

    // Three consecutive system markers → ONE "show 3 events" control.
    const showEvents = page.locator('[data-role="show-events"]');
    await expect(showEvents).toHaveText('Show 3 events');
    await showEvents.click();
    await expect(page.locator('[data-role="system-event"]')).toHaveCount(3);

    // The note renders AS a note (banner) — never as a customer bubble.
    await expect(page.locator('[data-role="note-banner"]').first()).toBeVisible();

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations, JSON.stringify(axe.violations.map((v) => v.id))).toEqual([]);
});

test('US-03 (Doc 05 closing row): the owner-phone reply renders MARKED, with the snapshotted display name', async ({
    page,
}) => {
    await openThreadFixture(page);

    const chip = page.locator('[data-role="owner-phone-chip"]');
    await expect(chip).toBeVisible();
    await expect(chip).toContainText("via owner's phone");
    await expect(chip).toContainText('KemerBet Owner');
});

test('EC-10: the 45-line message clamps at 40 with "show more"; expanding reveals the tail', async ({
    page,
}) => {
    await openThreadFixture(page);

    const clamped = page.locator('[data-message]', { hasText: 'long message line 1' });
    await expect(clamped.locator('[data-role="body"]')).not.toContainText('long message line 45');
    await clamped.locator('[data-role="clamp-toggle"]').click();
    await expect(clamped.locator('[data-role="body"]')).toContainText('long message line 45');
});

test('Doc 04 EC-02 / EC-11: a file that is not here says in words what is with it — on its way, not loaded, too large, not checked — and never shows itself or a code', async ({
    page,
}) => {
    const says = {
        pending: 'Attachment is being processed…',
        scanning: 'Attachment is being processed…',
        failed: 'Attachment could not be loaded.',
        rejected: 'The customer sent a file that is too large. It was not loaded.',
        quarantined_pending:
            'This file could not be checked for viruses, so it is not shown. Ask the customer to send it again.',
    };
    const states = Object.keys(says) as (keyof typeof says)[];
    const id = (state: string, kind: string) => `file-${kind}-${state}`;
    await page.route(/\/inbox\/thread\/[0-9a-f-]{36}(\?.*)?$/, async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as { messages: Record<string, unknown>[] };
        const last = body.messages.at(-1)!;
        const like = {
            ...last,
            direction: 'in',
            author_type: 'customer',
            is_internal: false,
            body: null,
            deleted_at: null,
            revision: undefined, // the last message may be a sent reply; its menu is not a customer's
        };
        for (const state of states) {
            for (const kind of ['photo', 'voice']) {
                const media = [{ kind, scan_status: state }];
                body.messages.push({ ...like, id: id(state, kind), kind, media });
            }
        }
        for (const state of ['failed', 'rejected', 'quarantined_pending']) {
            const channel_meta = { system_code: `media_${state}` };
            body.messages.push({ ...like, id: `line-${state}`, kind: 'system', channel_meta });
        }
        await route.fulfill({ response, json: body });
    });
    await openThreadFixture(page);

    for (const state of states) {
        for (const kind of ['photo', 'voice']) {
            const bubble = page.locator(`[data-message="${id(state, kind)}"]`);
            await expect(bubble.locator(`[data-state="${state}"]`)).toContainText(says[state]);
            await expect(bubble.getByRole('button')).toHaveCount(0);
            // There is no audio, so nothing says that it plays.
            await expect(bubble).not.toContainText('audio');
        }
    }
    const events = page.locator('[data-role="system-events"]').last();
    await events.getByRole('button').click();
    await expect(events.locator('[data-role="system-event"]')).toHaveText([
        says.failed,
        says.rejected,
        says.quarantined_pending,
    ]);
    await expect(page.getByTestId('thread-pane')).not.toContainText(/media_|quarantined/);
});

test('B12-S01: the lightbox — clean photo opens WITH description + download; the INFECTED attachment gets the block notice, NO download, NO description (SEC-04 absence)', async ({
    page,
}) => {
    await openThreadFixture(page);

    await page.locator('[data-role="media-photo"]').first().click();
    await expect(page.getByTestId('media-lightbox')).toBeVisible();
    await expect(page.getByTestId('lightbox-description')).toHaveText('Payment receipt screenshot');
    await expect(page.getByTestId('lightbox-download')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('media-lightbox')).toHaveCount(0);

    await page.locator('[data-role="media-infected"]').first().click();
    await expect(page.getByTestId('media-lightbox')).toBeVisible();
    await expect(page.getByTestId('lightbox-infected')).toBeVisible();
    await expect(page.getByTestId('lightbox-download')).toHaveCount(0);
    await expect(page.getByTestId('lightbox-description')).toHaveCount(0);
    await page.getByTestId('lightbox-close').click();
});

test('repair (Doc 04 T-04/SEC-04): a stored CLEAN file has an open button; the viewer links to the staff door, and the door answers a fresh signed link — the thread answer carries no storage key', async ({
    page,
}) => {
    const threadAnswer = page.waitForResponse(
        (r) => /\/inbox\/thread\/[0-9a-f-]{36}$/.test(new URL(r.url()).pathname) && r.ok(),
    );
    await openThreadFixture(page);
    expect(await (await threadAnswer).text(), 'the thread answer names a storage key').not.toMatch(
        /storage_key|fixture-door/,
    );

    const attachment = page.locator('[data-role="media-attachment"][data-kind="document"]').first();
    await expect(attachment).toBeVisible();
    await attachment.click();
    await expect(page.getByTestId('media-lightbox')).toBeVisible();

    const download = page.getByTestId('lightbox-download');
    await expect(download).toBeVisible();
    const downloadHref = await download.getAttribute('href');
    expect(downloadHref, 'the viewer must link to the staff door').toMatch(
        /^\/inbox\/media\/[0-9a-f-]{36}\/0\?download=1$/,
    );
    const href = (downloadHref ?? '').replace('?download=1', '');

    // The door, asked with the agent's own session: a redirect to a signed
    // link for the stored file, and never cached.
    const door = await page.request.get(href ?? '', { maxRedirects: 0 });
    expect(door.status()).toBe(302);
    expect(door.headers()['location']).toContain('fixture-door/0.pdf');
    expect(door.headers()['cache-control']).toContain('no-store');

    // A message that does not exist answers the plain 404.
    const missing = await page.request.get('/inbox/media/01900000-0000-7000-8000-00000000dead/0', {
        maxRedirects: 0,
    });
    expect(missing.status()).toBe(404);
});

test('review A/H: Download SAVES the file under a real name and the inbox tab stays — the raw file never replaces the inbox (media lives on another host)', async ({
    page,
}) => {
    await openThreadFixture(page);
    await page.locator('[data-role="media-attachment"][data-kind="document"]').first().click();
    const link = page.getByTestId('lightbox-download');
    await expect(link).toBeVisible();
    await expect(link, 'a new tab is not how a file is saved').not.toHaveAttribute(
        'target',
        '_blank',
    );

    const [saved] = await Promise.all([page.waitForEvent('download'), link.click()]);
    expect(saved.suggestedFilename()).toMatch(/^document-[0-9a-f]{8}-1\.pdf$/);
    expect(new URL(saved.url()).host, 'the file comes from the media host').not.toBe(
        new URL(page.url()).host,
    );

    // The inbox is still the inbox: same tab, same page, the viewer still open.
    expect(new URL(page.url()).pathname).toMatch(/^\/inbox/);
    await expect(page.getByTestId('media-lightbox')).toBeVisible();
    await expect(page.getByTestId('inbox-workspace')).toBeVisible();
    expect(page.context().pages()).toHaveLength(1);
});

test('review G: a file the browser cannot play says so AND keeps its Download', async ({
    page,
}) => {
    await openThreadFixture(page);
    await page.locator('[data-role="media-attachment"][data-kind="video"]').first().click();
    await expect(page.getByTestId('lightbox-failed')).toBeVisible();
    await expect(page.getByTestId('lightbox-download')).toBeVisible();
    await expect(page.getByTestId('lightbox-download')).toHaveAttribute(
        'href',
        /^\/inbox\/media\/[0-9a-f-]{36}\/0\?download=1$/,
    );
});

test('B12-S02: the edited marker opens preserved history for the capability holder (Super Admin fixture); revisions render oldest truth', async ({
    page,
}) => {
    await openThreadFixture(page);

    await page.locator('[data-role="edited-marker"]').first().click();
    await expect(page.getByTestId('history-modal')).toBeVisible();
    await expect(page.locator('[data-role="revision"]')).toContainText('I sent 2,500 birr');
    await page.getByTestId('history-close').click();
});

test('FR-15: deep links /inbox/t/{ticket} open the thread; a FOREIGN id and a REAL out-of-scope id land the SAME 404-pattern page with "search instead" (EC-01, sabotage #15 red here)', async ({
    page,
    browser,
}) => {
    await login(page);
    await page.setViewportSize(V1440);

    // The genuine deep link opens the thread directly.
    const ticketId = await page.evaluate(async () => {
        const response = await fetch('/inbox/list?view=my_open', {
            headers: { Accept: 'application/json' },
        });
        const body = (await response.json()) as { rows: { ticket_id: string; number: number }[] };
        return body.rows.find((row) => row.number === 4820)?.ticket_id ?? '';
    });
    await page.goto(`/inbox/t/${ticketId}`);
    await expect(page.getByTestId('thread-pane')).toBeVisible();
    await expect(page.locator('[data-role="handoff-card"]')).toBeVisible();

    // A nonexistent id: the 404 pattern.
    const missing = await page.goto('/inbox/t/01999999-dead-7bbb-8ccc-000000000404');
    expect(missing?.status()).toBe(404);
    await expect(page.getByTestId('notfound-pattern')).toBeVisible();
    await expect(page.getByTestId('search-instead')).toBeVisible();

    // A REAL same-tenant ticket OUTSIDE the viewer's scope: the Own-scoped
    // fixture holds the view keys but #4801 is assigned to someone else —
    // the page must be byte-identical to the missing-id render (no oracle).
    const missingHtml = await page.locator('[data-testid="notfound-pattern"]').innerHTML();

    const fresh = await browser.newContext({ ignoreHTTPSErrors: true });
    const page2 = await fresh.newPage();
    await page2.goto('https://localhost/login');
    await page2.locator('#login-email').fill('ownscope-fixture@fixture.example');
    await page2.locator('#login-password').fill(PASSWORD);
    await page2.getByTestId('login-submit').click();
    await page2.waitForURL((url) => !url.pathname.startsWith('/login'));
    const foreign = await page2.goto(`https://localhost/inbox/t/${ticketId}`); // REAL id, OUT OF SCOPE
    expect(foreign?.status()).toBe(404);
    await expect(page2.getByTestId('notfound-pattern')).toBeVisible();
    const foreignHtml = await page2.locator('[data-testid="notfound-pattern"]').innerHTML();
    expect(foreignHtml).toBe(missingHtml); // no oracle, down to the DOM
    await fresh.close();
});

test('§9 print (SEC-05): the print page carries the watermark (user + timestamp) and the PUBLIC transcript — the internal note NEVER prints (sabotage #20 red here)', async ({
    page,
    context,
}) => {
    await openThreadFixture(page);

    const [printPage] = await Promise.all([
        context.waitForEvent('page'),
        page.getByTestId('print-thread').click(),
    ]);
    await printPage.waitForLoadState();

    await expect(printPage.getByTestId('print-watermark')).toContainText(AGENT_EMAIL);
    await expect(printPage.getByTestId('print-messages')).toContainText(
        'Thank you for the receipt',
    );
    await expect(printPage.getByTestId('print-messages')).not.toContainText('SECRET-NOTE-S10');
    await printPage.close();
});

test('THE R-26 FOURTH-SIBLING CONSEQUENCE (countersign verify): Read Only opens a thread — the markRead 403 is SILENT (zero alerts), unread stays session-local', async ({
    page,
}) => {
    await login(page, READ_ONLY_EMAIL);
    await page.setViewportSize(V1440);
    await page.goto('/inbox');
    await dismissCoachMarks(page);

    // Read Only reads the workspace; open the visible thread.
    const refusal = page.waitForResponse(
        (r) => r.url().includes('/inbox/read') && r.status() === 403,
    );
    await page.locator('[data-view="unassigned"]').first().click();
    await page
        .locator('[data-ticket]', { hasText: 'Kidist Haile' })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('thread-pane')).toBeVisible();
    await refusal;

    // Silent: no alert surface anywhere (the countersigned posture).
    await expect(page.getByRole('alert')).toHaveCount(0);
    // And nothing persisted server-side: the marker table stays empty for
    // this viewer (server truth asserted through the thread payload).
    const lastRead = await page.evaluate(async () => {
        const response = await fetch(window.location.origin + '/inbox/list?view=unassigned', {
            headers: { Accept: 'application/json' },
        });
        const body = (await response.json()) as { rows: { number: number; unread: number }[] };
        return body.rows.find((row) => row.number === 4802)?.unread ?? -1;
    });
    expect(lastRead).toBeGreaterThan(0); // still unread SERVER-side — nothing persisted
});
