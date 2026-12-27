import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isOvernight, isWritten, moveStart, wholeDays, withTimes } from './span.ts';

const span = (start: string, time: string, end: string, endTime: string) => ({ start, time, end, endTime });

test('the end goes along with the start', () => {
    assert.deepEqual(moveStart(span('2027-01-10', '15:00', '2027-01-10', '16:30'), { start: '2027-01-10', time: '19:00' }), span('2027-01-10', '19:00', '2027-01-10', '20:30'));
    assert.deepEqual(moveStart(span('2027-01-10', '15:00', '2027-01-10', '16:30'), { start: '2027-01-31', time: '23:00' }), span('2027-01-31', '23:00', '2027-02-01', '00:30'));
    assert.deepEqual(moveStart(span('2027-01-31', '23:00', '2027-02-01', '00:30'), { start: '2027-01-31', time: '15:00' }), span('2027-01-31', '15:00', '2027-01-31', '16:30'));
    assert.deepEqual(moveStart(span('2027-01-10', '', '2027-01-12', ''), { start: '2027-01-20', time: '' }), span('2027-01-20', '', '2027-01-22', ''));
    assert.deepEqual(moveStart(span('2027-01-10', '15:00', '2027-01-10', ''), { start: '2027-01-11', time: '15:00' }), span('2027-01-11', '15:00', '2027-01-11', ''));
});

test('times begin at the next full hour, and taken off again leave the days as they were', () => {
    const day = span('2027-01-10', '', '2027-01-10', '');
    assert.deepEqual(withTimes(day, 14), span('2027-01-10', '15:00', '2027-01-10', '16:00'));
    assert.deepEqual(withTimes(day, 23), span('2027-01-10', '23:00', '2027-01-11', '00:00'));
    assert.deepEqual(wholeDays(withTimes(day, 23)), day);
    const camp = span('2027-01-10', '', '2027-01-12', '');
    assert.deepEqual(withTimes(camp, 8), span('2027-01-10', '09:00', '2027-01-12', '10:00'));
    assert.deepEqual(wholeDays(withTimes(camp, 8)), camp);
});

test('a year half typed is no day yet', () => {
    assert.deepEqual(['', '0002-01-10', '0202-01-10', '2027-01-10'].map(isWritten), [false, false, false, true]);
});

test('an end that is not after the start is not carried along, and one being typed is left alone', () => {
    assert.equal(moveStart(span('2027-01-10', '', '2027-01-05', ''), { start: '2027-01-05', time: '' }).end, '2027-01-05');
    assert.equal(moveStart(span('2027-01-10', '', '2027-01-05', ''), { start: '2027-01-07', time: '' }).end, '2027-01-07');
    assert.deepEqual(moveStart(span('2027-01-10', '19:00', '2027-01-10', '12:00'), { start: '2027-01-10', time: '10:00' }), span('2027-01-10', '10:00', '2027-01-10', '12:00'));
    assert.deepEqual(moveStart(span('2027-01-14', '20:00', '', '21:00'), { start: '2027-01-20', time: '20:00' }), span('2027-01-20', '20:00', '', '21:00'));
});

test('a last day that is there only for the night goes with the end time', () => {
    const late = moveStart(span('2027-01-10', '15:00', '2027-01-10', '16:00'), { start: '2027-01-10', time: '23:30' });
    assert.equal(late.end, '2027-01-11');
    assert.equal(isOvernight(late), true);
    assert.equal(wholeDays(late).end, '2027-01-10');
    assert.equal(isOvernight(span('2027-01-10', '09:00', '2027-01-11', '15:00')), false);
    assert.equal(wholeDays(span('2027-01-10', '19:00', '2027-01-12', '08:00')).end, '2027-01-12');
    assert.equal(wholeDays(span('2027-01-10', '19:00', '', '00:00')).end, '');
});
