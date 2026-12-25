import assert from 'node:assert/strict';
import { test } from 'node:test';
import { type Labels, pasteLabels, pastedRows } from './option-lines.ts';

type Row = Labels & { id: number };

const row = (id: number, caption_ja = '', caption_en = ''): Row => ({ id, caption_ja, caption_en });

function paste(rows: Row[], text: string, { index = 0, name = 'caption_ja' as keyof Labels, before = '', after = '' } = {}): string[] {
    return pasteLabels(rows, { index, name, before, after }, pastedRows(text, name)!, (at) => row(-100 - at)).options.map((one) => `${one.id}:${one.caption_ja}/${one.caption_en}`);
}

test('one label is left to the browser', () => {
    assert.equal(pastedRows('北海道', 'caption_ja'), null);
    assert.equal(pastedRows('北海道\r\n', 'caption_ja'), null);
    assert.equal(pastedRows('\t北海道\r\n', 'caption_ja'), null);
    assert.equal(pastedRows('\r\n \r\n', 'caption_en'), null);
});

test('lines fill the empty options and become new ones before the next written one', () => {
    assert.deepEqual(paste([row(1), row(2), row(3, '九州')], '北海道\n\n東北\r\n関東\n'), ['1:北海道/', '2:東北/', '-102:関東/', '3:九州/']);
});

test('an option written already keeps its label and its id, on whichever side of it the caret is', () => {
    const stored = () => [row(1, '北海道'), row(2, '東北'), row(3, '関東')];
    assert.deepEqual(paste(stored(), '青森\n岩手\n', { index: 1, after: '東北' }), ['1:北海道/', '-100:青森/', '-101:岩手/', '2:東北/', '3:関東/']);
    assert.deepEqual(paste(stored(), '青森\n岩手\n', { index: 1, before: '東北' }), ['1:北海道/', '2:東北/', '-100:青森/', '-101:岩手/', '3:関東/']);
    assert.deepEqual(paste([row(1, 'Foo', 'Bar')], 'A\tB', { before: 'Foo' }), ['1:Foo/Bar', '-100:A/B']);
});

test('a label selected whole is replaced', () => {
    assert.deepEqual(paste([row(1, 'Foo', 'Bar')], 'Food\tBars\nBaz\tQux'), ['1:Food/Bars', '-101:Baz/Qux']);
});

test('a list of the English labels is laid beside the Japanese ones, gaps included', () => {
    assert.deepEqual(paste([row(1, '赤'), row(2, '青'), row(3, '黄')], 'Red\r\n\r\nYellow\r\n', { name: 'caption_en' }), ['1:赤/Red', '2:青/', '3:黄/Yellow']);
});

test('two columns are the two labels, whichever label they are pasted into', () => {
    assert.deepEqual(paste([row(1), row(2, '', 'Kept')], '赤\tRed\n青\tBlue', { name: 'caption_en' }), ['1:赤/Red', '-101:青/Blue', '2:/Kept']);
    assert.deepEqual(paste([row(1)], '赤\tRed\r\n\tBlue\r\n緑\tGreen\tdark'), ['1:赤/Red', '-101:/Blue', '-102:緑/Green dark']);
});
