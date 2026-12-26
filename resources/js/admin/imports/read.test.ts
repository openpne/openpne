import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readExport } from './read.ts';
import type { Conversation } from './types.ts';

const file = (name: string, text: BlobPart) => new File([text], name);

/** A ZIP as another program writes it: a stored file, a deflated one, sizes in the list alone. */
async function zip(name: string, files: Record<string, string>): Promise<File> {
    const parts: BlobPart[] = [];
    const list: BlobPart[] = [];
    let at = 0;
    let listed = 0;
    for (const [n, [path, text]] of Object.entries(files).entries()) {
        const bytes = new TextEncoder().encode(text);
        const deflated = n % 2 === 1;
        const body = deflated ? new Uint8Array(await new Response(new Blob([bytes]).stream().pipeThrough(new CompressionStream('deflate-raw'))).arrayBuffer()) : bytes;
        const encoded = new TextEncoder().encode(path);
        const head = new DataView(new ArrayBuffer(30));
        head.setUint32(0, 0x04034b50, true);
        head.setUint16(26, encoded.length, true);
        const row = new DataView(new ArrayBuffer(46));
        row.setUint32(0, 0x02014b50, true);
        row.setUint16(8, 0x800, true);
        row.setUint16(10, deflated ? 8 : 0, true);
        row.setUint32(20, body.length, true);
        row.setUint32(24, bytes.length, true);
        row.setUint16(28, encoded.length, true);
        row.setUint32(42, at, true);
        parts.push(head.buffer, encoded, body);
        list.push(row.buffer, encoded);
        at += 30 + encoded.length + body.length;
        listed += 46 + encoded.length;
    }
    const end = new DataView(new ArrayBuffer(22));
    end.setUint32(0, 0x06054b50, true);
    end.setUint16(10, Object.keys(files).length, true);
    end.setUint32(12, listed, true);
    end.setUint32(16, at, true);

    return new File([...parts, ...list, end.buffer], name);
}

const lines = ({ messages }: Conversation) => messages.map(({ at, author, body }) => `${at} ${author.name}: ${body}`);

async function only(...files: File[]): Promise<Conversation> {
    const { conversations } = await readExport(files);
    assert.equal(conversations.length, 1);

    return conversations[0]!;
}

test('LINE on a phone: quotes, several lines, notices, pictures that are not there, the order within a minute', async () => {
    const talk = await only(
        file(
            '[LINE] 花見の会.txt',
            '\uFEFF[LINE] 花見の会のトーク履歴\r\n保存日時：2026/04/05 21:03\r\n\r\n2026/04/04(土)\r\n9:05\t花子\t"明日は\r\n\r\n10:30 に\r\n""東口""で"\r\n9:05\t太郎\t"はい"\r\n9:05\t太郎\t[写真]\r\n9:06\t次郎が参加しました。\r\n\r\n2026/04/05(日)\r\n午後1:02\t花子\tついた\r\n今どこ？\r\n',
        ),
    );
    assert.deepEqual([talk.source, talk.name, talk.reach], ['line', '花見の会', 'open']);
    assert.deepEqual(lines(talk), [
        '2026-04-04T09:05:00 花子: 明日は\n\n10:30 に\n"東口"で',
        '2026-04-04T09:05:01 太郎: "はい"',
        '2026-04-04T09:05:02 太郎: [写真]',
        '2026-04-05T13:02:00 花子: ついた\n今どこ？',
    ]);
    assert.deepEqual(talk.left, { pictures: 1, notices: 1 });
});

test('LINE on a computer: a name with a space is told by its repeating', async () => {
    const talk = await only(
        file('[LINE]町内会.txt', '2026.04.04 土曜日\n09:05 山田 太郎 おはよう ございます\n09:06 花子 はい\n09:07 山田 太郎 では\nあとで\n09:08 山田 太郎 スタンプ\n09:09 花子がメッセージの送信を取り消しました\n'),
    );
    assert.equal(talk.name, '町内会');
    assert.deepEqual(lines(talk), [
        '2026-04-04T09:05:00 山田 太郎: おはよう ございます',
        '2026-04-04T09:06:00 花子: はい',
        '2026-04-04T09:07:00 山田 太郎: では\nあとで',
        '2026-04-04T09:08:00 山田 太郎: スタンプ',
    ]);
});

