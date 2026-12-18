import { addSyntheticProduct, expect, test } from './support/browser';

test('classic checkout shows the Credit Key option and continue button', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/classic-checkout/');
  const payment = page.locator('li.payment_method_credit_key');
  await expect(payment.getByRole('img', { name: 'Pay with Credit Key' })).toBeVisible();
  await expect(payment.locator('input[type=radio]')).toBeChecked();
  await expect(payment.locator('.payment_box')).toBeVisible();
  await expect(page.locator('#place_order')).toHaveText('Continue with Credit Key');
});
