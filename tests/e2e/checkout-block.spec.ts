import type { Page, Request } from '@playwright/test';
import { addSyntheticProduct, expect, test } from './support/browser';
import { checkoutCalls, expectReadableError, failCheckoutOnce, fillBilling, hosted, resetCheckout } from './support/shopper';

const billing = {
  email: 'shopper@example.invalid', first_name: 'Synthetic', last_name: 'Shopper',
  address_1: '100 Main Street', address_2: '', city: 'San Francisco', state: 'CA',
  postcode: '94105', country: 'US', phone: '4155550100',
};

function isCheckoutPost(request: Request) {
  const url = new URL(request.url());
  return request.method() === 'POST' && url.origin === 'http://wp' && url.pathname === '/wp-json/wc/store/v1/checkout';
}

function checkoutState(page: Page) {
  return page.evaluate(() => {
    const data = (window as any).wp?.data;
    const checkout = data?.select('wc/store/checkout');
    const payment = data?.select('wc/store/payment');
    const cart = data?.select('wc/store/cart');
    return {
      ready: document.readyState,
      checkoutStatus: checkout?.getCheckoutStatus(),
      calculating: checkout?.isCalculating(),
      paymentInitialized: payment?.paymentMethodsInitialized(),
      creditKeySelected: payment?.getActivePaymentMethod() === 'credit_key',
      items: cart?.getCartData()?.items?.map(({ id, quantity }: { id: number; quantity: number }) => ({ id, quantity })),
      total: cart?.getCartTotals()?.total_price,
      validationFields: Object.keys(data?.select('wc/store/validation')?.getValidationErrors() ?? {}),
      notices: [...document.querySelectorAll('.wc-block-components-notice-banner')].map(node =>
        (node.textContent ?? '').replace(/https?:\/\/\S+|\S+@\S+|\b(?:pk|sk|wc_order)_[\w-]+/gi, '[redacted]').trim().slice(0, 240)),
    };
  });
}

test('Checkout block exposes the Credit Key icon and continue label', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await expect(page.getByRole('img', { name: 'Credit Key', exact: true })).toBeVisible();
  const paymentMethod = page.getByRole('radio', { name: 'Credit Key' });
  if (!(await paymentMethod.isChecked())) await paymentMethod.check();
  await expect(page.getByRole('button', { name: 'Continue with Credit Key' })).toBeVisible();
});