test('LINE: a talk of two, in English, with the month first', async () => {
    const talk = await only(file('chat.txt', '[LINE] Chat history with Hanako\nSaved on: 04/05/2026, 21:03\n\nSat, 04/18/2026\n9:05 PM\tHanako\tHi\n'));
    assert.equal(talk.reach, 'direct');
    assert.deepEqual(lines(talk), ['2026-04-18T21:05:00 Hanako: Hi']);
});

test('LINE: what a later export says again has the same key, whatever the author is called by now', async () => {
    const text = (name: string, more = '') => `[LINE] 会のトーク履歴\n保存日時：2026/04/05 21:03\n\n2026/04/04(土)\n9:05\t${name}\tはい\n9:05\t${name}\tはい\n${more}`;
    const [first, later] = await Promise.all([only(file('a.txt', text('花子'))), only(file('b.txt', text('花子🌸', '9:06\t花子🌸\tでは\n')))]);
    assert.equal(new Set(later.messages.map(({ key }) => key)).size, 3);
    assert.deepEqual(first.messages.map(({ key }) => key), later.messages.slice(0, 2).map(({ key }) => key));
});

test('LINE: pictures picked beside the talk go to its end, an album in one message', async () => {
    const talk = await only(
        file('[LINE] 会.txt', '[LINE] 会のトーク履歴\n保存日時：2026/04/05 21:03\n\n2026/04/04(土)\n9:05\t花子\tはい\n'),
        file('LINE_ALBUM_花見_260404_10.jpg', 'x'),
        file('LINE_ALBUM_花見_260404_2.jpg', 'x'),
        file('IMG_1.png', 'x'),
    );
    assert.deepEqual(talk.messages.slice(1).map(({ body, files }) => [body, files.map(({ name }) => name)]), [
        ['', ['IMG_1.png']],
        ['アルバム「花見」', ['LINE_ALBUM_花見_260404_2.jpg', 'LINE_ALBUM_花見_260404_10.jpg']],
    ]);
});

const SLACK = {
    'users.json': JSON.stringify([
        { id: 'U1', name: 'hanako', profile: { display_name: '花子' } },
        { id: 'U2', name: 'taro', real_name: '太郎', profile: { display_name: '' } },
    ]),
    'channels.json': JSON.stringify([{ id: 'C1', name: 'general' }, { id: 'C3', name: 'empty' }]),
    'groups.json': JSON.stringify([{ id: 'G1', name: 'staff' }]),
    'dms.json': JSON.stringify([{ id: 'D1', members: ['U1', 'U2'] }]),
    'D1/2026-04-04.json': JSON.stringify([{ type: 'message', user: 'U1', text: 'secret', ts: '1775260800.000100' }]),
    'staff/2026-04-04.json': JSON.stringify([{ type: 'message', user: 'U1', text: 'ok', ts: '1775260800.000100' }]),
    'general/2026-04-05.json': JSON.stringify([{ type: 'message', user: 'U2', text: '返事', ts: '1775347200.000100', thread_ts: '1775260800.000200' }]),
    'general/2026-04-04.json': JSON.stringify([
        { type: 'message', subtype: 'channel_join', user: 'U2', text: '<@U2> has joined', ts: '1775260700.000100' },
        {
            type: 'message',
            user: 'U1',
            text: '<@U2> &lt;b&gt; :tada: :unknown: <https://example.com/a|資料> <https://example.com> <#C1|> <!here>',
            ts: '1775260800.000200',
            thread_ts: '1775260800.000200',
            reactions: [{ name: 'ok', count: 2 }],
        },
        { type: 'message', user: 'U1', text: '', ts: '1775260800.000300', files: [{ name: 'a.png', size: 3, url_private: 'https://files.slack.com/a.png?t=1' }, { mode: 'tombstone' }] },
        { type: 'message', subtype: 'bot_message', username: '天気', text: '晴れ', ts: '1775260801.000300' },
    ]),
};

