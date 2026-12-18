import { addSyntheticProduct, expect, test } from './support/browser';
import { checkoutCalls, expectReadableError, failCheckoutOnce, fillBilling, hosted, resetCheckout } from './support/shopper';

test('classic checkout shows the Credit Key option and continue button', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/classic-checkout/');
  const payment = page.locator('li.payment_method_credit_key');
  await expect(payment.getByRole('img', { name: 'Pay with Credit Key' })).toBeVisible();
  await expect(payment.locator('input[type=radio]')).toBeChecked();
  await expect(payment.locator('.payment_box')).toBeVisible();
  await expect(page.locator('#place_order')).toHaveText('Continue with Credit Key');
});

test('classic checkout shows a payment failure and can submit again', async ({ page }) => {
  await resetCheckout(page);
  await failCheckoutOnce(page);
  await addSyntheticProduct(page);
  await page.goto('/classic-checkout/');
  await fillBilling(page, true);
  const submit = page.locator('#place_order');
  await submit.click();
  await expectReadableError(page.getByRole('form', { name: 'Checkout' }).getByRole('alert'), /Credit Key could not start checkout\. Please try again\./);
  await expect(submit).toBeEnabled();
  expect(await checkoutCalls(page)).toHaveLength(1);
  await submit.click();
  await expect(page).toHaveURL(hosted);
  const calls = await checkoutCalls(page);
  expect(calls).toHaveLength(2);
  expect(calls[1].body.charges.grand_total).toBe('100.00');
  await page.getByRole('link', { name: 'Return to store' }).click();
  await expect(page).toHaveURL(/\/order-received\//);
  expect(await checkoutCalls(page, 'complete_checkout')).toHaveLength(1);
});
