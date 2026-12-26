import assert from 'node:assert/strict';
import { test } from 'node:test';
import { type Answer, type Hands, type Progress, runImport, RunStopped } from './run.ts';
import type { Post, SourceGroup } from './types.ts';

/** Keeps what it is sent, as ImportsController does; `refuse` answers in its place. */
function site(refuse: (path: string, call: number) => Answer | null = () => null) {
    const held = new Map<string, { text: string; files: Set<number> }>();
    const order: string[] = [];
    const paths: string[] = [];
    const put = ({ kind, id, text }: { kind: string; id: string; text: string }) => {
        const key = `${kind} ${id}`;
        const fresh = !held.has(key);
        if (fresh) {
            held.set(key, { text, files: new Set() });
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
            const post = JSON.parse(String(body.get('post')));
            put(post);
            held.get(`${post.kind} ${post.id}`)!.files.add(Number(body.get('number')));

            return { status: 200, body: { added: true } };
        }
        const { posts } = body as { posts: { kind: string; id: string; text: string; count: number }[] };
        if (path.endsWith('/missing')) {
            return { status: 200, body: posts.map(({ kind, id, count }) => Array.from({ length: count }, (_, n) => n + 1).filter((n) => !held.get(`${kind} ${id}`)?.files.has(n))) };
        }

        return { status: 200, body: { added: posts.filter(put).length } };
    };

    return { held, order, paths, send };
}

const hands = (send: Hands['send'], more: Partial<Hands> = {}): Hands => ({
    send,
    ready: (file, name) => Promise.resolve(new File([file], name)),
    maxBytes: 100,
    tooLarge: 'too large',
    unreadable: 'unreadable',
    lost: (name) => `[lost ${name}]`,
    stopped: () => false,
    wait: () => Promise.resolve(),
    ...more,
});
const picture = (name: string, bytes = 1) => ({ name, size: bytes, read: () => Promise.resolve(new Blob(['x'.repeat(bytes)])) });
const said = (id: string, text: string, files: Post['files'] = []): Post => ({ kind: 'message', id, at: '2026-04-04T09:05:00', person: { id: 'a', name: '花子' }, text, files });
const group = (...posts: Post[]): SourceGroup => ({ id: 'k', name: 'n', posts });

test('in order, one without words among the others, and again without sending a file twice', async () => {
    const { order, held, paths, send } = site();
    const all = group(said('1', 'a', [picture('1.png')]), said('2', '', [picture('2.png'), picture('3.png')]), said('3', 'c'), said('4', 'd'));
    let last: Progress | undefined;
    const outcome = await runImport(7, all, hands(send), (done) => (last = done));
    assert.deepEqual(outcome, { added: { posts: 4, files: 3 }, failed: [] });
    assert.deepEqual(last, { posts: 4, files: 3 });
    assert.deepEqual(order, ['message 1', 'message 2', 'message 3', 'message 4']);
    assert.deepEqual([...held.get('message 2')!.files], [1, 2]);

    paths.length = 0;
    assert.deepEqual(await runImport(7, all, hands(send), (done) => (last = done)), { added: { posts: 0, files: 0 }, failed: [] });
    assert.deepEqual(last, { posts: 4, files: 3 });
    assert.equal(paths.includes('files'), false);
});

test('a message whose only file is refused says so in its place', async () => {
    const { held, send } = site((path) => (path.endsWith('/files') ? { status: 422, body: { errors: { file: ['no'] } } } : null));
    const outcome = await runImport(7, group(said('1', '', [picture('a.png')]), said('2', '', [picture('b.mov', 101)]), said('3', 'c')), hands(send), () => {});
    assert.deepEqual([...held].map(([key, { text }]) => [key, text]), [['message 1', '[lost a.png]'], ['message 2', '[lost b.mov]'], ['message 3', 'c']]);
    assert.deepEqual(outcome.failed.map(({ name, why }) => [name, why]), [['a.png', 'no'], ['b.mov', 'too large']]);
});

test('many posts go in several requests; a topic without words is one of them, for its title', async () => {
    const { order, paths, send } = site();
    await runImport(7, group({ ...said('t', '', [picture('t.png')]), kind: 'topic', title: 'T' }, ...Array.from({ length: 450 }, (_, n) => said(`${n}`, 'x'))), hands(send), () => {});
    assert.equal(order.length, 451);
    assert.deepEqual(paths, ['posts', 'missing', 'files', 'posts', 'posts']);
});

test('a server out of breath is asked again; one that refuses, or a press of stop, ends it', async () => {
    const tired = site((_path, call) => (call < 3 ? { status: call === 1 ? null : 503, body: null } : null));
    assert.equal((await runImport(7, group(said('1', 'a')), hands(tired.send), () => {})).added.posts, 1);

    const refusing = site(() => ({ status: 419, body: { message: 'expired' } }));
    await assert.rejects(runImport(7, group(said('1', 'a')), hands(refusing.send), () => {}), (error) => error instanceof RunStopped && error.status === 419);
    assert.equal(refusing.paths.length, 1);

    const { paths, send } = site();
    await assert.rejects(runImport(7, group(said('1', 'a')), hands(send, { stopped: () => true }), () => {}));
    assert.equal(paths.length, 0);
});
