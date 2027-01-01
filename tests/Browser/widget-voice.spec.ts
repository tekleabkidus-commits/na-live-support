// Doc 13 FR-16 / FR-19 / NFR-01 / §13, B3-S06 G08 — THE VOICE RECORDER, with Chromium's own fake
// microphone (a beep): record, stop, listen, send or discard; the recording stays on the device until
// Send; it ends when the panel closes; every refusal is a plain line and the text composer keeps working.
//
// The platform flag has no store yet (Doc 16 brings it), so a browser test cannot switch it on. voiceOn()
// answers the three doors the way the server answers them with the flag on; WidgetVoiceTest proves those answers.
import AxeBuilder from '@axe-core/playwright';
import { expect, test, type FrameLocator, type Page } from '@playwright/test';
import { openWidget } from './support/panel';

// The browser of the tests has no window in which it could ask a visitor: without the second switch it answers that it
// cannot do this at all. With it every question for the microphone gets a yes.
test.use({
    launchOptions: {
        args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'],
    },
});
test.setTimeout(120_000);

async function voiceOn(page: Page): Promise<void> {
    await page.route(/\/w\/[^/]+\.js(\?|$)/, async (route) => {
        const response = await route.fetch();
        const body = await response.text();
        await route.fulfill({ response, body: body.replace('"voice":false', '"voice":true') });
    });
    await page.route(/\/w\/panel\/[^?]+\?.*frame=panel/, async (route) => {
        const response = await route.fetch();
        const headers = { ...response.headers() };
        headers['permissions-policy'] = 'microphone=(self)';
        headers['content-security-policy'] = (headers['content-security-policy'] ?? '').replace(
            "media-src 'self'",
            "media-src 'self' blob:",
        );
        await route.fulfill({ response, headers });
    });
    await page.route(/\/api\/widget\/v1\/config/, async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as { capabilities?: { voice: boolean } };
        if (body.capabilities) body.capabilities.voice = true;
        await route.fulfill({ response, json: body });
    });
    // Counts what the page asks the browser for, and keeps the tracks it was given.
    await page.addInitScript(() => {
        const w = window as unknown as { __asked: number; __tracks: MediaStreamTrack[] };
        w.__asked = 0;
        w.__tracks = [];
        const devices = navigator.mediaDevices;
        if (!devices) return;
        const real = devices.getUserMedia.bind(devices);
        devices.getUserMedia = async (c) => {
            w.__asked++;
            const stream = await real(c);
            w.__tracks.push(...stream.getTracks());
            return stream;
        };
    });
}

const frameOf = (page: Page) => page.frames().find((f) => f.url().includes('frame=panel'))!;
const asked = (page: Page): Promise<number> =>
    frameOf(page).evaluate(() => (window as unknown as { __asked: number }).__asked);
const liveTracks = (page: Page): Promise<number> =>
    frameOf(page).evaluate(
        () =>
            (window as unknown as { __tracks: MediaStreamTrack[] }).__tracks.filter(
                (track) => track.readyState === 'live',
            ).length,
    );

async function startVoice(panel: FrameLocator): Promise<void> {
    await panel.locator('#nlw-tab-messages').click();
    await panel.locator('[data-role=attach-start]').click();
    await panel.locator('[data-role=attach-menu]').getByRole('menuitem').last().click();
}

const stageOf = (panel: FrameLocator) => panel.locator('[data-role=voice]');

