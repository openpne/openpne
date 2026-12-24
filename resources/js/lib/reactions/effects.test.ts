import '../../components/compose/test-dom.ts';
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { intendEffect, playEffect, playIntended } from './effects.ts';

let still = false;
let moved = 0;

beforeEach(() => {
    still = false;
    moved = 0;
    document.body.innerHTML = '<button><span data-reaction-face>word</span></button>';
    window.matchMedia = (() => ({ matches: still })) as unknown as typeof window.matchMedia;
    window.Element.prototype.animate = (() => {
        moved += 1;

        return {};
    }) as unknown as Element['animate'];
});

const chip = () => document.querySelector('button')!;

test('each effect moves something, and none does not', () => {
    for (const [effect, count] of [['none', 0], ['bounce', 1], ['confetti', 34], ['rise', 9]] as const) {
        moved = 0;
        playEffect(effect, chip());
        assert.equal(moved, count, effect);
    }
});

test('Alpine is told to leave the copies of a face it drew alone', () => {
    playEffect('rise', chip());
    const copies = document.querySelectorAll('body > [aria-hidden] [data-reaction-face]');
    assert.equal(copies.length, 9);
    copies.forEach((copy) => assert.ok(copy.closest('[x-ignore]')));
});

test('nothing moves for a reader who asked for less motion, unless they ask for this one', () => {
    still = true;
    playEffect('confetti', chip());
    assert.equal(moved, 0);
    assert.equal(document.body.children.length, 1);
    playEffect('bounce', chip(), true);
    assert.equal(moved, 1);
});

test('a lit chip plays what was pressed for it, once, and a chip nobody here pressed plays nothing', () => {
    playIntended('a', chip());
    assert.equal(moved, 0);

    intendEffect('a', 'bounce');
    playIntended('b', chip());
    assert.equal(moved, 0);
    playIntended('a', chip());
    playIntended('a', chip());
    assert.equal(moved, 1);
});

test('a press whose chip lights long after plays nothing', (t) => {
    t.mock.timers.enable({ apis: ['Date'] });
    intendEffect('a', 'bounce');
    t.mock.timers.tick(1500);
    playIntended('a', chip());
    assert.equal(moved, 0);
});
