import assert from 'node:assert/strict';
import { test } from 'node:test';
import { wipeOnPageCache } from './page-cache-wipe.ts';

function transition(type: 'pageshow' | 'pagehide', persisted: boolean): Event {
    return Object.assign(new Event(type), { persisted });
}

test('a document going into or coming out of the back/forward cache is wiped', () => {
    const target = new EventTarget();
    let wiped = 0;
    wipeOnPageCache(target, () => wiped++);

    target.dispatchEvent(transition('pagehide', true));
    target.dispatchEvent(transition('pageshow', true));

    assert.equal(wiped, 2);
});

test('an ordinary load or unload is left alone', () => {
    const target = new EventTarget();
    let wiped = 0;
    wipeOnPageCache(target, () => wiped++);

    target.dispatchEvent(transition('pageshow', false));
    target.dispatchEvent(transition('pagehide', false));

    assert.equal(wiped, 0);
});

test('the returned function stops listening', () => {
    const target = new EventTarget();
    let wiped = 0;
    wipeOnPageCache(target, () => wiped++)();

    target.dispatchEvent(transition('pageshow', true));

    assert.equal(wiped, 0);
});
