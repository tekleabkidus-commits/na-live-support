import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import { expect, type Page, test } from '@playwright/test';
import { dismissCoachMarks } from './support/coach';

/*
 * Doc 07 FR-18, FR-29, §13, Doc 04 SEC-04, N-04 (ADR 0083) — AN AGENT SENDS FILES.
 *
 * The E- journeys go through the real doors: the upload, the virus scan, the store, the send. The others
 * give the file door a fixed answer, to show what the page does with it. What the doors themselves decide
 * is proven in tests/Feature/Inbox/ReplyFilesTest.php.
 */

const PASSWORD = 'browser-fixture-password';
const AGENT_EMAIL = 'agent@fixture.example';
const THREAD = 'Yonas Tesfaye';
const V1440 = { width: 1440, height: 900 };
const V375 = { width: 375, height: 812 };
const RUN = Date.now().toString(36);
const FILE_DOOR = /\/inbox\/thread\/[0-9a-f-]{36}\/files(\/[^/?]+)?$/;
const REPLY_DOOR = '**/inbox/thread/*/reply';
const NOTE_DOOR = '**/inbox/thread/*/note';
// Upload, virus scan and store, on a busy machine.
const STORED = { timeout: 30_000 };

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

async function openThread(page: Page, size = V1440): Promise<void> {
    await page.goto('/login');
    await page.locator('#login-email').fill(AGENT_EMAIL);
    await page.locator('#login-password').fill(PASSWORD);
    await page.getByTestId('login-submit').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
    await page.setViewportSize(size);
    await page.goto('/inbox');
    await dismissCoachMarks(page);
    await page
        .locator('[data-ticket]', { hasText: THREAD })
        .locator('[data-role="row-open"]')
        .click();
    await expect(page.getByTestId('composer-input')).toBeVisible();
    // The reply box is there first; a file can be dropped only on a conversation that has been read.
    await expect(page.locator('[data-message]').first()).toBeVisible();
}

type Refusal = { status: number; code: string };
type Door = { refuse: Refusal | null; maxBytes: number; removed: string[]; posts: number };

/** A file door with a fixed answer. What it "took" is in its list, as with the real one. */
async function fileDoor(page: Page, settings: Partial<Door> = {}): Promise<Door> {
    const door: Door = {
        refuse: null,
        maxBytes: 10 * 1024 * 1024,
        removed: [],
        posts: 0,
        ...settings,
    };
    const files: Record<string, unknown>[] = [];
    await page.route(FILE_DOOR, async (route) => {
        const request = route.request();
        const id = new URL(request.url()).pathname.split('/files')[1]?.slice(1) ?? '';
        if (request.method() === 'POST') {
            door.posts += 1;
            if (door.refuse !== null) {
                await route.fulfill({
                    status: door.refuse.status,
                    json: { code: 'file_refused', refusal_code: door.refuse.code },
                });
                return;
            }
            const n = files.length + 1;
            const file = { id: `file-${n}`, name: `stored-${n}`, kind: 'document', bytes: 2048 };
            files.push({ ...file, key: `key-${n}` });
            await route.fulfill({ status: 201, json: file });
        } else if (request.method() === 'DELETE') {
            door.removed.push(id);
            const at = files.findIndex((file) => file.id === id);
            if (at >= 0) files.splice(at, 1);
            await route.fulfill({ status: 204 });
        } else if (id !== '') {
            await route.fulfill({ status: 404 });
        } else {
            await route.fulfill({
                json: {
                    files,
                    max_bytes: door.maxBytes,
                    most: 10,
                    kept_days: 7,
                    endings: ['.pdf', '.png'],
                },
            });
        }
    });
    return door;
}

const pdf = (name: string, padding = 0): { name: string; mimeType: string; buffer: Buffer } => ({
    name,
    mimeType: 'application/pdf',
    buffer: Buffer.from(`%PDF-1.4\n[FIXTURE] ${name}\n${' '.repeat(padding)}%%EOF`),
});
const rows = (page: Page) => page.locator('[data-role="reply-file"]');

/** The browser's own event, with a file from outside the page. */
async function bring(
    page: Page,
    type: 'dragenter' | 'drop' | 'paste',
    file: string,
    text = '',
): Promise<boolean> {
    return page.evaluate(
        ([kind, name, words]) => {
            const data = new DataTransfer();
            data.items.add(new File(['%PDF-1.4 fixture'], name ?? '', { type: 'application/pdf' }));
            if (words) data.setData('text/plain', words);
            const target = document.querySelector(
                kind === 'paste'
                    ? '[data-testid="composer-input"]'
                    : '[data-testid="thread-scroll"]',
            );
            const init = { bubbles: true, cancelable: true };
            const event =
                kind === 'paste'
                    ? new ClipboardEvent('paste', { ...init, clipboardData: data })
                    : new DragEvent(kind ?? '', { ...init, dataTransfer: data });
            return target?.dispatchEvent(event) ?? true; // false: the page took it
        },
        [type, file, text],
    );
}

