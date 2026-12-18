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

test('classic cart renders its financing banner', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/classic-cart/');
  await expect(page.locator('#cartbanner iframe')).toHaveCount(1);
});

test('Cart block starts empty below the financing minimum and renders above it', async ({ page }) => {
  await addSyntheticProduct(page, 'synthetic-threshold-product');
  await page.goto('/cart/');
  const banner = page.locator('#ck-cart-block-banner');
  await expect(banner).toBeAttached();
  await expect(banner).toBeEmpty();
  await page.getByRole('button', { name: /increase quantity/i }).click();
  await expect(banner.locator('iframe')).toHaveCount(1);
  await expect(banner.locator('iframe')).toHaveAttribute('src', /charges=80,0,0,0,80/);
});

test('Cart block never displays a speculative financing amount after a failed update', async ({ page }) => {
  await addSyntheticProduct(page);
  await page.goto('/cart/');
  const iframe = page.locator('#ck-cart-block-banner iframe');
  await expect(iframe).toHaveAttribute('src', /charges=100,0,0,0,100/);
  const failed = page.waitForResponse(response => response.status() === 503 && response.request().method() === 'POST');
  await page.route(/\/wc\/store\/v1\/(cart\/update-item|batch)/, route => route.fulfill({
    status: 503, json: { code: 'ck_test_cart_unavailable', message: 'Cart could not be refreshed.', data: { status: 503 } },
  }));
  await page.getByRole('button', { name: /increase quantity/i }).click();
  await failed;
  await expect(page.locator('.wc-block-components-notice-banner').getByText('Cart could not be refreshed.')).toBeVisible();
  await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('1');
  await expect(iframe).toHaveAttribute('src', /charges=100,0,0,0,100/);
});
