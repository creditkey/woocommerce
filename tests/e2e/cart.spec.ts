import { addSyntheticProduct, expect, test } from './support/browser';

for (const viewport of [{ width: 1280, height: 800 }, { width: 390, height: 844 }]) {
  test(`Cart block places one financing banner at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await addSyntheticProduct(page);
    await page.goto('/cart/');
    const banner = page.locator('#ck-cart-block-banner');
    const adjacent = page.locator('#ck-cart-block-banner + .wc-block-cart__submit');
    await expect(banner).toHaveCount(1);
    await expect(adjacent).toHaveCount(1);
    await page.getByRole('button', { name: /increase quantity/i }).click();
    await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('2');
    await expect(banner).toHaveCount(1);
    await expect(adjacent).toHaveCount(1);
  });
}
