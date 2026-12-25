import { defineConfig, devices } from '@playwright/test'

const desktop = { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } }
// a touch screen on WebKit: what `pointer: coarse` and the narrow layout are written for
const mobile = devices['iPhone 15']

export default defineConfig({
  testDir: './tests',
  outputDir: './test-results',
  globalSetup: './support/global-setup.ts',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  // a browser short of memory crashes now and then (a small Docker machine): one more try before calling it a failure
  retries: process.env.CI ? 2 : 1,
  reporter: process.env.CI ? [['github'], ['html', { open: 'never' }]] : [['list'], ['html', { open: 'never' }]],
  timeout: 60_000,
  expect: {
    timeout: 10_000,
    toHaveScreenshot: {
      pathTemplate: '{testDir}/{testFileDir}/__screenshots__/{projectName}/{arg}{ext}',
      stylePath: './support/screenshot.css',
      maxDiffPixelRatio: 0.002,
    },
  },
  use: {
    baseURL: 'https://localhost',
    // the certificate is Caddy's own local authority
    ignoreHTTPSErrors: true,
    locale: 'en-US',
    timezoneId: 'UTC',
    // a registered worker would answer from its cache, and outlive the test that registered it
    serviceWorkers: 'block',
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'setup', testMatch: /.*\.setup\.ts/, use: desktop },
    // the screenshots read the fixtures as they were loaded: they run before any test that writes
    { name: 'visual-desktop', testDir: './tests/visual', dependencies: ['setup'], use: desktop },
    { name: 'visual-mobile', testDir: './tests/visual', dependencies: ['setup'], use: mobile },
    { name: 'desktop', testIgnore: [/visual\//, /\.mobile\.spec\.ts/], dependencies: ['visual-desktop', 'visual-mobile'], use: desktop },
    { name: 'mobile', testMatch: /.*\.mobile\.spec\.ts/, dependencies: ['visual-desktop', 'visual-mobile'], use: mobile },
  ],
})