test('FR-16: record, stop, listen, send — nothing leaves the device before Send; the voice note arrives and plays, with its length', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['microphone']);
    await voiceOn(page);
    let uploads = 0;
    page.on('request', (r) => {
        if (r.url().endsWith('/api/widget/v1/media') && r.method() === 'POST') uploads++;
    });
    const { panel } = await openWidget(page);
    await expect(page.locator('iframe#nlw-panel')).toHaveAttribute('allow', /microphone/);
    await expect(page.locator('iframe#nlw-launcher')).not.toHaveAttribute('allow', /microphone/);

    await panel.locator('#nlw-tab-messages').click();
    await panel.locator('[data-role=attach-start]').click();
    const menu = panel.locator('[data-role=attach-menu]');
    await expect(menu.getByRole('menuitem')).toHaveCount(3);
    await expect(menu).toContainText('Recording is held on your device until you send it.');
    expect(await asked(page)).toBe(0); // the microphone is asked for by this press and never before
    await menu.getByRole('menuitem').last().click();

    const voice = stageOf(panel);
    await expect(voice).toHaveAttribute('data-stage', 'recording', { timeout: 15000 });
    await expect(panel.locator('[data-role=voice-stop]')).toBeFocused();
    await expect(panel.locator('[data-role=voice-time]')).toHaveText('0:02', { timeout: 15000 });
    await panel.locator('[data-role=voice-stop]').press('Enter');

    await expect(voice).toHaveAttribute('data-stage', 'ready');
    expect(await liveTracks(page)).toBe(0); // the microphone is closed the moment the recording ends
    await expect(panel.locator('[data-role=voice-send]')).toBeFocused();
    const own = voice.locator('audio');
    await expect(own).toHaveAttribute('aria-label', /^Voice note, \d+ seconds$/);
    await expect
        .poll(() => own.evaluate((a: HTMLAudioElement) => Number.isFinite(a.duration)))
        .toBe(true); // it can be listened to (the frame's media-src lets the blob in), and the scrubber knows the length
    expect(uploads).toBe(0);

    await panel.locator('[data-role=voice-send]').click();
    const message = panel.locator('[data-message][data-author=customer]').last();
    await expect(message).toHaveAttribute('data-delivery', 'delivered', { timeout: 20000 });
    await expect(voice).toHaveCount(0);
    expect(uploads).toBe(1);
    const player = message.locator('[data-role=media][data-kind=voice] audio');
    await expect(player).toBeVisible({ timeout: 45000 }); // after the scan (Doc 04 SEC-04)
    await expect(player).toHaveAttribute('src', /^\/api\/widget\/v1\/media\//);
    await expect(player).toHaveAttribute('aria-label', /^Voice note, \d+ seconds?$/);
    await expect
        .poll(() => player.evaluate((a: HTMLAudioElement) => a.readyState))
        .toBeGreaterThan(0);
});

test('closing the panel ends the recording and drops it; Discard and Esc do the same and the panel stays', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['microphone']);
    await voiceOn(page);
    const { panel } = await openWidget(page);
    const chat = (method: 'open' | 'close') =>
        page.evaluate(
            (m) =>
                (
                    window as unknown as { PlatformChat: Record<'open' | 'close', () => void> }
                ).PlatformChat[m](),
            method,
        );

    await startVoice(panel);
    await expect(stageOf(panel)).toHaveAttribute('data-stage', 'recording', { timeout: 15000 });
    expect(await liveTracks(page)).toBe(1);
    await chat('close');
    await expect.poll(() => liveTracks(page)).toBe(0);
    await chat('open');
    await expect(stageOf(panel)).toHaveCount(0);

    await startVoice(panel);
    await expect(stageOf(panel)).toHaveAttribute('data-stage', 'recording', { timeout: 15000 });
    await panel.locator('[data-role=voice-stop]').press('Escape');
    await expect(stageOf(panel)).toHaveCount(0);
    await expect(panel.locator('[role=dialog]').first()).toBeVisible();
    await expect(panel.locator('[data-role=attach-start]')).toBeFocused();
    expect(await liveTracks(page)).toBe(0);

    await startVoice(panel);
    await expect(stageOf(panel)).toHaveAttribute('data-stage', 'recording', { timeout: 15000 });
    await panel.locator('[data-role=voice-discard]').click();
    await expect(stageOf(panel)).toHaveCount(0);
    expect(await liveTracks(page)).toBe(0);
    await expect(panel.locator('[data-message][data-author=customer]')).toHaveCount(0);
});

