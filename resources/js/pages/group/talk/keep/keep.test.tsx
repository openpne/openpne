import { expect, test } from 'vitest';
import type { TalkMessage } from '../types';
import { asMarkdown, bodyOf } from './body-of';
import { keepable, keepFor, type KeptMessage, named } from './kept';

const hana = { id: 1, name: 'Hana', isAi: false };
const ken = { id: 2, name: 'Ken*', isAi: false };
const said = (author: KeptMessage['author'], body: string, createdAt = '2027-01-03T10:00:00+09:00'): KeptMessage => ({ author, body, createdAt });
const message = (id: number, isOwn: boolean, more: object = {}): TalkMessage =>
    ({ id, body: `words ${id}`, sticker: null, stickerPicture: null, images: [], files: [], author: isOwn ? hana : ken, createdAt: '2027-01-03T10:00:00+09:00', isOwn, ...more }) as unknown as TalkMessage;
const picture = { id: 9, url: '/file/9', thumbnailUrl: '/thumb/9' };
const how = { format: 'markdown' as const, named: true, dayOf: (iso: string) => iso.slice(0, 10), today: '2027-01-05', dayName: (day: string) => day, speakerName: (author: KeptMessage['author']) => author?.name ?? 'Withdrawn' };

test('a diary takes the words and the pictures of its author alone', () => {
    const kept = keepFor('diary', [message(1, false, { images: [picture] }), message(2, true), message(3, false)], { id: 5, membersOnly: true });

    expect(kept.messages.map((one) => one.body)).toEqual(['words 2']);
    expect(kept.attachments).toEqual([]);
    expect(kept).toMatchObject({ leftOut: 2, fromId: 2, toId: 2 });
});

test('a topic takes everybody’s, from the first to the last', () => {
    const kept = keepFor('topic', [message(1, false, { images: [picture] }), message(2, true)], { id: 5, membersOnly: true });

    expect(kept.messages.map((one) => one.body)).toEqual(['words 1', 'words 2']);
    expect(kept.attachments.map((one) => one.url)).toEqual(['/file/9']);
    expect(kept).toMatchObject({ leftOut: 0, fromId: 1, toId: 2 });
});

test('a sticker or a poll alone is nothing to keep, a picture is', () => {
    expect(keepable(message(1, true, { sticker: 'round' }))).toBe(false);
    expect(keepable(message(1, true, { body: '' }))).toBe(false);
    expect(keepable(message(1, true, { body: '', images: [picture] }))).toBe(true);
});

test('names a speaker once for a run, and again on another day', () => {
    expect(bodyOf([said(hana, 'a'), said(hana, 'b'), said(ken, 'c'), said(ken, 'd', '2027-01-04T10:00:00+09:00')], how)).toBe(
        '2027-01-03\n\n**Hana**\na\nb\n\n**Ken\\***\nc\n\n2027-01-04\n\n**Ken\\***\nd',
    );
    expect(bodyOf([said(hana, '*a*'), said(hana, 'b')], { ...how, format: 'plain', named: false, today: '2027-01-03' })).toBe('*a*\n\nb');
});

test('two who have withdrawn are not made one', () => {
    expect(bodyOf([said(null, 'I will pay'), said(null, 'I will not')], { ...how, today: '2027-01-03' })).toBe('**Withdrawn**\nI will pay\n\n**Withdrawn**\nI will not');
});

test('files of one name stand each for itself', () => {
    const file = (key: string, name: string) => ({ key, name, url: `/${key}`, thumbnailUrl: null });

    expect(named([file('a', 'plan.txt'), file('b', 'plan.txt'), file('c', 'README'), file('d', 'README')], String).map((one) => one.name)).toEqual(['plan.txt', 'plan (2).txt', 'README', 'README (2)']);
});

test('what was typed as text stays text', () => {
    expect(asMarkdown('# 1\n- 2\n1. 3\n*4* <b> &amp; `5`\n===\nhttps://e.com/a_b_c を')).toBe('\\# 1\n\\- 2\n1\\. 3\n\\*4\\* &lt;b&gt; &amp;amp; \\`5\\`\n\\===\nhttps://e.com/a_b_c を');
});
