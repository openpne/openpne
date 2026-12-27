import fs from 'node:fs/promises';
import path from 'node:path';
import { promisify } from 'node:util';
import { brotliCompress } from 'node:zlib';
import type { Plugin } from 'vite';

/**
 * Puts `name.js.br` beside each script and stylesheet of a build, at a level too slow for a web server to use on
 * each request. public/.htaccess answers with it, and so does nginx when told (docs/internals/runtime.md, "Static asset delivery").
 */
export function brotliCopies(): Plugin {
    return {
        name: 'openpne-brotli-copies',
        apply: 'build',
        // The files as they lie on the disk, after every other plugin.
        writeBundle: {
            order: 'post',
            sequential: true,
            async handler({ dir }, bundle) {
                await Promise.all(Object.keys(bundle).filter((name) => /^assets\/.*\.(?:js|css)$/.test(name)).map(async (name) => {
                    const file = path.join(dir ?? '', name);
                    await fs.writeFile(`${file}.br`, await promisify(brotliCompress)(await fs.readFile(file)));
                }));
            },
        },
    };
}
