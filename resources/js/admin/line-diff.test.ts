import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { lineDiff } from './line-diff.ts';

const drawn = (before: string, after: string) =>
    lineDiff(before, after).map(({ side, parts: [head, middle, tail] }) => `${{ same: ' ', gone: '-', new: '+' }[side]}${head}[${middle}]${tail}`);

describe('lineDiff', () => {
    it('marks what differs inside a line that took the place of another', () => {
        assert.deepEqual(drawn('a\nopen until 5\nz', 'a\nopen until 6\nz'), [' a[]', '-open until [5]', '+open until [6]', ' z[]']);
    });

    it('keeps the lines between two changes', () => {
        assert.deepEqual(drawn('one\nkeep\ntwo', 'keep\ntwo\nthree'), ['-[one]', ' keep[]', ' two[]', '+[three]']);
    });

    it('takes an empty text as no line at all', () => {
        assert.deepEqual(drawn('', 'new'), ['+[new]']);
        assert.deepEqual(drawn('old', ''), ['-[old]']);
        assert.deepEqual(drawn('same', 'same'), [' same[]']);
    });

    it('does not cut an emoji in two', () => {
        assert.deepEqual(drawn('😀', '😁'), ['-[😀]', '+[😁]']);
    });

    it('adds up to both texts, also for long ones with nothing in common', () => {
        const before = Array.from({ length: 1200 }, (_, n) => `a${n}`).join('\n');
        const after = Array.from({ length: 1100 }, (_, n) => `b${n}`).join('\n');
        const lines = lineDiff(before, after);
        const side = (without: string) => lines.filter((line) => line.side !== without).map((line) => line.parts.join('')).join('\n');
        assert.deepEqual(side('new'), before);
        assert.deepEqual(side('gone'), after);
    });
});
