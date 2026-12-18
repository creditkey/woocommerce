import { test as base, expect } from '@playwright/test';
import type { Page } from '@playwright/test';

const pluginAsset = /\/wp-content\/plugins\/credit-key-payment-gateway\//;

export const test = base.extend({
  page: async ({ page }, use, testInfo) => {
    const diagnostics: string[] = [];
    const faults: string[] = [];
    await page.context().route('**/*', route =>
      new URL(route.request().url()).origin === 'http://wp' ? route.continue() : route.abort());
    page.on('pageerror', error => {
      const detail = error.stack ?? error.message;
      if (pluginAsset.test(detail)) faults.push(detail);
    });
    page.on('console', message => {
      if (!message.text().includes('JQMIGRATE')) return;
      const detail = `${message.location().url}: ${message.text()}`;
      diagnostics.push(detail);
      if (message.type() === 'warning' && pluginAsset.test(detail)) faults.push(detail);
    });
    await use(page);
    await testInfo.attach('jQuery Migrate diagnostics', { body: diagnostics.join('\n'), contentType: 'text/plain' });
    expect(faults).toEqual([]);
  },
});

export { expect };

export async function addSyntheticProduct(page: Page, slug = 'synthetic-checkout-product') {
  const products = await page.request.get('/wp-json/wc/store/v1/products', { params: { slug } });
  expect(products.ok()).toBe(true);
  const [{ id }] = await products.json();
  const cart = await page.request.get('/wp-json/wc/store/v1/cart');
  expect(cart.ok()).toBe(true);
  const add = await page.request.post('/wp-json/wc/store/v1/cart/add-item', {
    headers: { Nonce: cart.headers().nonce }, data: { id, quantity: 1 },
  });
  expect(add.status()).toBe(201);
  return add.json();
}