test('Slack: marks, threads, files by address, and direct messages counted and left', async () => {
    const { conversations, directs } = await readExport([await zip('export.zip', SLACK)]);
    assert.equal(directs, 1);
    assert.deepEqual(conversations.map(({ name, reach }) => [name, reach]), [['general', 'open'], ['staff', 'private']]);
    const [general] = conversations;
    assert.deepEqual(lines(general!), [
        '2026-04-04T00:00:00.000Z 花子: @太郎 <b> 🎉 :unknown: 資料 ( https://example.com/a ) https://example.com #general @here',
        '2026-04-04T00:00:00.000Z 花子: [ファイル]',
        '2026-04-04T00:00:01.000Z 天気: 晴れ',
        '2026-04-05T00:00:00.000Z 太郎: 返事',
    ]);
    assert.equal(general!.messages[3]!.replyTo, general!.messages[0]!.key);
    assert.deepEqual(general!.messages[1]!.files, [{ name: 'a.png', size: 3, url: 'https://files.slack.com/a.png?t=1' }]);
    assert.deepEqual(general!.left, { notices: 1, reactions: 2 });
});

test('Slack: the same out of a folder', async () => {
    const files = Object.entries(SLACK).map(([path, text]) => Object.defineProperty(file(path.split('/').at(-1)!, text), 'webkitRelativePath', { value: `export/${path}` }));
    const { conversations } = await readExport(files);
    assert.deepEqual(conversations.map(({ messages }) => messages.length), [4, 1]);
});

const discord = (messages: object[]) => JSON.stringify({ guild: { id: '9', name: '町内' }, channel: { id: '7', type: 'GuildTextChat', name: '雑談' }, messages });
const said = (id: string, more: object = {}) => ({ id, type: 'Default', timestamp: '2026-04-04T09:05:01.123+09:00', content: `n${id}`, author: { id: '5', name: 'hanako', nickname: '花子' }, attachments: [], ...more });

test('Discord: files beside the JSON, links, replies, stickers, and a channel in two parts', async () => {
    const first = discord([
        said('1', { attachments: [{ url: 'talk.json_Files\\a%20b-1.png', fileName: 'a b.png', fileSizeBytes: 1 }, { url: 'talk.json_Files/gone.png', fileName: 'gone.png' }] }),
        said('2', { type: 'Reply', reference: { messageId: '1' }, content: '', stickers: [{ name: '桜' }] }),
        said('3', { type: 'GuildMemberJoin' }),
    ]);
    const second = discord([said('2'), said('4', { content: '', attachments: [{ url: 'https://cdn.discordapp.com/x/c.pdf?ex=1', fileName: 'c.pdf', fileSizeBytes: 9 }] })]);
    const talk = await only(await zip('discord.zip', { 'talk.json': first, 'talk.json_Files/a b-1.png': 'png', 'talk [part 2].json': second }));
    assert.deepEqual(talk.messages.map(({ key, body, replyTo, files }) => [key, body, replyTo, files.map(({ name }) => name)]), [
        ['1', 'n1\n[gone.png]', undefined, ['a b.png']],
        ['2', 'n2', undefined, []],
        ['4', '', undefined, ['c.pdf']],
    ]);
    const [picture] = talk.messages[0]!.files;
    assert.ok(picture && 'read' in picture);
    assert.equal(await (await picture.read()).text(), 'png');
    assert.equal(talk.messages[0]!.author.name, '花子');
});