test('a refused microphone is a plain line; the visitor can still write', async ({ page }) => {
    await voiceOn(page);
    // What a browser answers when the visitor said no.
    await page.addInitScript(() => {
        navigator.mediaDevices.getUserMedia = () =>
            Promise.reject(new DOMException('', 'NotAllowedError'));
    });
    const { panel } = await openWidget(page);
    await startVoice(panel);
    await expect(stageOf(panel)).toHaveAttribute('data-stage', 'refused', { timeout: 15000 });
    await expect(stageOf(panel).getByRole('alert')).toContainText('may not use your microphone');
    await expect(stageOf(panel)).not.toContainText(/error|fail|denied/i);
    await panel.locator('textarea').fill('[FIXTURE] then I write');
    await panel.locator('textarea').press('Enter');
    await expect(panel.locator('[data-message][data-author=customer]')).toContainText(
        'then I write',
    );
});

for (const [name, script, words] of [
    [
        'no microphone',
        () => {
            navigator.mediaDevices.getUserMedia = () =>
                Promise.reject(new DOMException('', 'NotFoundError'));
        },
        'No microphone was found',
    ],
    [
        'a browser that cannot record',
        () => {
            delete (window as unknown as { MediaRecorder?: unknown }).MediaRecorder;
        },
        'This browser cannot record voice notes',
    ],
    [
        'a browser inside an app that gives no microphone',
        () => {
            navigator.mediaDevices.getUserMedia = () =>
                Promise.reject(new DOMException('', 'NotSupportedError'));
        },
        'This browser cannot record voice notes',
    ],
    [
        'a frame that is not secure',
        () => {
            Object.defineProperty(window, 'isSecureContext', { get: () => false });
        },
        'only on a secure (https) page',
    ],
] as Array<[string, () => void, string]>) {
    test(`${name}: an honest line, and the text composer keeps working`, async ({
        page,
        context,
    }) => {
        await context.grantPermissions(['microphone']);
        await voiceOn(page);
        await page.addInitScript(script);
        const { panel } = await openWidget(page);
        await startVoice(panel);
        await expect(stageOf(panel).getByRole('alert')).toContainText(words, { timeout: 15000 });
        await expect(panel.locator('textarea')).toBeEditable();
        await panel.locator('[data-role=voice-discard]').click();
        await expect(stageOf(panel)).toHaveCount(0);
    });
}

test('a send that did not get through keeps the recording; the second press sends it', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['microphone']);
    await voiceOn(page);
    let first = true;
    await page.route(/\/api\/widget\/v1\/media$/, async (route) => {
        if (route.request().method() === 'POST' && first) {
            first = false;
            await route.abort('connectionfailed');
        } else await route.continue();
    });
    const { panel } = await openWidget(page);
    await startVoice(panel);
    await expect(panel.locator('[data-role=voice-time]')).toHaveText('0:01', { timeout: 15000 });
    await panel.locator('[data-role=voice-stop]').click();
    await panel.locator('[data-role=voice-send]').click();
    await expect(stageOf(panel).getByRole('alert')).toContainText('It is still here');
    await panel.locator('[data-role=voice-send]').click();
    await expect(panel.locator('[data-message][data-author=customer]')).toHaveCount(1);
    await expect(stageOf(panel)).toHaveCount(0);
});

for (const scheme of ['light', 'dark'] as const) {
    test(`§13 (${scheme}): the recorder passes axe while it records and when it is ready; with reduced motion nothing blinks`, async ({
        page,
        context,
    }) => {
        await context.grantPermissions(['microphone']);
        await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' });
        await voiceOn(page);
        const { panel } = await openWidget(page);
        await startVoice(panel);
        await expect(stageOf(panel)).toHaveAttribute('data-stage', 'recording', { timeout: 15000 });
        const dot = panel.locator('.nlw-voice-dot');
        expect(await dot.evaluate((el) => getComputedStyle(el).animationName)).toBe('none');
        const serious = async (): Promise<string[]> =>
            (
                await new AxeBuilder({ page })
                    .options({ iframes: true })
                    .include('iframe#nlw-panel')
                    .analyze()
            ).violations
                .filter((v) => ['serious', 'critical'].includes(v.impact ?? ''))
                .map((v) => v.id);
        expect(await serious()).toEqual([]);
        await panel.locator('[data-role=voice-stop]').click();
        await expect(stageOf(panel)).toHaveAttribute('data-stage', 'ready');
        expect(await serious()).toEqual([]);
    });
}