test('E-1 (FR-18): with the keyboard alone, a PDF is picked, scanned and stored, and goes out under a text; the bubble has its name', async ({
    page,
}) => {
    // Listened for from the start: the browser needs a moment before it hands the chooser over.
    const chooser = page.waitForEvent('filechooser', { timeout: 0 });
    await openThread(page);
    await page.getByTestId('attach-open').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('attach-photo')).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(page.getByTestId('attach-document')).toBeFocused();
    await page.keyboard.press('Enter');
    await (await chooser).setFiles(pdf(`receipt-${RUN}.pdf`));

    await expect(rows(page)).toHaveAttribute('data-state', 'ready', STORED);
    await expect(rows(page)).toContainText(`receipt-${RUN}.pdf`);
    await expect(page.getByTestId('composer-input')).toBeFocused();
    await page.keyboard.type(`Your receipt ${RUN}`);
    await page.getByTestId('composer-send').click();

    const bubble = page.locator('[data-message]', { hasText: `Your receipt ${RUN}` });
    await expect(bubble.locator('[data-role="media-attachment"]')).toContainText(
        `receipt-${RUN}.pdf`,
        STORED,
    );
    await expect(bubble.locator('[data-delivery-glyph]')).toBeVisible();
    await expect(rows(page)).toHaveCount(0);
    await expect(page.getByTestId('composer-input')).toHaveValue('');
});

test('E-2 (FR-29): a file that waits in the reply box is there again after a reload, and can be taken out', async ({
    page,
}) => {
    await openThread(page);
    await page.getByTestId('attach-document-input').setInputFiles(pdf(`kept-${RUN}.pdf`));
    await expect(rows(page)).toHaveAttribute('data-state', 'ready', STORED);

    await page.reload();
    if (!(await page.getByTestId('composer-input').isVisible())) {
        await page
            .locator('[data-ticket]', { hasText: THREAD })
            .locator('[data-role="row-open"]')
            .click();
    }
    await expect(rows(page)).toContainText(`kept-${RUN}.pdf`, STORED);
    const gone = page.waitForResponse(
        (response) => FILE_DOOR.test(new URL(response.url()).pathname) && response.status() === 204,
    );
    await page.locator('[data-role="file-remove"]').click();
    await gone;
    await expect(rows(page)).toHaveCount(0);
    await expect(page.getByTestId('attach-open')).toBeFocused();
});

test('E-3 (FR-29, BR-01): without a connection the file says that it was not uploaded, the reply is not sent without it, and it goes on by itself', async ({
    page,
    context,
}) => {
    await openThread(page);
    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible();
    await page.getByTestId('attach-document-input').setInputFiles(pdf(`later-${RUN}.pdf`));
    await expect(page.locator('[data-role="file-error"]')).toContainText('no connection');

    await page.getByTestId('composer-input').fill(`With the file ${RUN}`);
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('files-say')).toContainText('could not be added');
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(0);
    await expect(page.getByTestId('composer-input')).toHaveValue(`With the file ${RUN}`);

    await context.setOffline(false);
    await expect(rows(page)).toHaveAttribute('data-state', 'ready', STORED);

    // The file is with the server now: this reply can wait for the connection, with its file.
    await context.setOffline(true);
    await expect(page.getByTestId('offline-banner')).toBeVisible();
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('queued-send-chip')).toHaveCount(1);
    await expect(rows(page)).toHaveCount(0);
    await context.setOffline(false);
    const bubble = page.locator('[data-message]', { hasText: `With the file ${RUN}` });
    await expect(bubble).toHaveCount(1, STORED);
    await expect(bubble.locator('[data-role="media-attachment"]')).toContainText(
        `later-${RUN}.pdf`,
    );
});

test('FR-18: files can be dropped on the conversation and pasted; a copy that is also text is pasted as text', async ({
    page,
}) => {
    await fileDoor(page);
    await openThread(page);

    await bring(page, 'dragenter', 'dropped.pdf');
    await expect(page.getByTestId('file-drop')).toBeVisible();
    expect(await bring(page, 'drop', 'dropped.pdf')).toBe(false);
    await expect(page.getByTestId('file-drop')).toHaveCount(0);
    await expect(rows(page)).toHaveCount(1);

    expect(await bring(page, 'paste', 'pasted.pdf')).toBe(false);
    await expect(rows(page)).toHaveCount(2);
    expect(await bring(page, 'paste', 'table.pdf', 'A table as text')).toBe(true);
    await expect(rows(page)).toHaveCount(2);
});

test('T-03: files go without a text, in the order they have in the box, and never a second time', async ({
    page,
}) => {
    await fileDoor(page);
    const sent: { body: string; files?: string[]; idempotency_key: string }[] = [];
    await page.route(REPLY_DOOR, async (route) => {
        sent.push(route.request().postDataJSON());
        // The first try is lost without an answer.
        if (sent.length === 1) await route.abort('connectionreset');
        else await route.fulfill({ status: 201, json: { message_id: 'm-1' } });
    });
    await openThread(page);
    await page.getByTestId('attach-document-input').setInputFiles([pdf('one.pdf'), pdf('two.pdf')]);
    await expect(page.locator('[data-role="reply-file"][data-state="ready"]')).toHaveCount(2);

    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('send-failed-line')).toBeVisible();
    await expect(rows(page)).toHaveCount(2); // nothing is lost
    await page.getByTestId('composer-send').click();
    await expect(rows(page)).toHaveCount(0);

    expect(sent).toHaveLength(2);
    expect(sent[1]).toMatchObject({ body: '', files: ['file-1', 'file-2'] });
    expect(sent[1]?.idempotency_key).toBe(sent[0]?.idempotency_key); // the same send
    await page.getByTestId('composer-send').click(); // an empty box sends nothing
    expect(sent).toHaveLength(2);
});

