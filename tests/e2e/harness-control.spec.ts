import { expect, test } from '@playwright/test';

test('test harness controls require the per-run token', async ({ request }) => {
  const response = await request.get('/wp-json/ck-test/v1/fake/journal');

  expect(response.status()).toBe(401);
  expect((await response.json()).code).toBe('rest_forbidden');
});

test('authenticated controls reset and read the isolated journal', async ({ request }) => {
  const token = process.env.CK_TEST_RUN_TOKEN;
  expect(Boolean(token)).toBe(true);
  const headers = { 'X-CK-Test-Token': token! };
  const reset = await request.post('/wp-json/ck-test/v1/fake/reset', { headers });
  expect(reset.ok()).toBe(true);
  const journal = await request.get('/wp-json/ck-test/v1/fake/journal', { headers });
  expect(journal.ok()).toBe(true);
  expect(await journal.json()).toEqual([]);
});
