import { expect, test } from './support/browser';

test('admin can toggle key rows and save gateway settings', async ({ page }) => {
  expect((await page.request.get('/wp-login.php')).ok()).toBe(true);
  const login = await page.request.post('/wp-login.php', {
    form: { log: 'ck_harness', pwd: 'ck_harness_admin', testcookie: '1', redirect_to: 'http://wp/wp-admin/' },
    maxRedirects: 0,
  });
  expect(login.status()).toBe(302);
  await page.goto('/wp-admin/admin.php?page=wc-settings&tab=checkout&section=credit_key');
  const staging = page.locator('#woocommerce_credit_key_is_test');
  const stagingPublicKey = page.locator('#woocommerce_credit_key_test_public_key');
  const productionPublicKey = page.locator('#woocommerce_credit_key_public_key');
  await expect(stagingPublicKey).toBeVisible();
  await expect(productionPublicKey).toBeHidden();
  await staging.uncheck();
  await expect(stagingPublicKey).toBeHidden();
  await expect(productionPublicKey).toBeVisible();
  await staging.check();

  const minimum = page.locator('#woocommerce_credit_key_min_checkout');
  const original = await minimum.inputValue();
  const save = page.getByRole('button', { name: 'Save changes' });
  await minimum.fill('25');
  await save.click();
  await expect(minimum).toHaveValue('25');
  await page.reload();
  await expect(minimum).toHaveValue('25');
  await minimum.fill(original);
  await save.click();
  await expect(minimum).toHaveValue(original);
});
