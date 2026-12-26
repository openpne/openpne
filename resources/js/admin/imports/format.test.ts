import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { entriesOf } from './archive.ts';
import { check, problemsText, readImport } from './format.ts';
import type { Reading } from './types.ts';

const NOW = Date.parse('2026-12-26T00:00:00Z');
const HEAD = { type: 'import', version: 1, source: 'Chat' };
const BASE = [
    { type: 'group', id: 'g', name: '花見の会' },
    { type: 'person', id: 'p', name: '花子' },
];
const said = (id: string, more: object = {}) => ({ type: 'message', id, group: 'g', person: 'p', at: '2026-04-04T09:05:00', text: id, ...more });
const lines = (...rows: unknown[]) => rows.map((row) => (typeof row === 'string' ? row : JSON.stringify(row))).join('\n');
const files = (...paths: string[]) => new Map(paths.map((path) => [path, { path, size: 1, read: () => Promise.resolve(new Blob(['x'])) }]));

function good(text: string, beside = files()): Reading {
    const { reading, problems } = check(text, beside, NOW);
    assert.deepEqual(problems, []);

    return reading!;
}
const faults = (text: string, beside = files()) => check(text, beside, NOW).problems.map(({ line, text }) => `${line}: ${text}`);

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

test('topics, their comments, then messages, each by time and else as they stand; lines may refer ahead', () => {
    const { source, groups } = good(
        lines(
            HEAD,
            { type: 'comment', id: 'c', topic: 't', person: 'p', at: '2026-04-05T00:00:00', text: 'c' },
            said('3', { at: '2026-04-04T09:06', reply_to: '1' }),
            said('1'),
            said('2'),
            '',
            { type: 'topic', id: 't', group: 'g', person: 'p', at: '2026-04-06T00:00:00', title: 'T' },
            ...BASE,
            { type: 'group', id: 'empty', name: 'x' },
        ),
    );
    assert.equal(source, 'Chat');
    assert.deepEqual(groups.map(({ id, posts }) => [id, posts.map(({ kind, id }) => `${kind} ${id}`)]), [['g', ['topic t', 'comment c', 'message 1', 'message 2', 'message 3']]]);
    assert.deepEqual(groups[0]!.posts[4], { kind: 'message', id: '3', at: '2026-04-04T09:06', person: { id: 'p', name: '花子' }, text: '3', replyTo: '1', files: [] });
});

test('times are put in order by the instant, whatever their offsets', () => {
    const { groups } = good(lines(HEAD, ...BASE, said('late', { at: '2026-04-04T09:05:00+09:00' }), said('early', { at: '2026-04-04T00:04:00Z' })));
    assert.deepEqual(groups[0]!.posts.map(({ id }) => id), ['early', 'late']);
});

test('every fault is told, by its line', () => {
    assert.deepEqual(
        faults(
            lines(
                HEAD,
                ...BASE,
                said('1', { replyTo: '0' }),
                said('1'),
                said('2', { group: 'x', person: 'y', reply_to: 'z' }),
                said('3', { at: '2026-02-30T09:05:00' }),
                said('4', { at: '2999-01-01T00:00:00' }),
                said('5', { text: ' ' }),
                said('6', { text: null }),
                '{"type":"message",',
                { type: 'post', id: '7' },
                { type: 'topic', id: 't', group: 'g', person: 'p', at: '2026-04-04T09:05:00', title: 'a\nb' },
                said('8', { files: ['files/a.png'] }),
                said('9', { text: 'あ'.repeat(16001) }),
                said(' 10'),
                { type: 'group', id: 'h', name: 'x'.repeat(65) },
            ),
        ),
        [
            '4: "replyTo" is not a field of "message", which has: type, id, group, person, at, text, reply_to, files.',
            '5: "id" "1" is used by the message on line 4 already. Each message of the file needs an id of its own.',
            '6: "person" is "y", and no line of type "person" has that id.',
            '6: "group" is "x", and no line of type "group" has that id.',
            '6: "reply_to" is "z", and no line of type "message" has that id.',
            '7: "at" is "2026-02-30T09:05:00", and has to be a time such as "2026-04-04T09:05:00+09:00", or "2026-04-04T09:05:00" where the time zone is not known.',
            '8: "at" is "2999-01-01T00:00:00", which is in the future.',
            '9: This message has neither "text" nor "files".',
            '10: "text" is null, and has to be a string. Leave the field out where there is nothing.',
            '11: This line is not a JSON object. Each line has to hold one whole object.',
            '12: "type" is "post", and has to be one of: import, group, person, message, topic, comment.',
            '13: "title" has to be a single line.',
            '14: "files" names "files/a.png", which is not among the files. Paths are taken from the folder the .jsonl file is in.',
            '15: "text" has 16001 characters, and can have 16000.',
            '16: "id" " 10" begins or ends with a space.',
            '17: "name" has 65 characters, and can have 64.',
        ],
    );
});

