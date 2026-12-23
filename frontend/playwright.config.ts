import path from 'node:path'
import { defineConfig, devices } from '@playwright/test'
import { API_PORT, BACKEND_DIR, WEB_PORT, WEB_URL, API_URL, backendEnv } from './e2e/env.ts'

/**
 * E2E on its own servers, never the live ones:
 *  - backend  http://127.0.0.1:8002 (php -S) on the disposable database (E2E_DB_DATABASE, default stockwise_test)
 *  - frontend http://127.0.0.1:5174 (vite dev) whose /api goes to that backend
 * e2e/global-setup.ts wipes and reseeds the database (E2eSeeder) before the tests.
 *
 *   npm run e2e            all tests, headless
 *   npm run e2e:ui         Playwright UI mode
 *   npm run e2e:report     the last HTML report
 *   E2E_SKIP_RESET=1 npm run e2e   keep the data of the last run
 */
export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1, // one backend, one database: specs run one after another
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never' }]],
  globalSetup: './e2e/global-setup.ts',
  use: {
    baseURL: WEB_URL,
    locale: 'id-ID',
    timezoneId: 'Asia/Jakarta',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } }],
  webServer: process.env.E2E_NO_SERVER
    ? undefined
    : [
        {
          // php -S directly, not artisan serve: artisan serve hands its child the .env values (the live database)
          // (server.php serves the files of its working folder, so it runs from public/).
          // php -S answers one request at a time; OPcache brings a request from ~0.9 s to ~0.15 s,
          // and still sees every edit to the PHP files (revalidate_freq=0).
          command: `php -d zend_extension=opcache -d opcache.enable_cli=1 -d opcache.revalidate_freq=0 -S 127.0.0.1:${API_PORT} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
          cwd: path.join(BACKEND_DIR, 'public'),
          env: backendEnv(),
          url: `${API_URL}/api/ping`,
          reuseExistingServer: !process.env.CI,
          timeout: 60_000,
          // php -S prints a line per request: the app's errors go to backend/storage/logs/e2e.log
          stdout: 'ignore',
          stderr: 'ignore',
        },
        {
          command: `npx vite --host 127.0.0.1 --port ${WEB_PORT} --strictPort`,
          env: { STOCKWISE_API_PROXY: API_URL },
          url: WEB_URL,
          reuseExistingServer: !process.env.CI,
          timeout: 60_000,
        },
      ],
})
