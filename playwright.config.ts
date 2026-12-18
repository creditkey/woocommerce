import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests/e2e',
  outputDir: process.env.CK_PLAYWRIGHT_OUTPUT ?? '/results/playwright-artifacts',
  fullyParallel: false,
  workers: 1,
  reporter: [['line'], ['junit', { outputFile: process.env.CK_PLAYWRIGHT_JUNIT ?? '/results/playwright.xml' }]],
  use: {
    baseURL: process.env.CK_BROWSER_BASE_URL ?? 'http://wp',
    trace: 'retain-on-failure',
  },
});
