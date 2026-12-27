// TEST ONLY (Doc 18, ADR 0024): a real browser against the production stack.
//   1. the login page loads over HTTPS with no failed file, script error or CSP block;
//   2. a live-update connection opens over wss and receives a message the app publishes;
//   3. signing in works (secure cookie, CSRF, the trusted edge).
// The certificate itself is checked by run.sh with curl and openssl; the browser is told
// to accept it because the test authority is not installed in it.
import { execFileSync } from 'node:child_process';
import { chromium } from '@playwright/test';

const { APP_DOMAIN, REVERB_KEY, PROOF_PASSWORD, PUSH_COMMAND } = process.env;
const fail = (message) => {
    console.error(`BROWSER FAILED: ${message}`);
    process.exit(1);
};

const browser = await chromium.launch({
    args: [`--host-resolver-rules=MAP ${APP_DOMAIN} 127.0.0.1`, '--no-proxy-server'],
});
const page = await browser.newPage({ ignoreHTTPSErrors: true });
const problems = [];
page.on('pageerror', (e) => problems.push(`script error: ${e.message}`));
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('requestfailed', (r) => problems.push(`request failed: ${r.url()}`));

const response = await page.goto(`https://${APP_DOMAIN}/login`, { waitUntil: 'networkidle' });
if (response.status() !== 200) fail(`login page answered ${response.status()}`);
await page.locator('#login-email').waitFor({ state: 'visible' });
if (problems.length > 0) fail(problems.join('\n'));
console.log('login page: 200 over https, no failed file, no script error, no CSP block');

await page
    .evaluate(
        ([url]) =>
            new Promise((resolve, reject) => {
                const socket = new WebSocket(url);
                window.proof = { messages: [] };
                const timer = setTimeout(() => reject(new Error('no connection in 15 s')), 15000);
                socket.onerror = () => reject(new Error('the live-update connection was refused'));
                socket.onmessage = (event) => {
                    const message = JSON.parse(event.data);
                    window.proof.messages.push(message);
                    if (message.event === 'pusher:connection_established') {
                        socket.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel: 'production-proof' } }));
                    }
                    if (message.event === 'pusher_internal:subscription_succeeded') {
                        clearTimeout(timer);
                        resolve();
                    }
                };
            }),
        [`wss://${APP_DOMAIN}/app/${REVERB_KEY}?protocol=7&client=js&version=8.4.0&flash=false`],
    )
    .catch((e) => fail(e.message));
console.log('live updates: connected over wss and subscribed');

execFileSync('bash', ['-c', PUSH_COMMAND], { stdio: 'inherit' });
await page
    .waitForFunction(() => window.proof.messages.some((m) => m.event === 'proof.push'), undefined, { timeout: 15000 })
    .catch(() => fail('the message the app published never arrived'));
console.log('live updates: the message the app published arrived in the browser');

await page.locator('#login-email').fill('agent@fixture.example');
await page.locator('#login-password').fill(PROOF_PASSWORD);
await page.getByTestId('login-submit').click();
await page
    .waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20000 })
    .catch(() => fail('sign-in did not work'));
const session = (await page.context().cookies()).filter((c) => c.httpOnly);
if (session.length === 0 || session.some((c) => !c.secure)) fail('the session cookie is not Secure');
console.log(`sign-in: works, now on ${new URL(page.url()).pathname}, session cookie is Secure`);
await browser.close();
