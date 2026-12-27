import assert from 'node:assert/strict';
import { test } from 'node:test';
import { daysTo, type EventYear, nextYear, occasionOf, plusDays, stepsOf } from './year-by-year.ts';

const said = (id: number, day: string, byOrganizer: boolean) => ({ id, day, body: '', author: null, byOrganizer });
const year = (over: Partial<EventYear>): EventYear => ({ id: 1, name: '', openDate: '2025-04-05', openTime: null, area: '', body: '', announced: '2025-02-20', deadline: '2025-03-29', organizer: null, headcount: 0, people: [], pictures: [], before: [], after: [], talked: false, ...over });

test('names the occasion without its number or its year', () => {
    assert.deepEqual(['第8回 川べりの花見', '川べりの花見 2026', '2026年度総会', 'Hanami (2026)', '第3回', '花見'].map(occasionOf), ['川べりの花見', '川べりの花見', '総会', 'Hanami', '第3回', '花見']);
});

test('counts days over a month and a leap day', () => {
    assert.equal(daysTo('2025-04-05', '2025-02-20'), -44);
    assert.equal(daysTo('2028-02-28', '2028-03-01'), 2);
    assert.equal(plusDays('2025-12-31', 1), '2026-01-01');
});

test('the next time falls on the same weekday, and never in the past', () => {
    assert.equal(nextYear('2025-04-05', '2025-12-01'), '2026-04-04');
    assert.equal(nextYear('2019-04-06', '2026-12-28'), '2027-03-27');
});

test('puts the steps in the order of the days, with only the organizer before it and everyone after', () => {
    const steps = stepsOf(year({ before: [said(1, '2025-03-01', true), said(2, '2025-03-02', false)], after: [said(3, '2025-04-05', false), said(4, '2025-04-08', true)] }));
    assert.deepEqual(steps.map(({ key, offset }) => [key, offset]), [['announced', -44], ['c1', -35], ['deadline', -7], ['day', 0], ['c3', 0], ['c4', 3]]);
});

test('an event announced on its day still begins with the call', () => {
    assert.deepEqual(stepsOf(year({ announced: '2025-04-05', deadline: null })).map(({ key }) => key), ['announced', 'day']);
});
