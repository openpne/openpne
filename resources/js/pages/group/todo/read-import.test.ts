import assert from 'node:assert/strict';
import { test } from 'node:test';
import { decode, guess, linesOf, readTable, rowsOf, type Row } from './read-import.ts';

const TODAY = '2026-12-28';
/** A site in Tokyo. */
const siteDay = (iso: string): string => new Date(new Date(iso).getTime() + 9 * 3_600_000).toISOString().slice(0, 10);
const read = (text: string): Row[] => {
    const table = readTable(text)!;

    return rowsOf(table, guess(table.head), TODAY, siteDay);
};
const brief = (rows: Row[]) => rows.map(({ title, due, done }) => [title, due, done]);

test('pasted lines lose their bullets and boxes, and a ticked one is done', () => {
    assert.deepEqual(brief(linesOf('- [ ] 1/9まで 会場の予約\n- [x] あいさつ\n・牛乳\n☑ 卵\n\n  1. 名簿\n3個のりんご\r\n-5度の日の服\n', TODAY)), [
        ['会場の予約', '2027-01-09', false],
        ['あいさつ', null, true],
        ['牛乳', null, false],
        ['卵', null, true],
        ['名簿', null, false],
        ['3個のりんご', null, false],
        ['5度の日の服', null, false],
    ]);
});

test('a table is known by the words over its columns, in Japanese and English', () => {
    assert.deepEqual(read('件名,期限,状態,メモ\n会場の予約,2027/1/9,未着手,鍵を借りる\nあいさつ,2026年12月20日,完了,\n'), [
        { title: '会場の予約', due: '2027-01-09', done: false, note: '鍵を借りる', list: '' },
        { title: 'あいさつ', due: '2026-12-20', done: true, note: null, list: '' },
    ]);
    assert.deepEqual(read('Task ID,Created At,Completed At,Name,Section/Column,Assignee,Due Date,Notes\n1,2026-12-01,,Book the hall,Festival,Ann,2027-01-09,"Ask, then\ncall ""Ben"""\n2,2026-12-01,2026-12-05,Greet,,,,\n'), [
        { title: 'Book the hall', due: '2027-01-09', done: false, note: 'Ask, then\ncall "Ben"', list: 'Festival' },
        { title: 'Greet', due: null, done: true, note: null, list: '' },
    ]);
});

test('sections and comments between the tasks are left out, and a day that comes back goes to the note', () => {
    assert.deepEqual(
        read('TYPE,CONTENT,DESCRIPTION,PRIORITY,INDENT,AUTHOR,RESPONSIBLE,DATE,DATE_LANG,DEADLINE\nmeta,view_style=list,,,,,,,,\nsection,Kitchen,,,,,,,,\ntask,Water the plants,,1,1,,,every Monday,en\nnote,A comment,,,,,,,\ntask,Milk,2 l,4,1,,,2027-01-04,en\n').map(({ title, note, due }) => [title, note, due]),
        [['Water the plants', 'every Monday', null], ['Milk', '2 l', '2027-01-04']],
    );
});

test('lines before the headings are passed over, and an instant is of its day on the site', () => {
    assert.deepEqual(read('"Date: 2026-12-28"\n"Version: 7.1"\n"Status: 0 Normal, 1 Completed"\n"Folder Name","List Name","Title","Content","Due Date","Status"\n"","Home","Bins","","2027-01-08T15:00:00+0000","0"\n"","Home","Rent","","","2"\n'), [
        { title: 'Bins', due: '2027-01-09', done: false, note: null, list: 'Home' },
        { title: 'Rent', due: null, done: true, note: null, list: 'Home' },
    ]);
});

test('which of 3/4/2027 is the month is told by the other days of the column', () => {
    const days = (...values: string[]) => read(`Title\tDue\n${values.map((value) => `a\t${value}`).join('\n')}`).map(({ due }) => due);
    assert.deepEqual(days('3/4/2027', '12/31/2026'), ['2027-03-04', '2026-12-31']);
    assert.deepEqual(days('3/4/2027', '31/12/2026'), ['2027-04-03', '2026-12-31']);
    assert.deepEqual(days('Jan 9, 2027', '9 Jan 2027', 'Sat, 9 January 2027 10:00', '1月9日', '2027-02-30'), ['2027-01-09', '2027-01-09', '2027-01-09', '2027-01-09', null]);
});

test('text that is no table is not taken for one, and a file named as one is', () => {
    assert.equal(readTable('牛乳、卵\n名前,を書く\nパン'), null);
    assert.equal(readTable(''), null);
    assert.deepEqual(readTable('a,b\nc,d', true), { head: ['a', 'b'], rows: [['c', 'd']], known: false });
    assert.equal(readTable('牛乳\n卵', true), null, 'one column without a heading is lines');
    assert.deepEqual(readTable('#,題,状況\n12,タスク,完了\n', true)!.head, ['#', '題', '状況'], 'a to-do is not taken for the headings');
});

test('what does not fit is kept in the note as far as that holds', () => {
    const [row] = linesOf('あ'.repeat(300), TODAY);
    assert.equal(row!.title.length, 200);
    assert.equal(row!.note, 'あ'.repeat(300));
    assert.equal(read(`Title,Notes\na,${'b'.repeat(3000)}`)[0]!.note!.length, 2000);
});

test('an emoji is not cut in two, and a line of nothing to see is no to-do', () => {
    const [row] = linesOf(`${'あ'.repeat(198)}😀${'い'.repeat(20)}`, TODAY);
    assert.equal(row!.title, `${'あ'.repeat(198)}😀…`);
    assert.deepEqual(brief(linesOf('牛乳\n\u200B\n卵', TODAY)), [['牛乳', null, false], ['卵', null, false]]);
});

test('what is done is known by a mark, a word or the day of it', () => {
    const done = (value: string) => read(`Title,Completed\na,"${value}"\n`)[0]!.done;
    for (const value of ['○', '✔️', '✅', 'レ', '対応済み', '済', '100%', 'Finished', 'December 5, 2026', '5 Dec 2026', '2026.12.05', '12/5/26', '2026-12-05T10:00:00Z']) {
        assert.equal(done(value), true, value);
    }
    for (const value of ['', '未済', '未完了', '進行中', '50%', '0', 'No', 'Not started', 'In progress', '×']) {
        assert.equal(done(value), false, value);
    }
    assert.equal(read('Title,Progress\na,Completed\n')[0]!.done, true);
});

test('a range is no day, and an instant may be written with a space', () => {
    const due = (value: string) => read(`Title,Due\na,"${value}"\n`).map((row) => [row.due, row.note])[0];
    for (const value of ['January 9, 2027 → January 12, 2027', '2027/01/09 → 2027/01/12', '2027年1月9日 → 2027年1月12日', '2027-01-09 - 2027-01-12']) {
        assert.deepEqual(due(value), [null, value]);
    }
    assert.deepEqual(due('2027-01-08 15:00:00 +0000'), ['2027-01-09', null]);
    assert.deepEqual(due('2027-01-09 10:00'), ['2027-01-09', null]);
});

test('Shift_JIS, UTF-8 and UTF-16 are read', () => {
    assert.equal(decode(Uint8Array.from([0x8b, 0x8d, 0x93, 0xfb]).buffer), '牛乳');
    assert.equal(decode(new TextEncoder().encode('牛乳').buffer as ArrayBuffer), '牛乳');
    assert.equal(decode(Uint8Array.from([0xff, 0xfe, 0x5b, 0x72, 0x73, 0x4e]).buffer), '牛乳');
});
