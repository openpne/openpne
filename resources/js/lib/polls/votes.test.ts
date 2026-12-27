import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PollData } from './types.ts';
import { choiceLines, inPlaceOf, isLongChoice, pasteLines, pollErrorIn, usableOptions, withVotes } from './votes.ts';

const poll = (over: Partial<PollData> = {}): PollData => ({
    id: 1, question: 'Which day?', isAsked: false, multiple: false, showsNames: true, closesAt: null, ended: false, voters: 3, canVote: true, needs: null, canManage: false, url: '/polls/1', source: null,
    options: [
        { id: 10, label: 'Sat', count: 2, mine: true, faces: [] },
        { id: 11, label: 'Sun', count: 1, mine: false, faces: [] },
    ],
    ...over,
});
const read = (now: PollData) => [now.voters, ...now.options.map((option) => `${option.count}${option.mine ? '*' : ''}`)];

test('a press moves the one choice, and adds to several', () => {
    assert.deepEqual(read(withVotes(poll(), [{ option: 11, chosen: true }])), [3, '1', '2*']);
    assert.deepEqual(read(withVotes(poll({ multiple: true }), [{ option: 11, chosen: true }])), [3, '2*', '2*']);
});

test('the last choice taken back takes the voter with it, and a repeated press changes nothing', () => {
    assert.deepEqual(read(withVotes(poll(), [{ option: 10, chosen: false }])), [2, '1', '1']);
    assert.deepEqual(read(withVotes(poll(), [{ option: 10, chosen: true }])), [3, '2*', '1']);
    assert.deepEqual(read(withVotes(poll(), [{ option: 11, chosen: false }])), [3, '2*', '1']);
});

test('an answer keeps where the copy stands', () => {
    const source = { author: 'Aoi', place: 'Picnic', url: '/topics/1' };
    const drawn = inPlaceOf(poll({ source, isAsked: true }), poll({ voters: 9 }));
    assert.equal(drawn.voters, 9);
    assert.deepEqual([drawn.source, drawn.isAsked], [source, true]);
});

test('blank and repeated choices are dropped', () => {
    assert.deepEqual(usableOptions([' a ', '', 'b', 'a', '  ']), ['a', 'b']);
});

test('a refusal is found whichever part of the poll it names', () => {
    assert.equal(pollErrorIn({ 'poll.options.0': 'twice', body: 'x' }), 'twice');
    assert.equal(pollErrorIn({ body: 'x', pollen: 'y' }), null);
});

test('pasted lines fill the empty choices after them, and push the written ones on', () => {
    assert.deepEqual(choiceLines(' Sat \r\n\r\nSun\n'), ['Sat', 'Sun']);
    assert.deepEqual(pasteLines(['', '', ''], 0, ['a', 'b']), ['a', 'b', '']);
    assert.deepEqual(pasteLines(['x', '', 'y', ''], 1, ['a', 'b', 'c']), ['x', 'a', 'b', 'c', 'y']);
});

test('a choice is measured in characters', () => {
    assert.equal(isLongChoice('🎂'.repeat(60)), false);
    assert.equal(isLongChoice('a'.repeat(61)), true);
});
