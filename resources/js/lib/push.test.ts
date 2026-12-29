import assert from 'node:assert/strict';
import { test } from 'node:test';
import { madeWithOtherKey, pushToOffer, reconcileOutcome, shouldReconcile, subscribeThisDevice, urlBase64ToUint8Array } from './push.ts';

// A real base64url VAPID public key — an uncompressed P-256 point — carrying both `-` and `_` and
// one `=` of padding.
const VAPID = 'BO5SA4Xiyb-wPdT3EWpWvOGRjrvEucN9EtkwksRsS_nlZMAdk6YS5eMi4ITeOzfWHAIcwhjyC2kf4B9AS9UlFa8';

test('a VAPID public key decodes to a 65-byte uncompressed point', () => {
    const bytes = urlBase64ToUint8Array(VAPID);
    assert.equal(bytes.length, 65);
    assert.equal(bytes[0], 0x04);
});

test('base64url characters map to their base64 equivalents', () => {
    // `-` -> `+` and `_` -> `/`; decoding the two forms must land on the same bytes.
    const canonical = VAPID.replace(/-/g, '+').replace(/_/g, '/');
    assert.deepEqual(urlBase64ToUint8Array(VAPID), urlBase64ToUint8Array(canonical));
});

test('padding is inferred, so a padding-less string decodes', () => {
    // "Ma" is 2 base64 chars (one byte) and would need "==" to be canonical base64.
    assert.deepEqual([...urlBase64ToUint8Array('Ma')], [...urlBase64ToUint8Array('Ma==')]);
    assert.equal(urlBase64ToUint8Array('Ma').length, 1);
});

test('a subscription is stale only when its reported key is another one', () => {
    const current = urlBase64ToUint8Array(VAPID);
    const other = current.slice();
    other[64] = (other[64] ?? 0) ^ 1;
    assert.equal(madeWithOtherKey(current.buffer, VAPID), false);
    assert.equal(madeWithOtherKey(other.buffer, VAPID), true);
    assert.equal(madeWithOtherKey(current.slice(0, 64).buffer, VAPID), true);
    assert.equal(madeWithOtherKey(null, VAPID), false);
    assert.equal(madeWithOtherKey(undefined, VAPID), false);
});

// shouldReconcile gates the store POST, where a per-load POST would 429 and unsubscribe the
// member's own device.
const TTL = 12 * 60 * 60 * 1000;
const NOW = 1_700_000_000_000;
const MARKER = { endpoint: 'https://push.example/abc', memberId: 7, login: 'a', at: NOW };

test('skip: a confirmed same-member binding within the TTL does not POST', () => {
    assert.equal(shouldReconcile(MARKER, MARKER.endpoint, MARKER.memberId, 'a', NOW + 1_000, TTL), false);
});

test('POST: no marker (first reconcile on this device)', () => {
    assert.equal(shouldReconcile(null, MARKER.endpoint, MARKER.memberId, 'a', NOW, TTL), true);
});

test('POST: the member differs (account switch reclaims the row)', () => {
    assert.equal(shouldReconcile(MARKER, MARKER.endpoint, 8, 'a', NOW, TTL), true);
});

test('POST: the sign-in differs, or the marker predates sign-ins', () => {
    assert.equal(shouldReconcile(MARKER, MARKER.endpoint, MARKER.memberId, 'b', NOW, TTL), true);
    const old = { endpoint: MARKER.endpoint, memberId: MARKER.memberId, at: MARKER.at };
    assert.equal(shouldReconcile(old, MARKER.endpoint, MARKER.memberId, 'a', NOW, TTL), true);
});

test('POST: the endpoint differs (a new subscription on this device)', () => {
    assert.equal(shouldReconcile(MARKER, 'https://push.example/xyz', MARKER.memberId, 'a', NOW, TTL), true);
});

test('POST: the marker is older than the TTL (a cap-pruned row self-heals)', () => {
    assert.equal(shouldReconcile(MARKER, MARKER.endpoint, MARKER.memberId, 'a', NOW + TTL + 1, TTL), true);
});

// A 2xx always confirms, whatever the marker knows.
test('confirm: any 2xx is the rebind stored, foreign or not', () => {
    for (const status of [200, 201, 204]) {
        assert.equal(reconcileOutcome(status, false), 'confirm');
        assert.equal(reconcileOutcome(status, true), 'confirm');
    }
});

// Our own / ownership-unknown subscription: a transient status is kept, only a definitive refusal sheds.
test('keep: a transient status on our own subscription is never an unsubscribe', () => {
    for (const status of [408, 425, 429, 500, 502, 503, 504]) {
        assert.equal(reconcileOutcome(status, false), 'keep');
    }
});

test('unsubscribe: a definitive 4xx (auth/CSRF/validation/gone) refuses the rebind', () => {
    for (const status of [400, 401, 403, 404, 419, 422]) {
        assert.equal(reconcileOutcome(status, false), 'unsubscribe');
    }
});

test('keep: a page drawn for another member than the one signed in now leaves the subscription to theirs', () => {
    assert.equal(reconcileOutcome(409, true), 'keep');
    assert.equal(reconcileOutcome(409, false), 'keep');
});

// Known-foreign (marker: same endpoint, different member): ANY non-2xx sheds it, including transient —
// keeping it would leak the prior member's pushes, and the retry is not time-bounded.
test('unsubscribe: a known-foreign subscription is shed on any other non-2xx, transient included', () => {
    for (const status of [408, 425, 429, 500, 503, 400, 401, 403, 404, 419, 422]) {
        assert.equal(reconcileOutcome(status, true), 'unsubscribe');
    }
});

test('a device that was allowed push but failed to subscribe is offered it again until it succeeds', async () => {
    const stored = new Map<string, string>();
    let failing = true;
    let permission = 'default';
    const registration = {
        pushManager: {
            getSubscription: async () => null,
            subscribe: async () => {
                if (failing) {
                    throw new Error('no connection');
                }
                return { toJSON: () => ({ endpoint: 'https://push.example/1', keys: {} }), unsubscribe: async () => true };
            },
        },
    };
    const requestPermission = async () => (permission = 'granted');
    const fakes: Record<string, unknown> = {
        window: { localStorage: { getItem: (key: string) => stored.get(key) ?? null, setItem: (key: string, value: string) => stored.set(key, value), removeItem: (key: string) => stored.delete(key) }, PushManager: {}, Notification: {} },
        navigator: { serviceWorker: { register: async () => registration, ready: Promise.resolve(registration) } },
        Notification: { get permission() { return permission; }, requestPermission },
        document: { cookie: '', querySelector: () => null },
        fetch: async () => ({ ok: true, status: 201 }),
    };
    const kept = Object.keys(fakes).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)] as const);
    for (const [name, value] of Object.entries(fakes)) {
        Object.defineProperty(globalThis, name, { value, configurable: true });
    }
    try {
        assert.equal(pushToOffer(), true);
        assert.equal(await subscribeThisDevice(VAPID), 'error');
        assert.equal(pushToOffer(), true);

        failing = false;
        assert.equal(await subscribeThisDevice(VAPID), 'subscribed');
        assert.equal(pushToOffer(), false);
    } finally {
        for (const [name, descriptor] of kept) {
            if (descriptor) {
                Object.defineProperty(globalThis, name, descriptor);
            } else {
                Reflect.deleteProperty(globalThis, name);
            }
        }
    }
});
