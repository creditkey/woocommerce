import type { Locator, Page } from '@playwright/test';
import { expect } from './browser';

export const hosted = /^https:\/\/staging\.creditkey\.com\/app\/fake-checkout\/\d+$/;
export const hostedSession = (attempt: number) => `ck_${122 + attempt}`;
export const blockBilling = {
  email: 'shopper@example.invalid', first_name: 'Synthetic', last_name: 'Shopper',
  address_1: '100 Main Street', address_2: '', city: 'San Francisco', state: 'CA',
  postcode: '94105', country: 'US', phone: '4155550100',
};
const fake = '/wp-json/ck-test/v1/fake';
const headers = { 'X-CK-Test-Token': process.env.CK_TEST_RUN_TOKEN! };
const fixtures = '/wp-json/ck-test/v1';

async function fixture<T>(page: Page, path: string, data?: object): Promise<T> {
  const url = `${fixtures}/${path}`;
  const res = data ? await page.request.post(url, { headers, data }) : await page.request.get(url, { headers });
  expect(res.ok(), `${path}: ${res.status()}`).toBe(true);
  return res.json();
}

export const environment = (page: Page) => fixture<{
  woocommerce: string; wordpress: string; order_storage: string; block_theme: boolean;
}>(page, 'environment');
export const setSelectionMode = (page: Page, mode: 'default' | 'none') => fixture(page, 'selection', { mode });
export const createShopper = (page: Page, savedCard = false) => fixture<{
  id: number; username: string; password: string;
}>(page, 'shopper', { saved_card: savedCard });
export const createAdminOrder = (page: Page, options: {
  customer_id: number; payment_method: '' | 'credit_key' | 'ck_test_card'; item_meta?: boolean; paid?: boolean;
}) => fixture<{ id: number; pay_url: string; edit_url: string }>(page, 'order', options);
export const readOrder = (page: Page, id: number) => fixture<{
  status: string; payment_method: string; total: string; items: { quantity: number; total: string; meta: object }[];
}>(page, `order/${id}`);
export const setGlobalStyles = (page: Page, mode: 'default' | 'custom') => fixture(page, 'global-styles', { mode });

export async function login(page: Page, username: string, password: string) {
  expect((await page.request.get('/wp-login.php')).ok()).toBe(true);
  const login = await page.request.post('/wp-login.php', {
    form: { log: username, pwd: password, testcookie: '1', redirect_to: 'http://wp/' },
    maxRedirects: 0,
  });
  expect(login.status()).toBe(302);
}

export async function financialCalls(page: Page) {
  const journal = await fixture<{ path: string }[]>(page, 'fake/journal');
  return journal.filter(({ path }) => path !== '/ecomm/is_displayed_in_checkout');
}

export async function resetFixtureModes(page: Page) {
  await setSelectionMode(page, 'default');
  if ((await environment(page)).block_theme) await setGlobalStyles(page, 'default');
}

export async function hasSelectionFilter(page: Page) {
  const [major, minor] = (await environment(page)).woocommerce.split('.').map(Number);
  return major > 11 || (major === 11 && minor >= 4);
}

export async function resetCheckout(page: Page) {
  expect((await page.request.post(`${fake}/reset`, { headers })).ok()).toBe(true);
  await page.route(hosted, async route => {
    const attempt = Number(new URL(route.request().url()).pathname.split('/').pop());
    const { body } = (await checkoutCalls(page))[attempt - 1];
    const link = (value: string) => {
      const url = new URL(value);
      expect(url.origin).toBe('http://wp');
      return url.href.replaceAll('&', '&amp;').replaceAll('"', '&quot;');
    };
    const returned = link(body.return_url.replace('%CKKEY%', hostedSession(attempt)));
    const cancel = link(body.cancel_url);
    await route.fulfill({ contentType: 'text/html', body: `<h1>Synthetic hosted checkout</h1>
      <a href="${cancel}">Cancel checkout</a><a href="${returned}">Return to store</a>` });
  });
}

export async function failCheckoutOnce(page: Page) {
  expect((await page.request.post(`${fake}/script`, {
    headers, data: { path: '/ecomm/begin_checkout', response: { raw: '{}' } },
  })).ok()).toBe(true);
}

export async function checkoutCalls(page: Page, operation = 'begin_checkout') {
  const response = await page.request.get(`${fake}/journal`, { headers });
  expect(response.ok()).toBe(true);
  return (await response.json()).filter(({ path }: { path: string }) => path === `/ecomm/${operation}`);
}

export async function fillBilling(page: Page, classic = false) {
  if (!classic) {
    const textbox = (name: string | RegExp) => page.getByRole('textbox', { name, exact: true });
    await textbox('Email address').fill(blockBilling.email);
    await textbox('First name').fill(blockBilling.first_name);
    await textbox('Last name').fill(blockBilling.last_name);
    await textbox('Address').fill(blockBilling.address_1);
    await textbox('City').fill(blockBilling.city);
    await page.getByRole('combobox', { name: 'State', exact: true }).selectOption(blockBilling.state);
    await textbox('ZIP Code').fill(blockBilling.postcode);
    const phone = textbox(/^Phone/);
    await phone.fill(blockBilling.phone);
    await phone.press('Tab');
    await expect.poll(async () => {
      const cart = await page.request.get('/wp-json/wc/store/v1/cart');
      return cart.ok() ? (await cart.json()).billing_address : undefined;
    }, { message: 'WooCommerce saved the browser-entered billing address to the cart session' }).toMatchObject(blockBilling);
    return;
  }
  const field = (name: string) => page.locator(`#billing_${name}`);
  await field('email').fill('shopper@example.invalid');
  await field('first_name').fill('Synthetic');
  await field('last_name').fill('Shopper');
  await field('address_1').fill('100 Main Street');
  await field('city').fill('San Francisco');
  await page.locator('#select2-billing_state-container').click();
  await page.getByRole('option', { name: 'California', exact: true }).click();
  await field('postcode').fill('94105');
  if (await field('phone').isVisible()) await field('phone').fill('4155550100');
}

export async function expectReadableError(notice: Locator, message: RegExp) {
  await expect(notice).toBeVisible();
  await expect(notice).toHaveText(message);
  await expect(notice).not.toHaveText(/<[^>]+>|pk_test_harness|sk_test_harness/);
  await expect(notice.locator('script, iframe')).toHaveCount(0);
}
