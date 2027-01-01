import { defineConfig, loadEnv, normalizePath } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import fs from 'node:fs';
import path from 'node:path';
import type { Plugin } from 'vite';
import { brotliCopies } from './resources/js/build/brotli-copies.ts';
import { reactDictionaryOnly } from './resources/js/build/react-dictionary.ts';

/** Emitted as a plain asset, not an entry: a module script runs deferred, after the head insert that calls `$`. */
function operatorJquery(): Plugin {
    const dir = path.resolve(__dirname, 'node_modules/jquery');

    return {
        name: 'openpne-operator-jquery',
        apply: 'build',
        generateBundle() {
            this.emitFile({
                type: 'asset',
                name: 'jquery.min.js',
                originalFileName: 'node_modules/jquery/dist/jquery.min.js',
                source: fs.readFileSync(path.join(dir, 'dist/jquery.min.js')),
            });
            this.emitFile({ type: 'asset', fileName: 'vendor/jquery/LICENSE.txt', source: fs.readFileSync(path.join(dir, 'LICENSE.txt')) });
        },
    };
}

/** Every entry but app.tsx is for pages without the Modern app: such a script must not load the app's shared files, which also take over the scroll position. */
function classicWithoutTheApp(): Plugin {
    return {
        name: 'openpne-classic-without-the-app',
        apply: 'build',
        generateBundle(_options, bundle) {
            for (const entry of Object.values(bundle)) {
                if (entry.type !== 'chunk' || !entry.isEntry || entry.name === 'app' || entry.name === 'admin') {
                    continue;
                }
                const loaded = new Set([entry.fileName]);
                for (const file of loaded) {
                    const chunk = bundle[file];
                    if (chunk?.type !== 'chunk') {
                        continue;
                    }
                    if (['icons', 'vendor', 'shared'].includes(chunk.name)) {
                        this.error(`${entry.name} loads the app's ${chunk.name} file: add the module they have in common to the "classic" group.`);
                    }
                    chunk.imports.forEach((name) => loaded.add(name));
                }
            }
        },
    };
}

function resolveHmrHost(appUrl: string | undefined): string {
    if (!appUrl) return 'localhost';
    try {
        return new URL(appUrl).hostname;
    } catch {
        return 'localhost';
    }
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');

    return {
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/js/admin.tsx', 'resources/js/altcha.ts', 'resources/js/passkeys-classic.ts', 'resources/js/shown-once-classic.ts', 'resources/js/password-help-asked-classic.ts', 'resources/js/reauth-submit-once-classic.ts', 'resources/js/image-shrink-classic.ts', 'resources/js/upload-file-classic.ts', 'resources/js/youtube-player-classic.ts', 'resources/js/reaction-effects-classic.ts', 'resources/js/retry-images-classic.ts'],
                refresh: true,
            }),
            react(),
            reactDictionaryOnly(__dirname),
            tailwindcss(),
            operatorJquery(),
            classicWithoutTheApp(),
            brotliCopies(),
        ],
        build: {
            license: true,
            rolldownOptions: {
                output: {
                    // Ungrouped, each set of pages sharing a module gets its own, mostly sub-kilobyte, file;
                    // these groups put widely shared code and every icon in three first-load files instead.
                    codeSplitting: {
                        minShareCount: 20,
                        groups: [
                            // What Classic's scripts have in common with the app, or they would load the three below.
                            // Taken from two users on: a widely shared module that needs one of them would pull it into `shared` otherwise.
                            { name: 'classic', test: /resources[\\/]js[\\/]lib[\\/](link-target|safe-url|youtube|file-drop|image-picks|image-shrink|retry-images|reactions[\\/]effects)\.ts$/, priority: 4, minShareCount: 2 },
                            { name: 'icons', test: /node_modules[\\/]lucide-react/, priority: 3, minShareCount: 1 },
                            { name: 'vendor', test: /node_modules/, priority: 2 },
                            { name: 'shared', test: /resources[\\/]js[\\/](components|layouts|lib)[\\/]/, priority: 1 },
                        ],
                    },
                },
            },
        },
        resolve: {
            alias: {
                '@': path.resolve(__dirname, 'resources/js'),
            },
        },
        server: {
            host: '0.0.0.0',
            port: 5173,
            strictPort: true,
            cors: true,
            hmr: { host: resolveHmrHost(env.APP_URL) },
            watch: {
                // vendor is three quarters of the files here, and nothing the browser shows is edited in either.
                ignored: ['vendor/**', 'storage/**'].map((dir) => normalizePath(path.resolve(__dirname, dir))),
            },
        },
    };
});