test('WhatsApp: an iPhone, with its marks, notices and media', async () => {
    const text = [
        '[2026/04/04 9:05:07] 花見の会: \u200EMessages and calls are end-to-end encrypted.',
        '[2026/04/04 9:05:08] 花子: おはよう: 9:30 で',
        'いい？',
        '\u200E[2026/04/04 9:05:09] 太郎: \u200E<attached: 00000003-PHOTO-2026-04-04.jpg>',
        '\u200E[2026/04/04 9:05:10] 太郎: \u200Eimage omitted',
        '[2026/04/04 21:05:11] 太郎: ついた \u200E<This message was edited>',
    ].join('\r\n');
    const talk = await only(await zip('WhatsApp Chat - 花見の会.zip', { '_chat.txt': text, '00000003-PHOTO-2026-04-04.jpg': 'jpg' }));
    assert.equal(talk.name, '花見の会');
    assert.deepEqual(lines(talk), ['2026-04-04T09:05:08 花子: おはよう: 9:30 で\nいい？', '2026-04-04T09:05:09 太郎: ', '2026-04-04T09:05:10 太郎: image omitted', '2026-04-04T21:05:11 太郎: ついた']);
    assert.deepEqual(talk.messages[1]!.files.map(({ name }) => name), ['00000003-PHOTO-2026-04-04.jpg']);
    assert.deepEqual(talk.left, { pictures: 1, notices: 1 });
});

test('WhatsApp: Android, twelve hours, the order of day and month told by the file', async () => {
    const talk = await only(
        file('WhatsApp Chat with Walk.txt', '4/3/26, 12:05\u202FAM - Hanako created group "Walk"\n4/3/26, 12:06\u202FAM - Hanako: IMG-1.jpg (file attached)\n4/18/26, 9:05\u202FPM - +81 90 0000 0000: Hi\n'),
    );
    assert.equal(talk.name, 'Walk');
    assert.deepEqual(lines(talk), ['2026-04-03T00:06:00 Hanako: IMG-1.jpg (file attached)', '2026-04-18T21:05:00 +81 90 0000 0000: Hi']);
});

test('CSV: Japanese headings, Shift_JIS, several conversations, files by name', async () => {
    // 日時,名前,本文 / 花子,"は<newline>い"
    const sjis = new Uint8Array([
        0x93, 0xfa, 0x8e, 0x9e, 0x2c, 0x96, 0xbc, 0x91, 0x4f, 0x2c, 0x96, 0x7b, 0x95, 0xb6, 0x0d, 0x0a, 0x32, 0x30, 0x32, 0x36, 0x2f, 0x34, 0x2f, 0x34, 0x20, 0x39, 0x3a, 0x30, 0x35, 0x2c, 0x89, 0xd4, 0x8e,
        0x71, 0x2c, 0x22, 0x82, 0xcd, 0x0d, 0x0a, 0x82, 0xa2, 0x22, 0x0d, 0x0a,
    ]);
    const plain = await only(new File([sjis], 'BAND.csv'));
    assert.equal(plain.name, 'BAND');
    assert.deepEqual(lines(plain), ['2026-04-04T09:05:00 花子: は\nい']);

    const { conversations } = await readExport([
        file('all.csv', 'id,date,name,text,channel,reply_to,files\n2,2026-04-04T10:00:00+09:00,花子,later,A,1,a.jpg;b.jpg\n1,2026-04-04T09:00:00+09:00,太郎,first,A,,\n3,bad,太郎,x,A,,\n4,2026年4月4日 9時5分,太郎,b,B,,\n'),
        file('a.jpg', 'x'),
    ]);
    assert.deepEqual(conversations.map(({ name, messages, left }) => [name, messages.map(({ key, body, replyTo, files }) => [key, body, replyTo, files.length]), left]), [
        ['A', [['1', 'first', undefined, 0], ['2', 'later\n[b.jpg]', '1', 1]], { notices: 1, files: 1 }],
        ['B', [['4', 'b', undefined, 0]], {}],
    ]);
});

test('what is none of these is named, and a broken ZIP refused', async () => {
    assert.deepEqual((await readExport([file('memo.txt', 'これはメモ'), file('x.json', '{')])).unread, ['memo.txt', 'x.json']);
    const whole = await zip('a.zip', { 'a.txt': 'x' });
    await assert.rejects(readExport([new File([whole.slice(0, whole.size - 10)], 'a.zip')]));
});
