import assert from 'node:assert/strict';
import { test } from 'node:test';
import { type Answer, type Hands, type Progress, runImport, RunStopped } from './run.ts';
import type { Conversation, SourceMessage } from './types.ts';

/** Keeps what it is sent, as TalkImportsController does; `refuse` answers in its place. */
function site(refuse: (path: string, call: number) => Answer | null = () => null) {
    const held = new Map<string, { body: string; files: Set<number> }>();
    const order: string[] = [];
    const paths: string[] = [];
    const put = ({ key, body }: { key: string; body: string }) => {
        const fresh = !held.has(key);
        if (fresh) {
            held.set(key, { body, files: new Set() });
            order.push(key);
        }

        return fresh;
    };
    const send: Hands['send'] = async (path, body) => {
        paths.push(path.replace('/7/', ''));
        const refused = refuse(path, paths.length);
        if (refused) {
            return refused;
        }
        if (body instanceof FormData) {
            const message = JSON.parse(String(body.get('message')));
            put(message);
            held.get(message.key)!.files.add(Number(body.get('number')));

            return { status: 200, body: { added: true } };
        }
        const { messages } = body as { messages: { key: string; body: string; count: number }[] };
        if (path.endsWith('/missing')) {
            return { status: 200, body: messages.map(({ key, count }) => Array.from({ length: count }, (_, n) => n + 1).filter((n) => !held.get(key)?.files.has(n))) };
        }

        return { status: 200, body: { added: messages.filter(put).length } };
    };

    return { held, order, paths, send };
}

const hands = (send: Hands['send'], more: Partial<Hands> = {}): Hands => ({
    send,
    ready: (file, name) => Promise.resolve(new File([file], name)),
    maxBytes: 100,
    tooLarge: 'too large',
    lost: (name) => `[lost ${name}]`,
    stopped: () => false,
    wait: () => Promise.resolve(),
    ...more,
});
const picture = (name: string, bytes = 1) => ({ name, size: bytes, read: () => Promise.resolve(new Blob(['x'.repeat(bytes)])) });
const said = (key: string, body: string, files: SourceMessage['files'] = []): SourceMessage => ({ key, at: '2026-04-04T09:05:00', author: { key: 'a', name: '花子' }, body, files });
const talk = (...messages: SourceMessage[]): Conversation => ({ source: 'line', key: 'k', name: 'n', reach: 'open', messages, left: {} });

test('in order, a message without words among the others, and again without sending a file twice', async () => {
    const { order, held, paths, send } = site();
    const conversation = talk(said('1', 'a', [picture('1.png')]), said('2', '', [picture('2.png'), picture('3.png')]), said('3', 'c'), said('4', 'd'));
    let last: Progress | undefined;
    const outcome = await runImport(7, conversation, hands(send), (done) => (last = done));
    assert.deepEqual(outcome, { added: { messages: 4, files: 3 }, failed: [] });
    assert.deepEqual(last, { messages: 4, files: 3 });
    assert.deepEqual(order, ['1', '2', '3', '4']);
    assert.deepEqual([...held.get('2')!.files], [1, 2]);

    paths.length = 0;
    assert.deepEqual(await runImport(7, conversation, hands(send), (done) => (last = done)), { added: { messages: 0, files: 0 }, failed: [] });
    assert.deepEqual(last, { messages: 4, files: 3 });
    assert.equal(paths.includes('files'), false);
});

test('a message whose only file is refused says so in its place', async () => {
    const { held, send } = site((path) => (path.endsWith('/files') ? { status: 422, body: { errors: { file: ['no'] } } } : null));
    const outcome = await runImport(7, talk(said('1', '', [picture('a.png')]), said('2', '', [picture('b.mov', 101)]), said('3', 'c')), hands(send), () => {});
    assert.deepEqual([...held].map(([key, { body }]) => [key, body]), [['1', '[lost a.png]'], ['2', '[lost b.mov]'], ['3', 'c']]);
    assert.deepEqual(outcome.failed.map(({ name, why }) => [name, why]), [['a.png', 'no'], ['b.mov', 'too large']]);
});

test('many messages go in several requests, and one too long in parts', async () => {
    const { order, held, paths, send } = site();
    await runImport(7, talk(...Array.from({ length: 450 }, (_, n) => said(`${n}`, 'x')), said('long', '😀'.repeat(16001))), hands(send), () => {});
    assert.equal(order.length, 452);
    assert.equal(paths.length, 3);
    assert.equal(held.get('long\npart 2')!.body, '😀');
});

test('a server out of breath is asked again; one that refuses, or a press of stop, ends it', async () => {
    const tired = site((_path, call) => (call < 3 ? { status: call === 1 ? null : 503, body: null } : null));
    assert.equal((await runImport(7, talk(said('1', 'a')), hands(tired.send), () => {})).added.messages, 1);

    const refusing = site(() => ({ status: 419, body: { message: 'expired' } }));
    await assert.rejects(runImport(7, talk(said('1', 'a')), hands(refusing.send), () => {}), (error) => error instanceof RunStopped && error.status === 419);
    assert.equal(refusing.paths.length, 1);

    const { paths, send } = site();
    await assert.rejects(runImport(7, talk(said('1', 'a')), hands(send, { stopped: () => true }), () => {}));
    assert.equal(paths.length, 0);
});