test('Checkout block submits, returns after cancellation, retries and completes', async ({ page }, testInfo) => {
  await resetCheckout(page);
  let posted = false;
  let upstreamStatus: number | undefined;
  let order: any;
  await page.route('**/wp-json/wc/store/v1/checkout*', async route => {
    if (!isCheckoutPost(route.request())) return route.fallback();
    posted = true;
    const response = await route.fetch({ maxRedirects: 0, maxRetries: 0, timeout: 5_000 }).catch(() => null);
    if (!response) return route.abort();
    upstreamStatus = response.status();
    order = await response.json().catch(() => null);
    await route.fulfill({ response });
  });
  const { items: [{ id, name }] } = await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await fillBilling(page);
  await page.getByRole('textbox', { name: /^Phone/ }).press('Tab');
  await expect.poll(async () => {
    const cart = await page.request.get('/wp-json/wc/store/v1/cart');
    return cart.ok() ? (await cart.json()).billing_address : undefined;
  }, { message: 'WooCommerce saved the browser-entered billing address to the cart session' }).toMatchObject(billing);
  const submit = page.getByRole('button', { name: 'Continue with Credit Key' });
  const submitCheckout = async (attempt: number) => {
    const redirect = `https://staging.creditkey.com/app/fake-checkout/${attempt}`;
    const [response] = await Promise.all([
      page.waitForResponse(value => isCheckoutPost(value.request()), { timeout: 5_000 }),
      submit.click(),
    ]);
    const payload = response.request().postDataJSON();
    expect(payload.payment_method).toBe('credit_key');
    expect(payload.billing_address).toMatchObject(billing);
    expect(String(payload.expected_total)).toBe('10000');
    expect(response.status()).toBe(200);
    expect(order?.payment_result?.redirect_url).toBe(redirect);
    await expect(page).toHaveURL(redirect);
    const result = await page.request.get(`/wp-json/wc/store/v1/order/${order.order_id}`, {
      params: { key: order.order_key, billing_email: billing.email },
    });
    expect(result.status()).toBe(200);
    const persisted = await result.json();
    expect(persisted.id).toBe(order.order_id);
    expect(persisted.totals.total_price).toBe('10000');
    expect(persisted.items).toMatchObject([{ name, quantity: 1 }]);
    const calls = await checkoutCalls(page);
    expect(calls).toHaveLength(attempt);
    expect(calls[attempt - 1].body).toMatchObject({
      remote_id: String(order.order_id), charges: { grand_total: '100.00' },
    });
  };

  await submitCheckout(1);
  await page.getByRole('link', { name: 'Cancel checkout' }).click();
  posted = false;
  upstreamStatus = undefined;
  order = undefined;
  let before: Awaited<ReturnType<typeof checkoutState>> | undefined;
  try {
    await expect(page).toHaveURL(/\/checkout\/$/);
    await expect(page.getByRole('radio', { name: 'Credit Key' })).toBeChecked();
    await expect.poll(() => checkoutState(page)).toMatchObject({
      checkoutStatus: 'idle', calculating: false, paymentInitialized: true, creditKeySelected: true,
      items: [{ id, quantity: 1 }], total: '10000', validationFields: [],
    });
    await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveValue(billing.email);
    const address = page.getByRole('group', { name: 'Billing address' });
    await expect(address.getByText('Synthetic Shopper', { exact: true })).toBeVisible();
    await expect(address.getByText('100 Main Street, San Francisco, CA 94105, United States (US), 4155550100', { exact: true })).toBeVisible();
    await expect(submit).toBeEnabled();
    before = await checkoutState(page);
    await submitCheckout(2);
  } catch (error) {
    const detail = JSON.stringify({
      posted, status: upstreamStatus,
      responseCode: typeof order?.code === 'string' && /^woocommerce_[a-z_]{1,80}$/.test(order.code) ? order.code : undefined,
      hostedRedirect: typeof order?.payment_result?.redirect_url === 'string' && hosted.test(order.payment_result.redirect_url),
      before, after: await checkoutState(page).catch(() => null),
    });
    console.log(detail);
    await testInfo.attach('Retry diagnostics', { body: detail, contentType: 'application/json' });
    throw error;
  }
  await page.getByRole('link', { name: 'Return to store' }).click();
  await expect(page).toHaveURL(/\/order-received\//);
  expect(await checkoutCalls(page, 'complete_checkout')).toHaveLength(1);
});

test('Checkout block displays a gateway error and can retry', async ({ page }) => {
  await resetCheckout(page);
  await failCheckoutOnce(page);
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await fillBilling(page);
  const submit = page.getByRole('button', { name: 'Continue with Credit Key' });
  await submit.click();
  const text = /Credit Key could not start checkout\. Please try again\./;
  await expectReadableError(page.locator('.wc-block-components-notice-banner').filter({ hasText: text }), text);
  expect(await checkoutCalls(page)).toHaveLength(1);
  await expect(submit).toBeEnabled();
  await submit.click();
  await expect(page).toHaveURL(hosted);
  expect(await checkoutCalls(page)).toHaveLength(2);
});

test('Checkout block displays the core cart-total rejection and can retry', async ({ page }) => {
  await resetCheckout(page);
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await fillBilling(page);
  await page.route('**/wp-json/wc/store/v1/checkout*', async route => {
    if (route.request().method() !== 'POST') return route.fallback();
    const data = route.request().postDataJSON();
    expect(String(data.expected_total)).toBe('10000');
    await route.fallback({ postData: { ...data, expected_total: '4000' } });
  });
  const submit = page.getByRole('button', { name: 'Continue with Credit Key' });
  const rejection = page.waitForResponse(response => response.url().includes('/wc/store/v1/checkout') && response.request().method() === 'POST');
  await submit.click();
  const response = await rejection;
  expect(response.status()).toBe(409);
  const { message } = await response.json();
  expect(message).toContain('The order total changed');
  const text = /The order total changed from \$40\.00 to \$100\.00/;
  const error = page.locator('.wc-block-components-notice-banner').filter({ hasText: text });
  await expectReadableError(error, text);
  expect(await checkoutCalls(page)).toHaveLength(0);
  await expect(submit).toBeEnabled();
  await page.unroute('**/wp-json/wc/store/v1/checkout*');
  await submit.click();
  await expect(page).toHaveURL(hosted);
  expect(await checkoutCalls(page)).toHaveLength(1);
});

test('Checkout block withdraws a selected option when cart total falls below minimum', async ({ page }) => {
  await resetCheckout(page);
  const cart = await addSyntheticProduct(page, 'synthetic-threshold-product');
  const [{ key }] = cart.items;
  await page.goto('/checkout/');
  const paymentMethod = page.getByRole('radio', { name: 'Credit Key' });
  const submit = page.getByRole('button', { name: 'Continue with Credit Key' });
  await expect(paymentMethod).toHaveCount(0);
  await addSyntheticProduct(page, 'synthetic-threshold-product');
  await page.reload();
  await expect(paymentMethod).toBeChecked();
  await expect(submit).toBeEnabled();
  await page.evaluate(async itemKey => {
    const data = (window as any).wp.data;
    await data.dispatch('wc/store/cart').changeCartItemQuantity(itemKey, 1);
  }, key);
  await expect(paymentMethod).toHaveCount(0);
  await expect(submit).toHaveCount(0);
  expect(await checkoutCalls(page)).toHaveLength(0);
});
