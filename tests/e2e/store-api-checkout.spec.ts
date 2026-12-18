import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';

async function prepareCheckout(request: APIRequestContext) {
  const headers = { 'X-CK-Test-Token': process.env.CK_TEST_RUN_TOKEN! };
  const reset = await request.post('/wp-json/ck-test/v1/fake/reset', { headers });
  expect(reset.ok()).toBe(true);
  const products = await request.get('/wp-json/wc/store/v1/products?slug=synthetic-checkout-product');
  expect(products.ok()).toBe(true);
  const [{ id }] = await products.json();
  const emptyCart = await request.get('/wp-json/wc/store/v1/cart');
  expect(emptyCart.ok()).toBe(true);
  const add = await request.post('/wp-json/wc/store/v1/cart/add-item', {
    headers: { Nonce: emptyCart.headers().nonce }, data: { id, quantity: 1 },
  });
  expect(add.status()).toBe(201);
  const address = { first_name: 'Test', last_name: 'Customer', address_1: '100 Main St', city: 'San Francisco',
    state: 'CA', postcode: '94105', country: 'US', phone: '4155550100' };
  const submit = () => request.post('/wp-json/wc/store/v1/checkout', {
    headers: { Nonce: add.headers().nonce },
    data: { billing_address: { ...address, email: 'guest@example.invalid' }, shipping_address: address,
      payment_method: 'credit_key', expected_total: '10000' },
  });
  return { headers, submit };
}

test('live Store API checkout journals a redirect and completes its browser return', async ({ request, page }) => {
  const { headers, submit } = await prepareCheckout(request);
  const check = await submit();
  expect(check.status(), await check.text()).toBe(200);
  const order = await check.json();
  expect(order.payment_result.redirect_url).toBe('https://staging.creditkey.com/app/fake-checkout/1');

  const journal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(journal.ok()).toBe(true);
  const calls = (await journal.json()).filter((entry: { path: string }) => entry.path === '/ecomm/begin_checkout');
  expect(calls).toHaveLength(1);
  expect(calls[0].body.remote_id).toBe(String(order.order_id));
  expect(calls[0].body.charges.grand_total).toBe('100.00');

  const returnUrl = new URL(calls[0].body.return_url.replace('%CKKEY%', 'ck_browser_order'));
  expect(returnUrl.origin).toBe('http://wp');
  await page.goto(returnUrl.href);
  await expect(page).toHaveURL(/\/order-received\//);
  const completed = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(completed.ok()).toBe(true);
  const completions = (await completed.json()).filter((entry: { path: string }) => entry.path === '/ecomm/complete_checkout');
  expect(completions).toHaveLength(1);
  expect(completions[0].body.id).toBe('ck_browser_order');
});

test('concurrent Store API retries start only one Credit Key checkout', async ({ request }) => {
  const { headers, submit } = await prepareCheckout(request);
  const script = (response: object) => request.post('/wp-json/ck-test/v1/fake/script', {
    headers, data: { path: '/ecomm/begin_checkout', response },
  });
  expect((await script({ raw: '{}' })).ok()).toBe(true);
  expect((await submit()).status()).toBe(400);
  const firstJournal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  const first = (await firstJournal.json()).find((entry: { path: string }) => entry.path === '/ecomm/begin_checkout');
  expect(first.body.remote_id).toBeTruthy();
  expect((await request.post('/wp-json/ck-test/v1/fake/reset', { headers })).ok()).toBe(true);
  const holdPastOrderLockTimeoutMs = 12_000;
  expect((await script({ delay_ms: holdPastOrderLockTimeoutMs, body: { checkout_url: 'https://staging.creditkey.com/app/fake-checkout/1' } })).ok()).toBe(true);

  const retries = await Promise.all([submit(), submit()]);
  expect(retries.map(response => response.status()).sort()).toEqual([200, 409]);
  const journal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  const calls = (await journal.json()).filter((entry: { path: string }) => entry.path === '/ecomm/begin_checkout');
  expect(calls).toHaveLength(1);
  expect(calls[0].body.remote_id).toBe(first.body.remote_id);
});
