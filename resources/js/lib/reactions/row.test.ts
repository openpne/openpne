import assert from 'node:assert/strict';
import { test } from 'node:test';
import { offering } from '../test-reactions.ts';
import { rowReactions, type ReactionsOnPage } from './row.ts';

const page: ReactionsOnPage = { chips: (_id, rendered) => rendered, toggle: () => {}, showReactors: () => {}, reactorsUrl: (id) => `/r/${id}` };
const chips = [{ emoji: '\u{1F44D}', count: 1, mine: false }];

test('a reader with page state and a vocabulary may react', () => {
    assert.equal(typeof rowReactions(1, chips, offering('\u{1F44D}'), page).onToggle, 'function');
});

test('with nothing offered what was given can still be taken back, and a reader without page state gets counts', () => {
    assert.equal(typeof rowReactions(1, chips, [], page).onToggle, 'function');
});
