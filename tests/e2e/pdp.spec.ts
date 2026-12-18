import { expect, test } from './support/browser';

test('product messaging renders without activating the cart modal', async ({ page }) => {
  await page.goto('/product/synthetic-checkout-product/');
  await expect(page.locator('#pdp')).toBeVisible();
  await expect(page.locator('#ck-cart-link')).toHaveCount(0);
  const quantity = page.locator('form.cart input.qty');
  await quantity.fill('2');
  await quantity.blur();
  await expect(quantity).toHaveValue('2');
  await expect(page.locator('#pdp')).toBeVisible();
});
