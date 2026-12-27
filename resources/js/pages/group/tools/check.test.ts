import assert from 'node:assert/strict';
import { test } from 'node:test';
import { findings, takeHtml } from './check.ts';

test('takes the page out of an answer with words around it', () => {
    assert.equal(takeHtml('Here it is.\n\n```html\n<p>a</p>\n```\n\nPaste it.'), '<p>a</p>');
    assert.equal(takeHtml('Sure:\n<!DOCTYPE html><html><p>a</p></html>\nDone'), '<!DOCTYPE html><html><p>a</p></html>');
    assert.equal(takeHtml(' <p>a</p> '), '<p>a</p>');
});

test('takes the longest of several blocks', () => {
    assert.equal(takeHtml('```html\n<p>the whole page</p>\n```\nand\n```\n<b>\n```'), '<p>the whole page</p>');
});

test('says what does not work here', () => {
    assert.deepEqual(findings('hello'), ['not-html']);
    assert.deepEqual(findings('<p>fine</p><script>openpne.confirm("?")</script>'), []);
    assert.deepEqual(findings('<script src="https://a.test/x.js"></script>'), ['outside']);
    assert.deepEqual(findings('<script>localStorage.a = 1; if (confirm("?")) {}</script>'), ['storage', 'dialog']);
    assert.deepEqual(findings('<!DOCTYPE html><html><script>let a ='), ['cut']);
});
