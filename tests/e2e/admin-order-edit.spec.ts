import { expect, test } from './support/browser';
import { checkoutCalls, createAdminOrder, createShopper, login, readOrder, resetCheckout, resetFixtureModes } from './support/shopper';

test.afterEach(async ({ page }) => resetFixtureModes(page));

test('storage control: admin edits a Credit Key order that carries non-text item metadata', async ({ page }) => {
  const buyer = await createShopper(page);
  const order = await createAdminOrder(page, { customer_id: buyer.id, payment_method: 'credit_key', item_meta: true, paid: true });
  await resetCheckout(page);
  await login(page, 'ck_harness', 'ck_harness_admin');
  await page.addLocatorHandler(page.getByRole('button', { name: "Don't show again" }), async button => button.click());
  await page.goto(order.edit_url);
  const box = page.locator('#woocommerce-order-items');
  await expect(box).toBeVisible();
  await expect(box.getByText('Gift wrap, Engraving', { exact: true }).first()).toBeVisible();
  await expect(page.getByText(/critical error/i)).toHaveCount(0);
  await box.getByRole('link', { name: 'Edit item' }).press('Enter');
  await box.locator('input[name^="order_item_qty"]').fill('3');
  const saving = page.waitForResponse(response => response.url().includes('/wp-admin/admin-ajax.php')
    && response.request().postData()?.includes('woocommerce_save_order_items') === true);
  await box.locator('.save-action').click();
  expect((await saving).ok()).toBe(true);
  await page.locator('#publish, button.save_order').click();
  await expect.poll(async () => (await readOrder(page, order.id)).items[0].quantity).toBe(3);
  await page.reload();
  await expect(box.locator('input[name^="order_item_qty"]')).toHaveValue('3');
  const saved = await readOrder(page, order.id);
  expect(saved.items[0].meta).toMatchObject({
    tp_options: ['Gift wrap', 'Engraving'], tp_config: { color: 'blue', size: 2 }, tp_note: '100% cotton', tp_blob: { raw: true },
  });
  const updates = await checkoutCalls(page, 'update_order');
  expect(updates.at(-1)?.body.cart_items[0].quantity).toBe(3);
  expect(updates.at(-1)?.body.charges.grand_total).toBe(saved.total);
});
