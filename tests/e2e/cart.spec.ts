import { addSyntheticProduct, expect, test } from './support/browser';
import type { Page } from '@playwright/test';

function displayedCartTotal(page: Page) {
  return page.locator('.wc-block-components-totals-footer-item .wc-block-components-totals-item__value');
}

async function bannerTotal(page: Page) {
  const src = await page.locator('#ck-cart-block-banner iframe').getAttribute('src');
  return Number(new URL(src ?? '', 'http://wp').searchParams.get('charges')?.split(',')[4]);
}

async function expectBannerToMatchTotal(page: Page) {
  const cartTotal = displayedCartTotal(page);
  await expect(cartTotal).toBeVisible();
  await expect.poll(async () => {
    const displayed = Number((await cartTotal.innerText()).replace(/[^\d.]/g, ''));
    return displayed > 0 && await bannerTotal(page) === displayed;
  }).toBe(true);
}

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
    await expect(displayedCartTotal(page)).toHaveText('$200.00');
    await expectBannerToMatchTotal(page);
    await expect(banner).toHaveCount(1);
    await expect(adjacent).toHaveCount(1);
  });

  test(`Cart block matches the displayed amount through failed update and rollback at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await addSyntheticProduct(page);
    await page.goto('/cart/');
    await expect(displayedCartTotal(page)).toHaveText('$100.00');
    await expectBannerToMatchTotal(page);
    const acceptedTotal = await bannerTotal(page);

    const updateRoute = /\/wc\/store\/v1\/(cart\/update-item|batch)/;
    let releaseUpdate!: () => void;
    const holdUpdate = new Promise<void>(resolve => { releaseUpdate = resolve; });
    await page.route(updateRoute, async route => {
      await holdUpdate;
      await route.fulfill({
        status: 503, json: { code: 'ck_test_cart_unavailable', message: 'Cart could not be refreshed.', data: { status: 503 } },
      });
    });
    try {
      const updating = page.waitForRequest(request => request.method() === 'POST' && updateRoute.test(request.url()));
      await page.getByRole('button', { name: /increase quantity/i }).click();
      await updating;
      await expect(page.locator('.wc-block-components-totals-footer-item .wc-block-components-skeleton__element')).toBeVisible();
      await expect.poll(() => bannerTotal(page)).toBe(acceptedTotal);
    } finally {
      releaseUpdate();
    }
    await expect(page.locator('.wc-block-components-notice-banner').getByText('Cart could not be refreshed.')).toBeVisible();
    await page.unroute(updateRoute);
    await expect(page.locator('.wc-block-components-quantity-selector__input')).toHaveValue('1');
    await expect(displayedCartTotal(page)).toHaveText('$100.00');
    await expectBannerToMatchTotal(page);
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
