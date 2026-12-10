import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import path from 'node:path';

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
                input: ['resources/css/app.css', 'resources/js/app.tsx', 'resources/js/altcha.ts', 'resources/js/passkeys-classic.ts', 'resources/js/shown-once-classic.ts', 'resources/js/reauth-submit-once-classic.ts', 'resources/js/image-shrink-classic.ts'],
                refresh: true,
                fonts: [
                    bunny('Instrument Sans', {
                        weights: [400, 500, 600],
                    }),
                ],
            }),
            react(),
            tailwindcss(),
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
                ignored: ['**/storage/framework/views/**'],
            },
        },
    };
});
