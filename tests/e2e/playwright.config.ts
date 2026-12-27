import { defineConfig, devices } from '@playwright/test';
import { RESULTS_DIR, ROOT, SITE_URL } from './site/env';

/** The screens in a real browser, against a throwaway site (docs/developing.md, "Browser tests"). */
export default defineConfig({
    testDir: '.',
    outputDir: RESULTS_DIR,
    timeout: 60_000,
    // A runner of CI is now and then several times slower than it usually is, above all as the site has just started.
    expect: { timeout: 15_000 },
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    // A test that needs a second try is a fault to look into, in it or in the site.
    retries: 0,
    workers: 2,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        baseURL: SITE_URL,
        // Playwright's own download unless this names a Chromium that is already on the machine.
        launchOptions: { executablePath: process.env.OPENPNE_E2E_CHROMIUM || undefined },
        locale: 'en-US',
        actionTimeout: 10_000,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
    webServer: {
        command: 'node tests/e2e/site/serve.ts',
        cwd: ROOT,
        url: `${SITE_URL}/login`,
        env: { OPENPNE_E2E_RUNNER: String(process.pid) },
        reuseExistingServer: false,
        timeout: 120_000,
        stdout: 'ignore',
        stderr: 'pipe',
        gracefulShutdown: { signal: 'SIGTERM', timeout: 5_000 },
    },
});
