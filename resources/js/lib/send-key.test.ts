import './../components/compose/test-dom.ts';
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { installSendKey, SEND_KEY_HEADER, sendKeyComesBack } from './send-key.ts';

type Visit = { method: string; url: URL; headers: Record<string, string>; onSuccess?: (page: unknown) => unknown; onError?: (errors: unknown) => unknown };

function app() {
    const heard: Record<string, (event: never) => void> = {};
    installSendKey({ on: (type: string, listener: (event: never) => void) => ((heard[type] = listener), () => {}) } as never);

    return {
        send(address: string, own: Partial<Visit> = {}): Visit {
            const visit: Visit = { method: 'post', url: new URL(address, 'http://localhost'), headers: {}, ...own };
            heard.start!({ detail: { visit } } as never);

            return visit;
        },
        show: (url: string) => heard.navigate!({ detail: { page: { url } } } as never),
        updated: () => heard.location!({} as never),
    };
}
const keyOf = (visit: Visit) => visit.headers[SEND_KEY_HEADER];

beforeEach(() => window.sessionStorage.clear());

test('a form keeps its key until it is answered', () => {
    const site = app();
    const lost = site.send('/diary/create');
    assert.match(keyOf(lost)!, /^[0-9a-f]{32}$/);

    let told = 0;
    const again = site.send('/diary/create', { onSuccess: () => (told += 1) });
    assert.equal(keyOf(again), keyOf(lost));
    again.onSuccess!({});
    assert.equal(told, 1);
    assert.notEqual(keyOf(site.send('/diary/create')), keyOf(lost));
});

test('a refusal is an answer, and another address has a key of its own', () => {
    const site = app();
    const refused = site.send('/diary/1/comment/create');
    refused.onError!({ body: 'x' });
    const next = site.send('/diary/1/comment/create');
    assert.notEqual(keyOf(next), keyOf(refused));
    assert.notEqual(keyOf(site.send('/diary/2/comment/create')), keyOf(next));
    assert.equal(keyOf(site.send('/diary/create', { method: 'get' })), undefined);
});

test('after a reload the key counts only where the text came back', () => {
    const lost = keyOf(app().send('/todo'));
    assert.notEqual(keyOf(app().send('/todo')), lost);
});

test('the key outlasts a reload, but not another page or an answer that loads the page anew', () => {
    const before = app();
    before.show('/diary/1');
    const lost = keyOf(before.send('/diary/1/comment/create'));

    const reloaded = app();
    reloaded.show('/diary/1');
    sendKeyComesBack('/diary/1/comment/create?quoted');
    assert.equal(keyOf(reloaded.send('/diary/1/comment/create')), lost);
    reloaded.show('/diary/1?page=2#c');
    assert.equal(keyOf(reloaded.send('/diary/1/comment/create')), lost);
    reloaded.show('/diary');
    const other = keyOf(reloaded.send('/diary/1/comment/create'));
    assert.notEqual(other, lost);
    reloaded.updated();
    assert.notEqual(keyOf(reloaded.send('/diary/1/comment/create')), other);
});
