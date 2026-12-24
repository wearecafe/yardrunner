import { defineConfig, devices } from '@playwright/test';
import { appEnv } from './tests/Browser/support/app-env';

const port = 8123;
const chrome = process.env.PLAYWRIGHT_CHROME_PATH;

/**
 * The main flows, in a real browser, as the demo yard's people
 * (docs/claude/browser-tests.md). One worker: they share one demo yard.
 */
export default defineConfig({
    testDir: 'tests/Browser',
    testMatch: '**/*.spec.ts',
    globalSetup: './tests/Browser/support/reset-demo-yard.ts',
    outputDir: 'storage/browser-tests/results',
    workers: 1,
    fullyParallel: false,
    forbidOnly: Boolean(process.env.CI),
    timeout: 60_000,
    expect: { timeout: 10_000 },
    reporter: process.env.CI ? [['list'], ['github']] : 'list',
    use: {
        ...devices['Desktop Chrome'],
        baseURL: `http://127.0.0.1:${port}`,
        locale: 'en-CA',
        timezoneId: 'America/Toronto',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        ...(chrome
            ? { launchOptions: { executablePath: chrome } }
            : { channel: 'chrome' }),
    },
    webServer: {
        // PHP's own server, one process: extra workers outlive the run.
        command: `exec php -q -S 127.0.0.1:${port} ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
        cwd: 'public',
        url: `http://127.0.0.1:${port}/up`,
        reuseExistingServer: false,
        env: {
            ...appEnv,
            APP_URL: `http://127.0.0.1:${port}`,
        },
    },
});
