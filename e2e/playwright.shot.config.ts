import { defineConfig, devices } from '@playwright/test'

// `make e2e-shot`: one page as a browser renders it, written to e2e/shots (see tools/shot.spec.ts)
export default defineConfig({
  testDir: './tools',
  outputDir: './test-results/shot',
  reporter: [['line']],
  timeout: 120_000,
  use: {
    baseURL: 'https://localhost',
    ignoreHTTPSErrors: true,
    locale: 'en-US',
    timezoneId: 'UTC',
    serviceWorkers: 'block',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
    { name: 'mobile', use: devices['iPhone 15'] },
  ],
})
