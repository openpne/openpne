import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readTodo } from './read-todo.ts';

const TODAY = '2026-12-28'; // a Monday

test('a day named in the line is what it is due, and the rest is the title', () => {
    for (const [line, title, due] of [
        ['1/9まで 会場の予約', '会場の予約', '2027-01-09'],
        ['1月9日までに会場の予約', '会場の予約', '2027-01-09'],
        ['会場の予約 1/9（土）まで', '会場の予約', '2027-01-09'],
        ['明日までの宿題', '宿題', '2026-12-29'],
        ['金曜までに 振り込み', '振り込み', '2027-01-01'],
        ['by 1/9 Book the hall', 'Book the hall', '2027-01-09'],
        ['Book the hall by 1/9', 'Book the hall', '2027-01-09'],
        ['1/9 駅まで迎えに行く', '駅まで迎えに行く', '2027-01-09'],
        ['1/9 問題集を30まで解く', '問題集を30まで解く', '2027-01-09'],
        ['金曜 申込者を20までに絞る', '申込者を20までに絞る', '2027-01-01'],
        ['ごみを駅まで 1/9', 'ごみを駅まで', '2027-01-09'],
    ] as const) {
        assert.deepEqual(readTodo(line, TODAY), { title, due }, line);
    }
});

test('what cannot be a day alone is left as it was written', () => {
    for (const line of ['窓ふき', '駅まで歩く', '1/9 10時まで 会場の予約', '毎週水曜 ごみ出し', '1/9〜1/11 留守番', '卵を5までに減らす', '']) {
        assert.deepEqual(readTodo(line, TODAY), { title: line, due: null }, line);
    }
});
