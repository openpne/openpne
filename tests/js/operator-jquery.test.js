import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

/**
 * Administrators' scripts on a raw-HTML site are the only callers, so no other test fails when a
 * major release removes what they call; moving off 3.x is decided by a person, not a version bump.
 */
test('the jQuery shipped for administrator HTML stays on 3.x', () => {
    const pkg = JSON.parse(readFileSync(new URL('../../package.json', import.meta.url), 'utf8'));

    const installed = JSON.parse(readFileSync(new URL('../../node_modules/jquery/package.json', import.meta.url), 'utf8'));

    assert.match(pkg.dependencies.jquery, /^3\.\d+\.\d+$/);
    assert.equal(installed.version, pkg.dependencies.jquery);
});

test('the build and OperatorContent name the same manifest key', () => {
    const key = "'node_modules/jquery/dist/jquery.min.js'";

    assert.ok(readFileSync(new URL('../../vite.config.ts', import.meta.url), 'utf8').includes(`originalFileName: ${key}`));
    assert.ok(readFileSync(new URL('../../app/Support/OperatorContent.php', import.meta.url), 'utf8').includes(`Vite::asset(${key})`));
});
