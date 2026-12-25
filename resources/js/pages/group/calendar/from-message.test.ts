import assert from 'node:assert/strict';
import { test } from 'node:test';
import { draftFrom } from './from-message.ts';

const TODAY = '2026-12-26';

for (const [body, day, time] of [
    ['三者面談、1月20日の16時からだって。どっちか来れる？', '2027-01-20', '16:00'],
    ['次は 1 月 16 日の土曜、13 時からうちでやりましょう。', '2027-01-16', '13:00'],
    ['Dinner on 1/20 at 7pm?', '2027-01-20', '19:00'],
    ['お正月は1月2日に行きますね。', '2027-01-02', null],
] as const) {
    test(`${body} is offered`, () => {
        const { draft, offered } = draftFrom(body, TODAY, TODAY);

        assert.deepEqual([offered, draft.start, draft.time, draft.title], [true, day, time, '']);
    });
}

for (const body of ['今日は少し遅くなる。', '明日楽しみですね', '人参を1/2本ください', '19時に着きます', 'https://example.com/2027/1月20日', '第２回の写真です']) {
    test(`${body} is not`, () => assert.equal(draftFrom(body, TODAY, TODAY).offered, false));
}

test('a day is read as of when it was written, and one gone by is not offered', () => {
    assert.equal(draftFrom('明日 19時 集合', '2026-12-26', '2026-12-26').draft.start, '2026-12-27');
    assert.equal(draftFrom('明日 19時 集合', '2026-12-20', '2026-12-26').offered, false);
});
