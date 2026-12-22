import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { resolveConfig } from 'vite';

/**
 * The PHP suite runs without Vite (TestCase::setUp()), so a view naming a script the build does not
 * make passes there and answers 500 on a real site, and a script no view names is only missing.
 */
const root = fileURLToPath(new URL('../../', import.meta.url));

const config = await resolveConfig({ root, configFile: path.join(root, 'vite.config.ts'), logLevel: 'silent' }, 'build');
const entries = [config.build.rolldownOptions.input].flat();

/** Path of each view => the scripts and styles its @vite directives name. */
const named = new Map();
for (const file of readdirSync(path.join(root, 'resources/views'), { recursive: true }).filter((name) => name.endsWith('.blade.php'))) {
    const blade = readFileSync(path.join(root, 'resources/views', file), 'utf8').replace(/\{\{--.*?--\}\}/gs, '');
    const paths = [...blade.matchAll(/@vite\(([^)]*)\)/g)].flatMap(([, args]) => [...args.matchAll(/(["'])(.*?)\1/g)].map((match) => match[2]));

    if (paths.length > 0) {
        named.set(file, paths);
    }
}

// app.blade.php's own page: app.tsx imports every page by glob, which is what puts it in the manifest.
const PAGE = "resources/js/pages/{$page['component']}.tsx";

test('every script and style a view loads is an entry of the build', () => {
    const missing = [...named].flatMap(([file, paths]) => paths.filter((name) => name !== PAGE && !entries.includes(name)).map((name) => `${file}: ${name}`));

    assert.ok(named.has('app.blade.php'));
    assert.deepEqual(missing, [], 'add these to `input` in vite.config.ts');
});

test('every entry of the build is loaded by a view', () => {
    const loaded = new Set([...named.values()].flat());

    assert.ok(entries.length > 0);
    assert.deepEqual(entries.filter((entry) => !loaded.has(entry)), [], 'no view loads these: a @vite was lost, or the entry is no longer needed');
});
