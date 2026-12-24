import assert from 'node:assert/strict';
import { test } from 'node:test';
import { emWidth, fitsSticker, stickerLines } from './layout.ts';

test('short words stand on one line', () => {
    assert.deepEqual(stickerLines('了解です'), ['了解です']);
    assert.deepEqual(stickerLines('ありがとう！'), ['ありがとう！']);
});

test('longer words break in two between words, never before a closing mark', () => {
    assert.deepEqual(stickerLines('おつかれさま！'), ['おつかれ', 'さま！']);
    assert.deepEqual(stickerLines('おはようございます'), ['おはよう', 'ございます']);
    assert.deepEqual(stickerLines('Good morning'), ['Good', 'morning']);
});

test('words with nowhere to break stay on one line', () => {
    assert.deepEqual(stickerLines('ーーーーーーーー'), ['ーーーーーーーー']);
});

test('an emoji of several code points is one character wide', () => {
    assert.equal(emWidth('👨‍👩‍👧'), 1);
});

test('the cap counts code points, as the server does', () => {
    assert.ok(fitsSticker('😀'.repeat(12), 12));
    assert.ok(!fitsSticker('😀'.repeat(13), 12));
    assert.ok(!fitsSticker('', 12));
    assert.ok(!fitsSticker('a\nb', 12));
});
