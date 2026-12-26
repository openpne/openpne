import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addMonths, itemsOf, lanes, onDay, realDay, weeksBetween } from './days.ts';
import type { Entry, Item } from './types.ts';

const WEEK = weeksBetween('2026-12-27', '2027-01-02')[0]!;

const entry = (id: number, start: string, end = start, time: string | null = null): Entry => ({ id, groupId: 1, title: `e${id}`, start, end, time, endTime: null, place: null, note: null, repeats: null, until: null, days: [start], author: null, editor: null });
const drawn = (items: Item[]) => lanes(WEEK, items).map((row) => row.map((item) => item?.title ?? '-').join(' '));

test('weeks run on over the end of a month and of a year', () => {
    const weeks = weeksBetween('2026-12-20', '2027-01-23');

    assert.equal(weeks.length, 5);
    assert.deepEqual(weeks[1], ['2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02']);
    assert.equal(addMonths('2026-12', 1), '2027-01');
    assert.equal(addMonths('2027-01', -1), '2026-12');
});

test('a day a month does not have is no day', () => {
    assert.equal(realDay(2027, 2, 29), null);
    assert.equal(realDay(2028, 2, 29), '2028-02-29');
});

test('a day is read from what lasts all of it to what comes last', () => {
    const items = itemsOf(
        [entry(1, '2026-12-30', '2026-12-30', '19:00'), entry(2, '2026-12-30')],
        [{ id: 3, groupId: 1, title: 'event', start: '2026-12-30', time: '09:00', place: null, part: null }],
    );

    assert.deepEqual(onDay(items, '2026-12-30').map((item) => item.title), ['e2', 'event', 'e1']);
});

test('a run of days keeps one line of its week, and what does not meet it shares the line', () => {
    const items = itemsOf([entry(1, '2026-12-27'), entry(2, '2026-12-28', '2026-12-30'), entry(3, '2026-12-29'), entry(4, '2026-12-31')], []);

    assert.deepEqual(drawn(items), ['e1 e2 e2 e2 e4 - -', '- - e3 - - - -']);
});

test('a run from the week before to the one after fills its line', () => {
    assert.deepEqual(drawn(itemsOf([entry(1, '2026-12-01', '2027-02-01'), entry(2, '2027-01-03')], [])), ['e1 e1 e1 e1 e1 e1 e1']);
});
