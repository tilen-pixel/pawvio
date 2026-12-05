import { defineConfig } from '@playwright/test';

// Local: builds nothing – run `npm run build` first; starts PHP's built-in server with tests/config.test.php.
// Remote: BASE_URL=https://pawvio.pixel-aura.si ADMIN_PASSWORD=… npx playwright test
const remote = !!process.env.BASE_URL;
export default defineConfig({
  testDir: 'tests',
  timeout: 90_000,
  retries: 0,
  reporter: [['list'], ['json', { outputFile: 'test-results/results.json' }]],
  use: {
    baseURL: process.env.BASE_URL || 'http://127.0.0.1:8080',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    locale: 'de-DE',
    // Use a preinstalled Chromium if the bundled one is missing (CI images, sandboxes)
    launchOptions: process.env.PW_CHROMIUM_PATH ? { executablePath: process.env.PW_CHROMIUM_PATH } : {},
  },
  webServer: remote ? undefined : {
    command: 'rm -f "${TMPDIR:-/tmp}/pawvio-e2e.sqlite"* && php -S 127.0.0.1:8080 -t build build/router.php',
    url: 'http://127.0.0.1:8080/de/',
    env: { PAWVIO_CONFIG: `${process.cwd()}/tests/config.test.php` },
    reuseExistingServer: false,
    stdout: 'ignore',
    stderr: 'pipe',
  },
});
