import { addSyntheticProduct, expect, test } from './support/browser';

test('Checkout block exposes the Credit Key icon and continue label', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/checkout/');
  await expect(page.getByRole('img', { name: 'Credit Key', exact: true })).toBeVisible();
  const paymentMethod = page.getByRole('radio', { name: 'Credit Key' });
  if (!(await paymentMethod.isChecked())) await paymentMethod.check();
  await expect(page.getByRole('button', { name: 'Continue with Credit Key' })).toBeVisible();
});
