import { addSyntheticProduct, expect, test } from './support/browser';
import { checkoutCalls, expectReadableError, failCheckoutOnce, fillBilling, hosted, resetCheckout } from './support/shopper';

test('Checkout block exposes the Credit Key icon and continue label', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await expect(page.getByRole('img', { name: 'Credit Key', exact: true })).toBeVisible();
  const paymentMethod = page.getByRole('radio', { name: 'Credit Key' });
  if (!(await paymentMethod.isChecked())) await paymentMethod.check();
  await expect(page.getByRole('button', { name: 'Continue with Credit Key' })).toBeVisible();
});

test('Checkout block submits, returns after cancellation, retries and completes', async ({ page }) => {
  await resetCheckout(page);
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await fillBilling(page);
  const submit = page.getByRole('button', { name: 'Continue with Credit Key' });
  await submit.click();
  await expect(page).toHaveURL(hosted);
  const [first] = await checkoutCalls(page);
  expect(first.body.charges.grand_total).toBe('100.00');
  await page.getByRole('link', { name: 'Cancel checkout' }).click();
  await expect(page).toHaveURL(/\/checkout\/$/);
  await expect(page.getByRole('radio', { name: 'Credit Key' })).toBeVisible();
  await expect(submit).toBeEnabled();
  await expect(page.getByRole('textbox', { name: 'Email address' })).toHaveValue('shopper@example.invalid');
  await submit.click();
  await expect(page).toHaveURL(hosted);
  const calls = await checkoutCalls(page);
  expect(calls).toHaveLength(2);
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
