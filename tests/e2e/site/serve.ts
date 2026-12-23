import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { php, ROOT, SITE_DIR, SITE_ENV, SITE_HOST, SITE_URL } from './env.ts';

/** Installs a new site under SITE_DIR and serves it until it is stopped. */

/** Folders count too: a file that was deleted or renamed leaves its mark only there. */
function newestIn(source: string): number {
    const at = path.join(ROOT, source);
    const inside = fs.statSync(at).isDirectory() ? fs.readdirSync(at, { recursive: true, encoding: 'utf8' }) : [];
    return Math.max(
        ...['', ...inside].filter((name) => !name.includes('.test.')).map((name) => fs.statSync(path.join(at, name)).mtimeMs),
    );
}

const manifest = path.join(ROOT, 'public/build/manifest.json');
// The views are read by Tailwind, the dictionaries are bundled.
const sources = ['resources/js', 'resources/css', 'resources/views', 'lang', 'vite.config.ts', 'package-lock.json'];
const built = fs.existsSync(manifest) ? fs.statSync(manifest).mtimeMs : 0;
const newer = sources.filter((source) => newestIn(source) > built);
if (newer.length > 0) {
    throw new Error(`public/build is missing or older than ${newer.join(', ')}: run \`npm run build\` first.`);
}
if (['filament', 'blade-icons.php'].some((cache) => fs.existsSync(path.join(ROOT, 'bootstrap/cache', cache)))) {
    throw new Error('bootstrap/cache holds a list of admin screens or icons that may be out of date: run `php artisan optimize:clear` first.');
}
if (fs.existsSync(path.join(ROOT, 'public/hot'))) {
    throw new Error('public/hot points the pages at the Vite dev server: stop it first, so that the built files are what is tested.');
}

fs.rmSync(SITE_DIR, { recursive: true, force: true });
for (const dir of ['cache', 'storage/app', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs']) {
    fs.mkdirSync(path.join(SITE_DIR, dir), { recursive: true });
}
fs.writeFileSync(path.join(SITE_DIR, 'database.sqlite'), '');
fs.writeFileSync(
    path.join(SITE_DIR, '.env'),
    Object.entries({
        APP_NAME: 'OpenPNE',
        APP_ENV: 'local',
        APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
        APP_DEBUG: 'true',
        APP_URL: SITE_URL,
        APP_TIMEZONE: 'Asia/Tokyo',
        APP_LOCALE: 'ja',
        APP_FALLBACK_LOCALE: 'ja',
        BCRYPT_ROUNDS: '4',
        DB_CONNECTION: 'sqlite',
        DB_DATABASE: path.join(SITE_DIR, 'database.sqlite'),
        DB_JOURNAL_MODE: 'WAL',
        SESSION_DRIVER: 'database',
        CACHE_STORE: 'database',
        // Notifications are there when the request ends, with no worker to wait for.
        QUEUE_CONNECTION: 'sync',
        MAIL_MAILER: 'log',
        LOG_CHANNEL: 'stack',
        LOG_STACK: 'single',
        // Every browser of the run comes from one address.
        OPENPNE_THROTTLE_POSTING_IP: '0',
        OPENPNE_THROTTLE_SEARCH_IP: '0',
    })
        .map(([name, value]) => `${name}="${value}"\n`)
        .join(''),
);

php('artisan', 'openpne:install');
php('artisan', 'openpne:surface-mode', 'modern_default');

const router = path.join(ROOT, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
// A process group of its own, so that the workers PHP starts end with it.
const server = spawn('php', ['-S', SITE_HOST, router], { cwd: path.join(ROOT, 'public'), env: SITE_ENV, stdio: 'ignore', detached: true });
server.on('exit', (code) => process.exit(code ?? 1));

function stop(): void {
    if (server.pid !== undefined) process.kill(-server.pid);
}
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP'] as const) {
    process.on(signal, stop);
}
// A runner that was killed, or whose terminal was closed, asks for nothing.
const runner = Number(process.env.OPENPNE_E2E_RUNNER);
if (runner > 0) {
    setInterval(() => {
        try {
            process.kill(runner, 0);
        } catch {
            stop();
        }
    }, 1_000);
}
