import { execFileSync } from 'node:child_process';
import path from 'node:path';

const PORT = Number(process.env.OPENPNE_E2E_PORT || 8123);

export const SITE_URL = `http://127.0.0.1:${PORT}`;
export const SITE_HOST = `127.0.0.1:${PORT}`;
export const ROOT = path.resolve(import.meta.dirname, '../../..');
/** One for each port, so that two runs side by side keep apart. */
export const SITE_DIR = path.join(ROOT, 'tests/e2e/.site', String(PORT));
export const RESULTS_DIR = path.join(ROOT, 'tests/e2e/.results', String(PORT));

const PASSED_ON = ['PATH', 'HOME', 'TMPDIR', 'PHPRC', 'PHP_INI_SCAN_DIR', 'SystemRoot'];

/**
 * The whole environment of the site's PHP. Built from nothing, and with the framework's
 * caches of the checkout moved aside, so that a setting of the developer's own site cannot reach this one, nor a
 * test reach that site's database.
 */
export const SITE_ENV: NodeJS.ProcessEnv = {
    ...Object.fromEntries(PASSED_ON.map((name) => [name, process.env[name]])),
    OPENPNE_ENV_PATH: SITE_DIR,
    LARAVEL_STORAGE_PATH: path.join(SITE_DIR, 'storage'),
    APP_CONFIG_CACHE: path.join(SITE_DIR, 'cache/config.php'),
    APP_ROUTES_CACHE: path.join(SITE_DIR, 'cache/routes.php'),
    APP_EVENTS_CACHE: path.join(SITE_DIR, 'cache/events.php'),
    APP_SERVICES_CACHE: path.join(SITE_DIR, 'cache/services.php'),
    APP_PACKAGES_CACHE: path.join(SITE_DIR, 'cache/packages.php'),
    PHP_CLI_SERVER_WORKERS: '4',
};

export function php(...args: string[]): string {
    return execFileSync('php', args, { cwd: ROOT, env: SITE_ENV, encoding: 'utf8' });
}
