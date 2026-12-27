import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addMonths, comingUp, itemsOf, lanes, onDay, OWN_COLOR, realDay, weeksBetween } from './days.ts';
import type { Entry, Item } from './types.ts';

const WEEK = weeksBetween('2026-12-27', '2027-01-02')[0]!;

const entry = (id: number, start: string, end = start, time: string | null = null): Entry => ({ id, groupId: 1, title: `e${id}`, start, end, time, endTime: null, place: null, note: null, repeats: null, until: null, color: null, days: [start], author: null, editor: null });
const blue = () => 'blue';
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
        blue,
    );

    assert.deepEqual(onDay(items, '2026-12-30').map((item) => item.title), ['e2', 'event', 'e1']);
});

test('an entry has the color picked for it, or that of its group, or as nobody else\'s its own', () => {
    const party = { id: 9, groupId: 1, title: 'party', start: '2027-01-05', time: null, place: null, part: null };
    const items = itemsOf([entry(1, '2027-01-01'), { ...entry(2, '2027-01-02'), color: 'green' }, { ...entry(3, '2027-01-03'), groupId: null }, { ...entry(4, '2027-01-04'), groupId: null, color: 'green' }], [party], blue);

    assert.deepEqual(items.map((item) => item.color), ['blue', '#15803d', OWN_COLOR, '#15803d', 'blue']);
});

test('a run of days keeps one line of its week, and what does not meet it shares the line', () => {
    const items = itemsOf([entry(1, '2026-12-27'), entry(2, '2026-12-28', '2026-12-30'), entry(3, '2026-12-29'), entry(4, '2026-12-31')], [], blue);

    assert.deepEqual(drawn(items), ['e1 e2 e2 e2 e4 - -', '- - e3 - - - -']);
});

test('a run from the week before to the one after fills its line', () => {
    assert.deepEqual(drawn(itemsOf([entry(1, '2026-12-01', '2027-02-01'), entry(2, '2027-01-03')], [], blue)), ['e1 e1 e1 e1 e1 e1 e1']);
});

test('what happens once soon is named beside the next three, whatever repeats before it', () => {
    const weekly = (id: number, ...days: string[]): Entry => ({ ...entry(id, '2026-01-01'), repeats: 'week', days });
    const party = { id: 9, groupId: 1, title: 'party', start: '2027-01-05', time: null, place: null, part: null };
    const names = (entries: Entry[]) => comingUp(itemsOf(entries, [party], blue), '2026-12-27').map((item) => item.title);

    const busy = [weekly(1, '2026-12-28', '2027-01-04'), weekly(2, '2026-12-29', '2027-01-05'), weekly(3, '2026-12-30')];
    assert.deepEqual(names(busy), ['e1', 'e2', 'e3', 'party']);
    // Fourteen days on and no further, and three of them at most.
    assert.deepEqual(names([...busy, entry(4, '2027-01-10'), entry(5, '2027-01-11')]), ['e1', 'e2', 'e3', 'party', 'e4']);
    assert.deepEqual(names([...busy, entry(4, '2027-01-08'), entry(5, '2027-01-09'), entry(6, '2027-01-10')]), ['e1', 'e2', 'e3', 'party', 'e4', 'e5']);
    // Nothing repeats: three, as many as there are places.
    assert.deepEqual(names([entry(1, '2026-12-28'), entry(2, '2026-12-29'), entry(3, '2026-12-30')]), ['e1', 'e2', 'e3']);
    // Nor does a birthday give way to what comes every week.
    assert.deepEqual(names([...busy, { ...entry(4, '2020-01-03'), repeats: 'year', days: ['2027-01-03'] }]), ['e1', 'e2', 'e3', 'e4', 'party']);
    // At one time of one day the server and this page choose alike, by the number and not as text.
    assert.deepEqual(names([weekly(7, '2026-12-28'), weekly(8, '2026-12-29'), weekly(9, '2026-12-30'), entry(10, '2026-12-30')]), ['e7', 'e8', 'e9', 'e10', 'party']);
    // One under way is no appointment to come.
    assert.deepEqual(names([entry(1, '2026-12-20', '2027-01-20'), weekly(2, '2026-12-28', '2027-01-04')]), ['e1', 'e2', 'e2', 'party']);
});
