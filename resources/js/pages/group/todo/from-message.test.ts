import assert from 'node:assert/strict';
import { test } from 'node:test';
import { askedIn } from './from-message.ts';

const TODAY = '2026-12-28';

for (const [body, title, due] of [
    ['1/9までに会場の予約お願いします', '会場の予約', '2027-01-09'],
    ['会場の予約、1/9までにお願いします！', '会場の予約', '2027-01-09'],
    ['会場は1/9までに予約してください', '会場は予約してください', '2027-01-09'],
    ['1月9日(土)までに参加費を集めます', '参加費を集めます', '2027-01-09'],
    ['20日までに振込をお願いします🙏', '振込', '2027-01-20'],
    ['Please book the hall by 1/9', 'Please book the hall', '2027-01-09'],
    ['おはよう\n1/9までに名簿をください\nよろしく', '名簿をください', '2027-01-09'],
    ['1/9までにお願いします', '', '2027-01-09'],
    ['1/12の飲み会の出欠を1/9までに返信ください', '1/12の飲み会の出欠を返信ください', '2027-01-09'],
    ['土曜の練習、木曜までに出欠をください', '土曜の練習、出欠をください', '2026-12-31'],
    ['１月９日までに会場をとってください！', '会場をとってください！', '2027-01-09'],
    ['会場の予約（1/9までに）', '会場の予約', '2027-01-09'],
] as const) {
    test(`${body} is offered`, () => assert.deepEqual(askedIn(body, TODAY, TODAY), { title, due, offered: true }));
}

for (const [body, title] of [
    ['牛乳買ってきて', '牛乳買ってきて'],
    ['お願いします', ''],
    ['1/9の17時までに提出', '1/9の17時までに提出'],
    ['1/9までには無理です', ''],
    ['会場は1/9までに予約、弁当は1/12までに注文', ''],
    ['1/9までに予約\n1/12までに注文', ''],
    ['12/20までに出してね', '出してね'],
    ['会場の予約は1/9までにできました', ''],
    ['I can’t do it by 1/9', ''],
    ['Prices fell by 1/3', 'Prices fell by 1/3'],
    [`1/9までに${'あ'.repeat(300)}`, ''],
] as const) {
    test(`${body.slice(0, 40)} is not`, () => {
        const read = askedIn(body, TODAY, TODAY);

        assert.deepEqual([read.title, read.due, read.offered], [title, null, false]);
    });
}

test('how long something lasts is no day to do it by', () => assert.equal(askedIn('1/5まで冬休みです', TODAY, TODAY).offered, false));

test('a day is read as of when it was written', () => {
    assert.equal(askedIn('明日までに返事ください', '2026-12-28', '2026-12-28').due, '2026-12-29');
    assert.equal(askedIn('明日までに返事ください', '2026-12-20', '2026-12-28').offered, false);
});
