import assert from 'node:assert/strict';
import { test } from 'node:test';
import { STRETCH, type Stretch, stretchesOf } from './stretches.ts';
import type { ChatStreamRow } from './types.ts';

const rows = (from: number, to: number): ChatStreamRow[] =>
    Array.from({ length: to - from }, (_, at) => ({ id: from + at, createdAt: '2026-12-01T00:00:00Z', cursor: String(from + at) }));

const sizes = (stretches: Stretch<ChatStreamRow>[]) => stretches.map((stretch) => stretch.messages.length);

test('no message is lost, and each part knows the message above it', () => {
    const messages = rows(1, 2 * STRETCH + 8);
    const stretches = stretchesOf(messages);

    assert.deepEqual(stretches.flatMap((stretch) => stretch.messages), messages);
    assert.deepEqual(sizes(stretches), [7, STRETCH, STRETCH]);
    assert.deepEqual(stretches.map((stretch) => stretch.before?.id), [undefined, 7, 7 + STRETCH]);
    assert.equal(new Set(stretches.map((stretch) => stretch.key)).size, 3);
});

test('a page loaded above is a part of its own, and only the part under it hears of it', () => {
    const newest = rows(200, 200 + 2 * STRETCH);
    const first = stretchesOf(newest);
    const second = stretchesOf([...rows(200 - STRETCH, 200), ...newest], first);

    assert.deepEqual(sizes(second), [STRETCH, STRETCH, STRETCH]);
    assert.deepEqual(second.slice(1).map((stretch) => stretch.key), first.map((stretch) => stretch.key));
    assert.equal(second[2], first[1]);
    assert.notEqual(second[1], first[0]);
});

test('what is said fills the last part, then opens the next', () => {
    const messages = rows(1, STRETCH - 1);
    const first = stretchesOf(messages);
    const second = stretchesOf([...messages, ...rows(STRETCH - 1, STRETCH)], first);
    assert.deepEqual(sizes(second), [STRETCH - 1]);
    assert.equal(second[0]!.key, first[0]!.key);

    const third = stretchesOf([...messages, ...rows(STRETCH - 1, STRETCH + 3)], second);
    assert.deepEqual(sizes(third), [STRETCH, 2]);
    assert.equal(third[0]!.key, first[0]!.key);
});

test('a message out of the order of ids stays between its neighbours', () => {
    const messages = rows(1, 2 * STRETCH + 1);
    const first = stretchesOf(messages);
    const late = { id: 999, createdAt: '2026-12-01T00:00:00Z', cursor: '999' };
    const second = stretchesOf([...messages.slice(0, 9), late, ...messages.slice(9)], first);

    assert.deepEqual(sizes(second), [STRETCH + 1, STRETCH]);
    assert.equal(second[1], first[1]);
});

test('a changed or deleted message changes its own part alone', () => {
    const messages = rows(1, 3 * STRETCH + 1);
    const first = stretchesOf(messages);
    const changed = stretchesOf(messages.map((message) => (message.id === STRETCH + 9 ? { ...message } : message)), first);
    assert.deepEqual(changed.map((stretch, at) => stretch === first[at]), [true, false, true]);

    const without = stretchesOf(messages.filter((message) => message.id !== STRETCH + 1), first);
    assert.deepEqual(sizes(without), [STRETCH, STRETCH - 1, STRETCH]);
    assert.deepEqual(without.map((stretch) => stretch.key), first.map((stretch) => stretch.key));
});

test('another window of the talk shares nothing with the last', () => {
    const second = stretchesOf(rows(500, 500 + STRETCH), stretchesOf(rows(1, 101)));

    assert.deepEqual(sizes(second), [STRETCH]);
    assert.equal(stretchesOf([]).length, 0);
});
