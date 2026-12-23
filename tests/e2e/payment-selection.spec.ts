import { addSyntheticProduct, expect, test } from './support/browser';
import {
  checkoutCalls, createShopper, fillBilling, financialCalls, hasSelectionFilter, hosted,
  login, resetCheckout, resetFixtureModes, setSelectionMode,
} from './support/shopper';

test.afterEach(async ({ page }) => resetFixtureModes(page));

for (const surface of ['classic', 'block'] as const) {
  const classic = surface === 'classic';
  const url = classic ? '/classic-checkout/' : '/checkout/';

  test(`selection: ${surface} starts with no method and asks for one`, async ({ page }) => {
    test.skip(!await hasSelectionFilter(page), 'Requires the WooCommerce 11.4.0 selection filter.');
    await resetCheckout(page);
    await setSelectionMode(page, 'none');
    await addSyntheticProduct(page);
    await page.goto(url);
    await fillBilling(page, classic);
    await expect(page.locator('input[type=radio][name*=payment]:checked')).toHaveCount(0);
    const submit = classic ? page.locator('#place_order') : page.locator('.wc-block-components-checkout-place-order-button');
    await expect(submit).not.toHaveText('Continue with Credit Key');
    await submit.click();
    await expect(page.getByText(/please select a payment method/i).first()).toBeVisible();
    expect(await financialCalls(page)).toEqual([]);
  });

  test(`selection: choosing Credit Key from no selection completes once (${surface})`, async ({ page }) => {
    test.skip(!await hasSelectionFilter(page), 'Requires the WooCommerce 11.4.0 selection filter.');
    await resetCheckout(page);
    await setSelectionMode(page, 'none');
    await addSyntheticProduct(page);
    await page.goto(url);
    await fillBilling(page, classic);
    const creditKey = classic ? page.locator('#payment_method_credit_key') : page.getByRole('radio', { name: 'Credit Key' });
    await creditKey.check();
    await page.getByRole('button', { name: 'Continue with Credit Key' }).click();
    await expect(page).toHaveURL(hosted);
    await page.getByRole('link', { name: 'Return to store' }).click();
    await expect(page).toHaveURL(/order-received/);
    const starts = await checkoutCalls(page);
    expect(starts).toHaveLength(1);
    expect(starts[0].body.charges.grand_total).toBe('100.00');
    expect(await checkoutCalls(page, 'complete_checkout')).toHaveLength(1);
  });

  test(`selection: returning buyer pays on the saved card (${surface})`, async ({ page }) => {
    await resetCheckout(page);
    const buyer = await createShopper(page, true);
    await login(page, buyer.username, buyer.password);
    await addSyntheticProduct(page);
    await page.goto(url);
    await fillBilling(page, classic);
    if (classic) {
      const card = page.locator('#payment_method_ck_test_card');
      if (!await hasSelectionFilter(page)) await card.check();
      await expect(card).toBeChecked();
    } else {
      await expect(page.getByText('Use another payment method.')).toBeVisible();
      await expect(page.getByRole('radio', { name: 'Credit Key' })).not.toBeChecked();
    }
    const submit = classic ? page.locator('#place_order') : page.locator('.wc-block-components-checkout-place-order-button');
    const checkout = classic ? null : page.waitForRequest(request => request.method() === 'POST'
      && new URL(request.url()).pathname.endsWith('/wc/store/v1/checkout'));
    await submit.click();
    if (checkout) {
      expect((await checkout).postDataJSON()).toMatchObject({
        payment_method: 'ck_test_card',
        payment_data: expect.arrayContaining([{ key: 'wc-ck_test_card-payment-token', value: expect.stringMatching(/^[1-9]\d*$/) }]),
      });
    }
    await expect(page).toHaveURL(/order-received/);
    expect(await financialCalls(page)).toEqual([]);
  });
}

test('selection: returning buyer can switch from the saved card to Credit Key', async ({ page }) => {
  await resetCheckout(page);
  const buyer = await createShopper(page, true);
  await login(page, buyer.username, buyer.password);
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await fillBilling(page);
  const creditKey = page.getByRole('radio', { name: 'Credit Key' });
  await expect(creditKey).not.toBeChecked();
  await creditKey.check();
  await page.getByRole('button', { name: 'Continue with Credit Key' }).click();
  await expect(page).toHaveURL(hosted);
  expect(await checkoutCalls(page)).toHaveLength(1);
});

test('storage control: Blocks does not select Credit Key after the cart drops below minimum', async ({ page }) => {
  await resetCheckout(page);
  const cart = await addSyntheticProduct(page, 'synthetic-threshold-product');
  await page.goto('/cart/');
  await page.getByRole('button', { name: /increase quantity/i }).click();
  await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('2');
  await expect(page.locator('#ck-cart-block-banner iframe')).toHaveCount(1);

  const store = '/wp-json/wc/store/v1';
  const currentCart = await page.request.get(`${store}/cart`);
  expect(currentCart.ok()).toBe(true);
  const selected = await page.request.put(`${store}/checkout`, {
    headers: { Nonce: currentCart.headers().nonce }, data: { payment_method: 'credit_key' },
  });
  expect(selected.ok()).toBe(true);
  expect(await selected.json()).toMatchObject({ payment_method: 'credit_key' });
  await page.goto('/checkout/');
  await expect(page.getByRole('radio', { name: 'Credit Key' })).toBeChecked();

  const updated = await page.request.post(`${store}/cart/update-item`, {
    headers: { Nonce: selected.headers().nonce }, data: { key: cart.items[0].key, quantity: 1 },
  });
  expect(updated.ok()).toBe(true);
  expect(await updated.json()).toMatchObject({ items: [{ key: cart.items[0].key, quantity: 1 }] });
  await page.reload();
  await expect(page.locator('input[type=radio][name*=payment]:checked')).toHaveValue('ck_test_card');
  await expect(page.locator('.wc-block-components-checkout-place-order-button')).not.toHaveText('Continue with Credit Key');
  expect(await financialCalls(page)).toEqual([]);
});

test('selection: classic checkout withdraws Credit Key when the cart drops below minimum', async ({ page }) => {
  await resetCheckout(page);
  await addSyntheticProduct(page, 'synthetic-threshold-product');
  await page.goto('/cart/');
  await page.getByRole('button', { name: /increase quantity/i }).click();
  await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('2');
  await expect(page.locator('#ck-cart-block-banner iframe')).toHaveCount(1);
  await page.goto('/classic-checkout/');
  await expect(page.locator('#payment_method_credit_key')).toBeAttached();
  await page.goto('/cart/');
  await page.getByRole('button', { name: /reduce quantity|decrease quantity/i }).click();
  await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('1');
  await expect(page.locator('#ck-cart-block-banner iframe')).toHaveCount(0);
  await page.goto('/classic-checkout/');
  await expect(page.locator('#payment_method_credit_key')).toHaveCount(0);
  expect(await financialCalls(page)).toEqual([]);
});
