import { addSyntheticProduct, expect, test } from './support/browser';
import { hasSelectionFilter, resetFixtureModes, setGlobalStyles } from './support/shopper';

test.afterEach(async ({ page }) => resetFixtureModes(page));

for (const mode of ['default', 'custom'] as const) {
  for (const width of [1280, 390]) {
    test(`button styles (${mode}): Cart block keeps one financing banner beside checkout at ${width}px`, async ({ page }) => {
      await setGlobalStyles(page, mode);
      await page.setViewportSize({ width, height: 844 });
      await addSyntheticProduct(page);
      await page.goto('/cart/');
      const banner = page.locator('#ck-cart-block-banner');
      await expect(banner).toHaveCount(1);
      await expect(banner.locator('iframe')).toHaveCount(1);
      const submit = page.locator('#ck-cart-block-banner + .wc-block-cart__submit').getByRole('link', { name: /proceed to checkout/i });
      await expect(submit).toBeVisible();
      const bannerBox = await banner.boundingBox();
      const submitBox = await submit.boundingBox();
      expect(bannerBox!.y + bannerBox!.height).toBeLessThanOrEqual(submitBox!.y);
      if (mode === 'custom' && await hasSelectionFilter(page)) await expect(submit).toHaveCSS('background-color', 'rgb(122, 0, 223)');
    });
  }

  test(`button styles (${mode}): Checkout block shows the Credit Key icon and continue label`, async ({ page }) => {
    await setGlobalStyles(page, mode);
    await page.setViewportSize({ width: 390, height: 844 });
    await addSyntheticProduct(page);
    await page.goto('/checkout/');
    const icon = page.locator('.ck-block-icon');
    await expect(icon).toBeVisible();
    await expect.poll(() => icon.evaluate(image => (image as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);
    const button = page.locator('.wc-block-components-checkout-place-order-button');
    await expect(button).toHaveText('Continue with Credit Key');
    await expect(button).toBeVisible();
    expect(await button.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
    if (mode === 'custom' && await hasSelectionFilter(page)) await expect(button).toHaveCSS('background-color', 'rgb(122, 0, 223)');
  });

  test(`button styles (${mode}): classic checkout and classic cart keep the label and banner`, async ({ page }) => {
    await setGlobalStyles(page, mode);
    await addSyntheticProduct(page);
    await page.goto('/classic-cart/');
    await expect(page.locator('#cartbanner iframe')).toHaveCount(1);
    await page.goto('/classic-checkout/');
    await expect(page.locator('#place_order')).toHaveText('Continue with Credit Key');
  });
}