test('faults between lines: offsets on some, a reply to what came later or was said elsewhere', () => {
    assert.match(faults(lines(HEAD, ...BASE, said('1'), said('2', { at: '2026-04-04T09:05:00Z' })))[0]!, /^4: "at" has no offset from UTC here, and has one on line 5/);
    assert.match(faults(lines(HEAD, ...BASE, said('1', { reply_to: '2' }), said('2')))[0]!, /^4: "reply_to" is "2", a message that was not written before/);
    assert.match(faults(lines(HEAD, ...BASE, { type: 'group', id: 'h', name: 'h' }, said('1'), said('2', { group: 'h', reply_to: '1' })))[0]!, /^6: "reply_to" is "1", a message of another group/);
});

test('the first line says what the file is', () => {
    assert.match(faults(lines(...BASE, said('1')))[0]!, /^1: The first line has to be \{"type":"import","version":1/);
    assert.match(faults(lines({ ...HEAD, version: 2 }, ...BASE))[0]!, /^1: "version" is 2/);
    assert.match(faults('[\n  {"type": "import"}\n]')[0]!, /^1: This line is not a JSON object/);
    assert.deepEqual(faults(''), ['null: The file is empty.']);
});

test('a ZIP: files are found from the folder of the data, by either way of writing an accent, and one nobody names is told', async () => {
    const data = lines(HEAD, ...BASE, said('1', { files: ['./files/が.png'] }));
    const { reading, problems } = await readImport(await entriesOf([await zip('a.zip', { 'out/openpne-import.jsonl': `\uFEFF${data}`, 'out/files/か\u3099.png': 'picture', 'out/files/extra.png': 'x' })]), NOW);
    assert.deepEqual(problems, []);
    const [file] = reading!.groups[0]!.posts[0]!.files;
    assert.equal(await (await file!.read()).text(), 'picture');
    assert.deepEqual(reading!.unnamed, ['files/extra.png']);
});

test('what is no import file is told apart', async () => {
    const told = async (...files: File[]) => (await readImport(await entriesOf(files), NOW)).problems[0]!.text;
    assert.match(await told(new File(['x'], 'talk.txt')), /no \.jsonl file/);
    assert.match(await told(new File(['{}'], 'a.jsonl'), new File(['{}'], 'b.jsonl')), /more than one/);
    assert.match(await told(new File([new Uint8Array([0x82, 0xa0])], 'a.jsonl')), /not in UTF-8/);
    await assert.rejects(entriesOf([new File([(await (await zip('a.zip', { a: 'x' })).arrayBuffer()).slice(0, 60)], 'cut.zip')]));
});

test('the list for the AI says a fault that is on every line a few times, and leaves no other out', () => {
    const { problems } = check(lines(HEAD, ...BASE, ...Array.from({ length: 5000 }, (_, n) => said(`${n}`, { at: `2026/04/04 ${n}`, person: `x${n}` })), said('last', { mood: 'good' })), files(), NOW);
    const text = problemsText(problems).split('\n');
    assert.equal(text[0], 'OpenPNE could not import the file. There are 10001 problems:');
    assert.equal(text.length, 10);
    assert.ok(text.includes('- … and 4997 more like the last, to line 5003'));
    assert.match(text.at(-1)!, /^- line 5004: "mood" is not a field/);
});

test('the example in the instructions is one this reads', () => {
    const guide = readFileSync('docs/importing-from-another-service.md', 'utf8');
    const example = /```\n(\{"type":"import"[^]*?)\n```/.exec(guide)![1]!;
    assert.equal(good(example, files('files/IMG_0001.jpg', 'files/minutes.pdf')).groups[0]!.posts.length, 4);
});
