import { expect, test } from './support/browser';
import {
  checkoutCalls, createAdminOrder, createShopper, financialCalls, hasSelectionFilter, hosted,
  login, readOrder, resetCheckout, resetFixtureModes, setSelectionMode,
} from './support/shopper';
import type { Page } from '@playwright/test';

test.afterEach(async ({ page }) => resetFixtureModes(page));

async function openPayLink(page: Page, method: '' | 'credit_key' | 'ck_test_card') {
  await resetCheckout(page);
  const buyer = await createShopper(page);
  const order = await createAdminOrder(page, { customer_id: buyer.id, payment_method: method });
  await login(page, buyer.username, buyer.password);
  await page.goto(order.pay_url);
  return order;
}

test('storage control: admin-created Credit Key order pays through its pay link with cancel and retry', async ({ page }) => {
  const order = await openPayLink(page, 'credit_key');
  await page.route(url => url.pathname === new URL(order.pay_url).pathname, async route => {
    if (route.request().method() !== 'POST') return route.fallback();
    const response = await route.fetch({ maxRedirects: 0 });
    const destination = response.headers().location;
    if (response.status() !== 302 || !hosted.test(destination ?? '')) return route.fulfill({ response });
    await route.fulfill({ contentType: 'text/html', body: `<script>location.replace(${JSON.stringify(destination)})</script>` });
  });
  const submit = page.locator('#place_order');
  await page.locator('#payment_method_credit_key').check();
  await submit.click();
  await expect(page).toHaveURL(hosted);
  await page.getByRole('link', { name: 'Cancel checkout' }).click();
  await expect(page).toHaveURL(order.pay_url);
  await page.locator('#payment_method_credit_key').check();
  await submit.click();
  await expect(page).toHaveURL(hosted);
  await page.getByRole('link', { name: 'Return to store' }).click();
  await expect(page).toHaveURL(/order-received/);
  const starts = await checkoutCalls(page);
  expect(starts).toHaveLength(2);
  expect(starts[0].body.remote_id).toBe(starts[1].body.remote_id);
  const saved = await readOrder(page, order.id);
  for (const start of starts) expect(start.body.charges.grand_total).toBe(saved.total);
  expect(await checkoutCalls(page, 'complete_checkout')).toHaveLength(1);
});

for (const method of ['ck_test_card', 'credit_key'] as const) {
  test(`storage control: admin-created ${method} order paid with the card never starts Credit Key`, async ({ page }) => {
    const order = await openPayLink(page, method);
    await page.locator('#payment_method_ck_test_card').check();
    await page.locator('#place_order').click();
    await expect(page).toHaveURL(/order-received/);
    expect((await readOrder(page, order.id)).payment_method).toBe('ck_test_card');
    expect(await financialCalls(page)).toEqual([]);
  });
}

test('storage control: pay link with no selection requires a choice', async ({ page }) => {
  test.skip(!await hasSelectionFilter(page), 'Requires the WooCommerce 11.4.0 selection filter.');
  await setSelectionMode(page, 'none');
  await openPayLink(page, '');
  await expect(page.locator('input[name=payment_method]:checked')).toHaveCount(0);
  await page.locator('#place_order').click();
  await expect(page.getByText(/please select a payment method/i).first()).toBeVisible();
  expect(await financialCalls(page)).toEqual([]);
});
