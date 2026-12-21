import { expect, test } from '@playwright/test';
import type { APIRequestContext } from '@playwright/test';
import { hostedSession } from './support/shopper';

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

  const returnUrl = new URL(calls[0].body.return_url.replace('%CKKEY%', hostedSession(1)));
  expect(returnUrl.origin).toBe('http://wp');
  await page.goto(returnUrl.href);
  await expect(page).toHaveURL(/\/order-received\//);
  const completed = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(completed.ok()).toBe(true);
  const completions = (await completed.json()).filter((entry: { path: string }) => entry.path === '/ecomm/complete_checkout');
  expect(completions).toHaveLength(1);
  expect(completions[0].body.id).toBe(hostedSession(1));
});

async function preparePendingRetry(request: APIRequestContext) {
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
  return { headers, submit, script, remoteId: first.body.remote_id };
}

test('a short lock hold allows a serialized retry on the same pending order', async ({ request }) => {
  const { headers, submit, script, remoteId } = await preparePendingRetry(request);
  expect((await script({ delay_ms: 2_000, body: { id: hostedSession(1), checkout_url: 'https://staging.creditkey.com/app/fake-checkout/first' } })).ok()).toBe(true);
  const responses = await Promise.all([submit(), submit()]);
  expect(responses.map(response => response.status())).toEqual([200, 200]);
  const orders = await Promise.all(responses.map(response => response.json()));
  expect(orders.map(order => String(order.order_id))).toEqual([remoteId, remoteId]);
  expect(orders[0].payment_result.redirect_url).not.toBe(orders[1].payment_result.redirect_url);

  const journal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(journal.ok()).toBe(true);
  const calls = (await journal.json()).filter((entry: { path: string }) => entry.path === '/ecomm/begin_checkout');
  expect(calls.map((entry: { body: { remote_id: string } }) => entry.body.remote_id)).toEqual([remoteId, remoteId]);
});

test('a retry that exceeds the Store API lock wait does not start checkout', async ({ request }) => {
  const { headers, submit, script, remoteId } = await preparePendingRetry(request);
  const holdPastOrderLockTimeoutMs = 12_000;
  expect((await script({ delay_ms: holdPastOrderLockTimeoutMs, body: { id: hostedSession(1), checkout_url: 'https://staging.creditkey.com/app/fake-checkout/1' } })).ok()).toBe(true);

  const retries = await Promise.all([submit(), submit()]);
  expect(retries.map(response => response.status()).sort()).toEqual([200, 409]);
  const rejected = retries.find(response => response.status() === 409)!;
  expect((await rejected.json()).payment_result?.redirect_url).toBeFalsy();
  const journal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(journal.ok()).toBe(true);
  const calls = (await journal.json()).filter((entry: { path: string }) => entry.path === '/ecomm/begin_checkout');
  expect(calls).toHaveLength(1);
  expect(calls[0].body.remote_id).toBe(remoteId);
});

for (const winner of ['callback', 'retry'] as const) {
  test(`gateway overlap: ${winner} wins without a financial call from the contender`, async ({ request }) => {
    const { headers, submit } = await prepareCheckout(request);
    const first = await submit();
    expect(first.status(), await first.text()).toBe(200);
    const { order_id: orderId } = await first.json();
    const journal = async () => {
      const result = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
      expect(result.ok()).toBe(true);
      return await result.json() as { path: string; body: { id: string; return_url: string } }[];
    };
    const calls = async (path: string) => (await journal()).filter(entry => entry.path === `/ecomm/${path}`);
    const [initial] = await calls('begin_checkout');
    const original = initial.body.return_url.replace('%CKKEY%', hostedSession(1));
    const callback = (url: string) => request.get(url, { maxRedirects: 0 });
    const retry = () => request.post(`/wp-json/ck-test/v1/payment/${orderId}`, { headers });
    const path = winner === 'callback' ? 'complete_checkout' : 'begin_checkout';
    expect((await request.post('/wp-json/ck-test/v1/fake/script', {
      headers, data: { path: `/ecomm/${path}`, response: { delay_ms: 5_000, body: winner === 'callback'
        ? { success: true }
        : { id: hostedSession(2), checkout_url: 'https://staging.creditkey.com/app/fake-checkout/2' } } },
    })).ok()).toBe(true);

    let contender;
    let accepted;
    const running = winner === 'callback' ? callback(original) : retry();
    try {
      await expect.poll(async () => (await calls(path)).length).toBe(winner === 'callback' ? 1 : 2);
      contender = await (winner === 'callback' ? retry() : callback(original));
    } finally {
      accepted = await running;
    }

    if (winner === 'callback') {
      expect(contender.status()).toBe(400);
      expect((await contender.json()).message).toContain('already in progress');
      expect(accepted.headers().location).toContain('/order-received/');
      expect((await callback(original)).headers().location).toBe(accepted.headers().location);
      expect(await calls('begin_checkout')).toHaveLength(1);
      expect((await calls('complete_checkout')).map(call => call.body.id)).toEqual([hostedSession(1)]);
    } else {
      expect(contender.status()).toBe(503);
      expect(contender.headers()['retry-after']).toBeTruthy();
      expect(accepted.status()).toBe(200);
      expect(await calls('complete_checkout')).toHaveLength(0);
      expect((await callback(original)).headers().location).not.toContain('/order-received/');
      expect(await calls('complete_checkout')).toHaveLength(0);
      const [, replacement] = await calls('begin_checkout');
      const current = replacement.body.return_url.replace('%CKKEY%', hostedSession(2));
      expect((await callback(current)).headers().location).toContain('/order-received/');
      expect((await calls('complete_checkout')).map(call => call.body.id)).toEqual([hostedSession(2)]);
    }
    expect(await calls('cancel_checkout')).toHaveLength(0);
    expect(await calls('refund')).toHaveLength(0);
  });
}
