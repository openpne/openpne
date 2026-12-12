import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rowReactions, type ReactionsOnPage } from './row.ts';

const page: ReactionsOnPage = { chips: (_id, rendered) => rendered, toggle: () => {}, showReactors: () => {}, reactorsUrl: (id) => `/r/${id}` };
const chips = [{ emoji: '\u{1F44D}', count: 1, mine: false }];

test('a reader with page state and a vocabulary may react', () => {
    assert.equal(typeof rowReactions(1, chips, ['\u{1F44D}'], page).onToggle, 'function');
});

test('an empty vocabulary (reactions switched off) leaves counts and nothing to press, page state or not', () => {
    assert.deepEqual(rowReactions(1, chips, [], page), { chips, vocabulary: [] });
});
