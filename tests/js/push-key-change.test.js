import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { afterEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { runInThisContext } from 'node:vm';
import { reconcileSubscription, urlBase64ToUint8Array } from '../../resources/js/lib/push.ts';

/** What a page load does with the browser's subscription, on Modern and on Classic alike. */
const KEY = 'BO5SA4Xiyb-wPdT3EWpWvOGRjrvEucN9EtkwksRsS_nlZMAdk6YS5eMi4ITeOzfWHAIcwhjyC2kf4B9AS9UlFa8';
const OTHER_KEY = KEY.replace(/8$/, '0');
const classic = readFileSync(fileURLToPath(new URL('../../public/js/push-reconcile.js', import.meta.url)), 'utf8');

let pageKey = KEY;
let pageLogin = 'login-a';

const surfaces = {
    modern: (key = KEY) => reconcileSubscription(7, pageLogin, key).catch(() => {}),
    classic: (key = KEY) => {
        pageKey = key;
        runInThisContext(classic);
    },
};

const GLOBALS = ['navigator', 'window', 'document', 'Notification', 'localStorage', 'sessionStorage', 'fetch'];
const saved = GLOBALS.map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]);

afterEach(() => {
    for (const [name, descriptor] of saved) {
        if (descriptor) {
            Object.defineProperty(globalThis, name, descriptor);
        } else {
            delete globalThis[name];
        }
    }
});

const storage = (map) => ({
    getItem: (key) => map.get(key) ?? null,
    setItem: (key, value) => map.set(key, value),
    removeItem: (key) => map.delete(key),
});

function browser({ madeWith, refuses = false }) {
    const state = { current: null, posted: [], calls: [], events: [], storage: new Map(), session: new Map() };
    const make = (endpoint, key) => ({
        endpoint,
        options: { applicationServerKey: key && urlBase64ToUint8Array(key).buffer },
        toJSON: () => ({ endpoint, keys: { p256dh: 'p', auth: 'a' } }),
        unsubscribe: async () => {
            state.calls.push('unsubscribe');
            state.current = null;
            return true;
        },
    });
    state.current = make('https://push.example/old', madeWith);
    const pushManager = {
        getSubscription: async () => state.current,
        subscribe: async ({ applicationServerKey }) => {
            state.calls.push('subscribe');
            assert.equal(state.current, null);
            assert.deepEqual([...applicationServerKey], [...urlBase64ToUint8Array(KEY)]);
            if (refuses) {
                throw new Error('refused');
            }
            return (state.current = make('https://push.example/new', KEY));
        },
    };
    const values = {
        navigator: { serviceWorker: { addEventListener() {}, getRegistration: async () => ({ pushManager }) } },
        Notification: { permission: 'granted' },
        document: {
            cookie: '',
            querySelector: (selector) => (selector.startsWith('script')
                ? { getAttribute: (name) => ({ 'data-push-member-id': '7', 'data-push-login': pageLogin, 'data-push-key': pageKey })[name] ?? null }
                : { getAttribute: () => 'csrf' }),
        },
        localStorage: storage(state.storage),
        sessionStorage: storage(state.session),
        fetch: async (url, { body }) => {
            state.posted.push([url, JSON.parse(body).endpoint]);
            return { ok: true, status: 201 };
        },
    };
    values.window = { ...values, PushManager: class {}, dispatchEvent: (event) => state.events.push(event.type) };
    for (const [name, value] of Object.entries(values)) {
        Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    }
    // The member's binding of the old endpoint was confirmed just now, which alone would skip the POST.
    state.storage.set('openpne-push-bound', JSON.stringify({ endpoint: 'https://push.example/old', memberId: 7, login: 'login-a', at: Date.now() }));

    return state;
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

for (const [name, load] of Object.entries(surfaces)) {
    test(`${name}: a subscription made with another key is replaced and stored`, async () => {
        const state = browser({ madeWith: OTHER_KEY });
        await load();
        await settle();
        assert.deepEqual(state.calls, ['unsubscribe', 'subscribe']);
        assert.deepEqual(state.posted, [['/push/subscriptions', 'https://push.example/new']]);
        assert.equal(JSON.parse(state.storage.get('openpne-push-bound')).endpoint, 'https://push.example/new');
    });

    test(`${name}: a subscription with the site's key, or one the browser does not report, is left alone`, async () => {
        for (const madeWith of [KEY, null]) {
            const state = browser({ madeWith });
            await load();
            await settle();
            assert.deepEqual([state.calls, state.posted], [[], []]);
        }
    });

    test(`${name}: a new sign-in registers the subscription again, once`, async () => {
        const state = browser({ madeWith: KEY });
        pageLogin = 'login-b';
        try {
            for (let page = 0; page < 2; page++) {
                await load();
                await settle();
            }
        } finally {
            pageLogin = 'login-a';
        }
        assert.deepEqual([state.calls, state.posted], [[], [['/push/subscriptions', 'https://push.example/old']]]);
    });

    test(`${name}: a page redrawn from history does not bring its earlier key back`, async () => {
        const state = browser({ madeWith: KEY });
        for (const key of [OTHER_KEY, KEY, OTHER_KEY]) {
            state.calls = [];
            // The first page predates the change, when the subscription matched it.
            state.current.options.applicationServerKey = urlBase64ToUint8Array(state.session.size === 0 ? OTHER_KEY : KEY).buffer;
            await load(key);
            await settle();
            assert.deepEqual(state.calls, []);
        }
    });

    test(`${name}: a refused replacement leaves the device unsubscribed, not claiming to receive`, async () => {
        const state = browser({ madeWith: OTHER_KEY, refuses: true });
        await load();
        await settle();
        assert.equal(state.current, null);
        assert.deepEqual(state.events, name === 'modern' ? ['openpne:push-replaced'] : []);
        assert.deepEqual(state.posted, []);
        assert.equal(state.storage.has('openpne-push-bound'), false);
    });
}
