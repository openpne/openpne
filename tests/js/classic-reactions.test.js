import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInThisContext } from 'node:vm';

/**
 * The script is loaded the way the browser loads it (evaluated, not imported) with a `module` in
 * scope: that branch hands back the pure half and skips the DOM wiring.
 */
const load = (path) => {
    const source = readFileSync(fileURLToPath(new URL(`../../${path}`, import.meta.url)), 'utf8');
    const script = { exports: {} };
    runInThisContext(`(function (module) {\n${source}\n})`, { filename: path })(script);

    return script.exports;
};

const { fragmentUrl, holds } = load('public/js/classic-reactions.js');

const HEART = '❤️';

test('the reactor list is asked for as the Classic fragment, whatever the URL already carries', () => {
    assert.equal(fragmentUrl('/diary/1/reactions', 'https://sns.example/diary/1'), 'https://sns.example/diary/1/reactions?fragment=classic');
    assert.equal(fragmentUrl('https://sns.example/x/reactions?fragment=json', 'https://sns.example/'), 'https://sns.example/x/reactions?fragment=classic');
});

test('holding an emoji is an exact match on a chip of the viewer', () => {
    const chips = [{ emoji: HEART, count: 2, mine: true }, { emoji: '\u{1F44D}', count: 1, mine: false }];

    assert.equal(holds(chips, HEART), true);
    assert.equal(holds(chips, '❤'), false); // the bare dingbat is another reaction
    assert.equal(holds(chips, '\u{1F44D}'), false);
    assert.equal(holds([], HEART), false);
});

test('the controls the script hides have the display rule the skin would otherwise beat', () => {
    const css = readFileSync(fileURLToPath(new URL('../../public/css/classic-reactions.css', import.meta.url)), 'utf8');

    assert.match(css, /\.like \.reactionsWho\[hidden\]\s*\{\s*display:\s*none;/);
});
