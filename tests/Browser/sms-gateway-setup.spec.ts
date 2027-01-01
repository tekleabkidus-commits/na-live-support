import { expect, test } from '@playwright/test';
import {
    axeClean,
    clearThrottle,
    login,
    seedSmsScreens,
    setAgentLocale,
    setTheme,
    V1440,
} from './support/sms-screens';

/*
 * Doc 14 FR-07 / FR-08 / §8 (ADR 0092) — a gateway set up from nothing on the screen: added switched off, a route to
 * it, the report address shown once, switched on and off again, removed. Nothing here sends a message.
 */

test.beforeAll(() => seedSmsScreens());

test.beforeEach(() => clearThrottle());

test.afterAll(() => setAgentLocale('en'));

// A prefix keeps its one route for good, so every run takes its own.
const prefix = '+88' + String(Date.now()).slice(-7);
const name = 'Fixture vendor ' + prefix;

test('a gateway from the first field to its removal', async ({ page }) => {
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/sms/gateways');

    // a company that is not on the list: the technical part is open, and a refusal stands beside its field
    await page.getByTestId('gateway-add').click();
    await page.getByTestId('gateway-kind').selectOption('own');
    await page.getByTestId('gateway-name').fill(name);
    await page.getByTestId('gateway-base-url').fill('https://sms.fixture.example/v1');
    await page.getByTestId('gateway-new-credential').fill('FAKECRED-setup');
    await page.getByTestId('gateway-save').click();
    await expect(page.getByTestId('gateway-field-to')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByTestId('gateway-field-to')).toBeFocused();
    await axeClean(page, 'the form with a refusal');

    await page.getByTestId('gateway-field-to').fill('phone');
    await page.getByTestId('gateway-field-text').fill('msg');
    await page.getByTestId('gateway-auth-style').selectOption('bearer');
    await page.getByTestId('gateway-error-path').fill('result.error');
    await page.getByTestId('gateway-rate-add').click();
    const rate = page.locator('[data-rate-row] input');
    await rate.nth(0).fill(prefix);
    await rate.nth(1).fill('0,75');
    await page.getByTestId('gateway-save').click();
    await expect(page.getByTestId('gateway-rates').getByRole('alert')).toBeVisible();
    await rate.nth(1).fill('0.75');
    await page.getByTestId('gateway-save').click();

    // added, switched off, and it says what is missing
    const detail = page.getByTestId('gateway-detail');
    await expect(page.getByTestId('gateway-active')).toHaveText('Switched off');
    await expect(page.getByTestId('gateway-missing')).toContainText('A route');
    await expect(page.getByTestId('gateway-rate-card')).toContainText('0.75 ETB');
    await expect(page.getByTestId('credential-saved')).toBeVisible();
    await expect(detail).not.toContainText('FAKECRED');

    // the field of the vendor's refusal comes back as it was typed
    await page.getByTestId('gateway-edit').click();
    await page.getByTestId('gateway-technical').locator('summary').click();
    await expect(page.getByTestId('gateway-error-path')).toHaveValue('result.error');
    await page.getByTestId('gateway-form').getByRole('button', { name: 'Cancel' }).click();

    // the route, and where the number would go: nowhere while the gateway is off
    await page.getByTestId('route-add').click();
    await page.getByTestId('route-prefix').fill(prefix);
    await page.getByTestId('route-primary').selectOption({ label: name + ' (off)' });
    await page.getByTestId('route-save').click();
    await expect(page.locator(`[data-route="${prefix}"]`)).toContainText(name);
    await page.getByTestId('resolver-phone').fill(prefix + '123');
    await page.getByTestId('resolver-run').click();
    await expect(page.getByTestId('resolver-result')).toContainText('switched off');

    // the address: asked first, shown once, closed only after "I have stored it"
    await page.getByTestId('dlr-rotate').click();
    await axeClean(page, 'the question before a new address');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('sms-dialog')).toBeHidden();
    await expect(page.getByTestId('dlr-rotate')).toBeFocused();
    await page.getByTestId('dlr-rotate').click();
    await page.getByTestId('sms-dialog-confirm').click();
    const address = page.getByTestId('gateway-once-report_address');
    await expect(address).toContainText('/api/webhooks/sms/dlr/');
    const given = (await address.textContent()) ?? '';
    await page.getByTestId('gateway-cards').locator('.sms-card').first().click();
    await expect(address).toHaveText(given); // another card does not push it away
    await expect(page.getByTestId('gateway-once-done')).toBeDisabled();
    await page.getByTestId('gateway-once-stored').check();
    await page.getByTestId('gateway-once-done').click();
    await page.reload();
    await page.getByTestId('gateway-card-' + name).click();
    await expect(page.locator('body')).not.toContainText(given.slice(-64));

    // on is a question of its own; off again names the route
    await page.getByTestId('gateway-switch').click();
    await page.getByTestId('sms-dialog-confirm').click();
    await expect(page.getByTestId('gateway-active')).toHaveText('On');
    await page.getByTestId('resolver-phone').fill(prefix + '123');
    await page.getByTestId('resolver-run').click();
    await expect(page.getByTestId('resolver-result')).toContainText(name);
    await page.getByTestId('gateway-switch').click();
    await expect(page.getByTestId('gateway-ask-routes')).toContainText(prefix);
    await page.getByTestId('sms-dialog-confirm').click();
    await expect(page.getByTestId('gateway-active')).toHaveText('Switched off');

    // the route off, on, off
    const route = page.locator(`[data-route="${prefix}"]`);
    await route.getByTestId('route-off').click();
    await route.getByTestId('route-on').click();
    await route.getByTestId('route-off').click();
    await expect(route.getByTestId('route-on')).toBeVisible();

    await page.getByTestId('gateway-remove').click();
    await page.getByTestId('sms-dialog-confirm').click();
    await expect(page.getByTestId('gateway-said')).toContainText(name);
    await expect(page.getByTestId('gateway-card-' + name)).toHaveCount(0);
});

for (const theme of ['light', 'dark'] as const) {
    test(`the form of a known company — ${theme}, axe-clean`, async ({ page }) => {
        await login(page);
        await page.setViewportSize(V1440);
        await setTheme(page, theme);
        await page.goto('/admin/sms/gateways');
        await setTheme(page, theme);
        await page.getByTestId('gateway-add').click();
        await expect(page.getByTestId('gateway-base-url')).toHaveValue(/^https:/);
        await expect(page.getByTestId('gateway-technical')).not.toHaveAttribute('open', '');
        await axeClean(page, `gateway form ${theme}`);
    });
}

test('the am leg: the form is in Amharic', async ({ page }) => {
    setAgentLocale('am');
    await login(page);
    await page.setViewportSize(V1440);
    await page.goto('/admin/sms/gateways');
    await page.getByTestId('gateway-add').click();
    await expect(page.getByTestId('gateway-form')).toContainText('አዲስ መተላለፊያ');
});
