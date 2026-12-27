import assert from 'node:assert/strict';
import { test } from 'node:test';
import { splitWords, wordsIn } from './group-words.ts';

const words = ['例の店', '第二回事件', '事件', 'ケン', 'BBQ'].map((word) => ({ word }));
const marked = (text: string) => wordsIn(text, words).map(({ word }) => word);

test('finds a word in the middle of a sentence', () => {
    assert.deepEqual(splitWords('明日は例の店で', words), [
        { word: null, text: '明日は' },
        { word: { word: '例の店' }, text: '例の店' },
        { word: null, text: 'で' },
    ]);
});

test('takes the longer of two that begin or end together', () => {
    assert.deepEqual(marked('第二回事件の話'), ['第二回事件']);
    assert.deepEqual(marked('あの事件'), ['事件']);
});

test('a run of katakana or of letters is one word', () => {
    assert.deepEqual(marked('ケンカはだめ'), []);
    assert.deepEqual(marked('ケンが来る'), ['ケン']);
    assert.deepEqual(marked('BBQs'), []);
    assert.deepEqual(marked('夏はBBQだ'), ['BBQ']);
});

test('names a word said twice once, and keeps the text whole', () => {
    const text = '例の店から例の店へ';
    assert.deepEqual(marked(text), ['例の店']);
    assert.equal(splitWords(text, words).map((segment) => segment.text).join(''), text);
});
