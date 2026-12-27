import assert from 'node:assert/strict';
import { test } from 'node:test';
import { draftFrom } from './from-message.ts';

const TODAY = '2026-12-26';

for (const [body, day, time] of [
    ['三者面談、1月20日の16時からだって。どっちか来れる？', '2027-01-20', '16:00'],
    ['次は 1 月 16 日の土曜、13 時からうちでやりましょう。', '2027-01-16', '13:00'],
    ['Dinner on 1/20 at 7pm?', '2027-01-20', '19:00'],
    ['お正月は1月2日に行きますね。', '2027-01-02', null],
    ['１月２０日（水）１６：００に決まりました', '2027-01-20', '16:00'],
    ['大会は2027年10月20日です', '2027-10-20', null],
] as const) {
    test(`${body} is offered`, () => {
        const { draft, offered } = draftFrom(body, TODAY, TODAY);

        assert.deepEqual([offered, draft.start, draft.time, draft.title], [true, day, time, '']);
    });
}

for (const body of ['今日は少し遅くなる。', '明日楽しみですね', '人参を1/2本ください', '19時に着きます', 'https://example.com/2027/1月20日', '第２回の写真です',
    '1/20は無理。1/22の19時でどう？', '1月20日の歯医者は中止。22日の10時に行く', '20日の16時か21日の10時', '1月20日の飲み会は中止です', '10月20日に買った靴、もう壊れた', '1月2月は寒いから、明日コート買う',
    '明日から3月10日まで休み', '土曜に5月10万円', '2/3 of us arrive at 7pm', 'add 1/2 cup sugar, bake at 6pm', '今日10時に起きた']) {
    test(`${body} is not`, () => assert.equal(draftFrom(body, TODAY, TODAY).offered, false));
}

test('a day is read as of when it was written, and one gone by is not offered', () => {
    assert.equal(draftFrom('明日 19時 集合', '2026-12-26', '2026-12-26').draft.start, '2026-12-27');
    assert.equal(draftFrom('明日 19時 集合', '2026-12-20', '2026-12-26').offered, false);
});

test('where two days are named, the form is given neither', () => {
    const { draft } = draftFrom('1/20は無理。1/22の19時でどう？', TODAY, TODAY);

    assert.deepEqual([draft.start, draft.time], [TODAY, null]);
});

for (const [body, title] of [
    ['1/9 10時 歯医者', '歯医者'],
    ['1/9 10時\n歯医者', '歯医者'],
    ['1月16日 12時におばあちゃんの家', 'おばあちゃんの家'],
    ['1/9 10時 にわとり小屋掃除', 'にわとり小屋掃除'],
    ['1/9 10時 日本酒の会', '日本酒の会'],
    ['1/9 10時 打ち合わせ', '打ち合わせ'],
    ['1/9 10時', ''],
] as const) {
    test(`${JSON.stringify(body)} is named "${title}"`, () => assert.equal(draftFrom(body, TODAY, TODAY).draft.title, title));
}

test('a sentence, an answer or a part of either is not made a name', () => {
    for (const body of ['1月20日 16時に決まりました', '1/20 19時から飲みに行かない？', '忘年会は1月16日 19時から', '1月9日 10時までに提出', '1/9 10時ごろ 歯医者', '1/9 10時なら行ける', '1月9日はお父さんの誕生日',
        '1/9 10時 行けない', '1/9 10時 了解', '1/9 10時に変更', '1/9 10時 オッケー', '1/9 10時 3人', '次は1/9 10時', 'おはよう\n1/9 10時', '1/9 10時:歯医者', '1/9 10時 - 歯医者', '1/9 10時\n歯医者\n保険証', 'See you 1/20 7pm', '1/20 at 7pm', "1/20 7pm can't make it", '1/9 10時からでんき点検']) {
        assert.equal(draftFrom(body, TODAY, TODAY).draft.title, '', body);
    }
});