test('SEC-04, §13: a refused file says why in words, holds the reply back, and goes with the keyboard', async ({
    page,
}) => {
    const door = await fileDoor(page, { refuse: { status: 422, code: 'infected' } });
    let sends = 0;
    await page.route(REPLY_DOOR, async (route) => {
        sends += 1;
        await route.fulfill({ status: 201, json: { message_id: 'm-1' } });
    });
    await openThread(page);
    await page.getByTestId('attach-document-input').setInputFiles(pdf('bad.pdf'));
    await expect(page.locator('[data-role="file-error"]')).toContainText('virus');
    await expect(page.locator('[data-role="file-retry"]')).toHaveCount(0); // it never gets better

    await page.getByTestId('composer-input').fill('Here it is');
    await page.getByTestId('composer-send').click();
    await expect(page.getByTestId('files-say')).not.toBeEmpty();
    expect(sends).toBe(0);

    // A scanner that does not answer is another matter: there the file can be tried again.
    door.refuse = { status: 503, code: 'not_checked' };
    await page.getByTestId('attach-document-input').setInputFiles(pdf('good.pdf'));
    await expect(rows(page)).toHaveCount(2);
    await page.locator('[data-role="file-remove"]').first().focus();
    await page.keyboard.press('Enter');
    await expect(rows(page)).toHaveCount(1);
    await expect(page.locator('[data-role="file-remove"]')).toBeFocused(); // the next file's

    door.refuse = null;
    await page.locator('[data-role="file-retry"]').click();
    await expect(rows(page)).toHaveAttribute('data-state', 'ready');
    await page.getByTestId('composer-send').click();
    await expect(rows(page)).toHaveCount(0);
    expect(sends).toBe(1);
});

test('B3-S06 G07: a file over the limit is refused before a byte of it is sent, with the limit in words', async ({
    page,
}) => {
    const door = await fileDoor(page, { maxBytes: 1024 });
    await openThread(page);
    await page.getByTestId('attach-open').click();
    await expect(page.getByTestId('attach-menu')).toContainText(/up to 1 kB each/i);
    await page.keyboard.press('Escape');
    await page.getByTestId('attach-document-input').setInputFiles(pdf('large.pdf', 2000));
    await expect(page.locator('[data-role="file-error"]')).toContainText('Too large');
    expect(door.posts).toBe(0);
});

test('N-04: a note takes no file and sends none; the files stay with the reply', async ({
    page,
}) => {
    await fileDoor(page);
    let note: Record<string, unknown> = {};
    await page.route(NOTE_DOOR, async (route) => {
        note = route.request().postDataJSON();
        await route.fulfill({ status: 201, json: { message_id: 'm-1' } });
    });
    await openThread(page);
    await page.getByTestId('attach-document-input').setInputFiles(pdf('mine.pdf'));
    await expect(rows(page)).toHaveAttribute('data-state', 'ready');

    await page.getByTestId('mode-note').click();
    await expect(page.getByTestId('attach-open')).toHaveCount(0);
    await expect(rows(page)).toHaveCount(0);
    await expect(page.getByTestId('files-wait-for-reply')).toBeVisible();
    expect(await bring(page, 'paste', 'note.pdf')).toBe(false);
    await expect(page.getByTestId('files-say')).toContainText('note carries no files');
    await page.getByTestId('composer-input').fill('only words');
    await page.getByTestId('composer-send').click();
    await expect.poll(() => note.body).toBe('only words');
    expect(note).not.toHaveProperty('files');

    await page.getByTestId('mode-reply').click();
    await expect(rows(page)).toHaveCount(1);
});

test('§13, NFR: on a phone the choice is a sheet with 44 px rows, nothing runs out of the page, and axe finds nothing', async ({
    page,
}) => {
    await fileDoor(page);
    await openThread(page, V375);
    await page
        .getByTestId('attach-document-input')
        .setInputFiles(pdf('a-very-long-file-name-that-does-not-fit-on-a-phone-screen.pdf'));
    await expect(rows(page)).toHaveAttribute('data-state', 'ready');
    expect(
        await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
    ).toBe(true);

    await page.getByTestId('attach-open').click();
    const row = await page.getByTestId('attach-photo').boundingBox();
    expect(row?.height).toBeGreaterThanOrEqual(44);
    const axe = await new AxeBuilder({ page })
        .include('[data-testid="composer"]')
        .withTags(['wcag2a', 'wcag2aa'])
        .analyze();
    expect(axe.violations).toEqual([]);
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('attach-menu')).toHaveCount(0);
    await expect(page.getByTestId('attach-open')).toBeFocused();
});
