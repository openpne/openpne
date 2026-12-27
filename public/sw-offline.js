// The part of the service worker that keeps the pages a member reads on their device, and what they write in talk
// until it is sent (docs/internals/offline.md). Loaded by sw.js only where the member chose so. The pages never open
// the database themselves: they ask here, by a message with a port, so that one place owns what is kept.

const DAY = 24 * 60 * 60 * 1000;
/** Not read again without the site having said, within this, that the member is still signed in. */
const READABLE_DAYS = 7;
/** Past this a message waits for its author's word: what it says may no longer hold. */
const SEND_UNASKED_MS = DAY;
/** An unsent message goes after this. Shorter than the site remembers a send key (GroupMessageSend::KEPT_DAYS). */
const KEEP_DAYS = 30;
const REFRESH_MS = 15 * 60 * 1000;
/** A page kept here is shown when the line is this slow; the page then catches up by itself. */
const SLOW_MS = 5000;
const SEND_TIMEOUT_MS = 30000;
const SEND_FILES_TIMEOUT_MS = 180000;
/** A server that keeps failing on one message must not hold back the others for good. */
const MOST_FAILURES = 5;
/** In a talk opened since the last refresh; the page itself loads older ones. */
const KEPT_MESSAGES = 100;
const MOST_GONE = 200;

const FILES = 'openpne-offline-files';
const PICTURES = 'openpne-offline-pictures';
const LIST = '/groups/mine';

// --- The database: `kept` (what is read), `outbox` (what is written), `drafts` (comments begun, by their page) ---

let opening = null;
function database() {
    opening ??= new Promise((resolve, reject) => {
        const request = indexedDB.open('openpne-offline', 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('kept');
            request.result.createObjectStore('outbox', { keyPath: 'key' });
            request.result.createObjectStore('drafts', { keyPath: 'at' });
        };
        request.onsuccess = () => {
            request.result.onclose = () => (opening = null);
            // A page deletes the database itself when this worker did not answer it (device.ts).
            request.result.onversionchange = () => {
                request.result.close();
                opening = null;
            };
            resolve(request.result);
        };
        request.onerror = () => reject(request.error);
    }).catch((error) => {
        opening = null;
        throw error;
    });
    return opening;
}

/** Runs `work` in one transaction and answers what the request it returns brought, once it is written. */
async function store(name, mode, work) {
    const transaction = (await database()).transaction(name, mode);
    return new Promise((resolve, reject) => {
        const request = work(transaction.objectStore(name));
        transaction.oncomplete = () => resolve(request?.result);
        transaction.onabort = transaction.onerror = () => reject(transaction.error);
    });
}

const kept = (name) => store('kept', 'readonly', (rows) => rows.get(name));
const outbox = async () => (await store('outbox', 'readonly', (rows) => rows.getAll())).sort((a, b) => a.at - b.at || a.order - b.order);
const roomName = (id) => `room:${id}`;
const pageName = (url) => `page:${url.pathname}${url.search}`;
/** What a member reads. Settings, forms and searches are asked of the site or not shown at all. */
const READ_PAGES = /^\/($|home\/(issues|latest|\d{4}(\/\d+){0,2})$|dashboard$|notifications$|(diary\/)(\d+|list|listFriend)$|(topics|events|timeline|messages)(\/\d+)?$|calendar$|friend\/list$|member\/\d+$|groups\/(mine|recent|\d+(\/(topics|events|calendar|photos))?)$)/;
/** The posts of a whole year. The site has no stamp for it, so it is kept only for a member who opened it. */
const YEAR = /^\/home\/\d{4}$/;
const TAKES_AWAY = /\/(delete|update|edit|quit|unlink|bulk|withdrawn|deleteComplete|delete\w+Message|add|remove|drop|cancel|profile|profile-visibility|withdrawal|linkCardVisibility)(\/|$)/;
const WITHDRAWAL = '/member/config/withdrawal';
let withdrawingAt = 0;
/** After what the member does at once in a row, and after the page it leads to. */
const STALE_MS = 2000;
/** Pages the member opened, beyond those the site names. */
const KEPT_OPENED = 30;

/** Counts each emptying: what was asked of the site before one is not to be written after it. */
let emptied = 0;
/** Writes what the site answered to someone who asked at `since`, unless the device was emptied meanwhile. */
const keep = (since, work) =>
    store('kept', 'readwrite', (rows) => {
        if (emptied !== since) {
            throw new Error('emptied meanwhile');
        }
        return work(rows);
    });

async function forgetReading() {
    emptied++;
    await store('kept', 'readwrite', (rows) => void rows.clear());
    await caches.delete(PICTURES);
}

async function forgetAll() {
    await forgetReading();
    await store('outbox', 'readwrite', (rows) => void rows.clear());
    await store('drafts', 'readwrite', (rows) => void rows.clear());
    await caches.delete(FILES);
    await tell({ type: 'outbox-changed' });
}

/** Empties the device where it holds anything of another member: this one is not to find it here. */
async function forgetOthers(memberId) {
    const written = [...(await outbox()), ...(await store('drafts', 'readonly', (rows) => rows.getAll()))];
    if ([await kept('shell'), ...written].some((one) => one !== undefined && one.memberId !== memberId)) {
        await forgetAll();
    }
}

/**
 * Each page says who it was made for, on both looks: another member by now, or nobody, as the login ended
 * (KeepPageForDevice).
 */
async function meet(response) {
    const memberId = response.headers.get('X-Openpne-Member');
    if (memberId === null) {
        return;
    }
    if (memberId !== '0') {
        await forgetOthers(Number(memberId));
    } else if (Date.now() - withdrawingAt < 60_000) {
        await forgetAll();
    } else if ((await kept('shell')) !== undefined) {
        await forgetReading();
    }
}

async function tell(message) {
    for (const client of await self.clients.matchAll({ type: 'window', includeUncontrolled: true })) {
        client.postMessage(message);
    }
}

// --- Reading ---

self.addEventListener('fetch', (event) => {
    const { request } = event;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    if (request.method === 'POST' && (url.pathname === '/logout' || url.pathname === '/admin/logout')) {
        // First, so that signing out on a lost connection leaves nothing here either.
        event.respondWith(
            forgetAll()
                .catch(() => {})
                .then(() => fetch(request))
                .then((response) => {
                    // And again, for what was read until the site had heard of it.
                    event.waitUntil(forgetAll().catch(() => {}));
                    return response;
                }),
        );
        return;
    }
    if (request.method === 'DELETE' || (request.method === 'POST' && TAKES_AWAY.test(url.pathname))) {
        withdrawingAt = url.pathname === WITHDRAWAL ? Date.now() : withdrawingAt;
        event.respondWith(
            fetch(request).then((response) => {
                // A form of the Classic look is answered with a redirect that a worker cannot see into.
                if (response.ok || response.type === 'opaqueredirect') {
                    event.waitUntil(
                        meet(response)
                            .then(catchUp)
                            .catch(() => {}),
                    );
                }
                return response;
            }),
        );
        return;
    }
    if (request.method !== 'GET') {
        return;
    }
    if (url.pathname.startsWith('/build/')) {
        event.respondWith(fromCache(FILES, request));
    } else if (request.destination === 'image') {
        event.respondWith(fromCache(PICTURES, request));
    } else if (request.mode === 'navigate' || request.headers.has('X-Inertia')) {
        event.respondWith(page(event, url));
    }
});

// The browser itself then asks for a page being opened. A worker's own request for it does not say that it is one, and
// the admin panel lets nothing else in (StartSession::isPageNavigation).
self.addEventListener('activate', (event) => event.waitUntil(self.registration.navigationPreload?.enable()));

/** What the member took back, narrowed or left is to go from here at once, not at the next refresh in turn. */
let staleAt = 0;
async function catchUp() {
    staleAt = Date.now();
    const shell = await kept('shell');
    if (shell === undefined) {
        return;
    }
    // Marked first: one that fails now is made up for at the next chance.
    await store('kept', 'readwrite', (rows) => {
        rows.get('shell').onsuccess = ({ target: { result: now } }) => now !== undefined && rows.put({ ...now, finishedAt: undefined }, 'shell');
    });
    await new Promise((resolve) => setTimeout(resolve, STALE_MS));
    await refresh(shell.memberId, false);
}

async function fromCache(name, request) {
    // Not by caches.open, which would make an emptied cache anew.
    const held = await caches.match(request.url, { cacheName: name }).catch(() => undefined);
    return held ?? fetch(request);
}

async function page(event, url) {
    const { request } = event;
    const since = emptied;
    const answered = Promise.resolve(request.mode === 'navigate' ? event.preloadResponse : undefined)
        .then((response) => response ?? fetch(request))
        .then((response) => {
            if (response.type === 'error') {
                // What Firefox brings for a preload that got no answer.
                throw new TypeError('no answer');
            }
            const copy = response.clone();
            event.waitUntil(
                meet(response)
                    .then(() => learnFrom(copy, url, request, since))
                    .catch(() => {}),
            );
            return response;
        });
    // A part of a page is for a page that is open: the whole of a kept one in its place would show rows twice.
    if (request.headers.has('X-Inertia-Partial-Component')) {
        return answered;
    }
    const room = /^\/groups\/(\d+)\/talk$/.exec(url.pathname)?.[1];
    const asInertia = request.headers.has('X-Inertia');
    const slow = new Promise((resolve) => setTimeout(resolve, SLOW_MS));
    try {
        const response = await Promise.race([answered, slow]);
        if (response) {
            return response;
        }
    } catch {
        // No answer at all: whatever is kept is shown below.
    }
    const stored = await keptPage(url, room, asInertia).catch(() => null);
    if (stored !== null) {
        answered.catch(() => {});
        return stored;
    }
    return answered.catch(async (error) => {
        const missing = await missingPage(url, asInertia).catch(() => null);
        if (missing === null) {
            throw error;
        }
        return missing;
    });
}

/** What an ordinary page view says of what is kept: how it looks now, or that it is closed to the member. */
async function learnFrom(response, url, request, since) {
    const room = /^\/groups\/(\d+)\/talk$/.exec(url.pathname)?.[1];
    if (response.status === 404 || response.status === 403) {
        await store('kept', 'readwrite', (rows) => {
            rows.delete(pageName(url));
            if (room !== undefined) {
                rows.delete(roomName(room));
            }
        });
        return;
    }
    if (!response.ok || !READ_PAGES.test(url.pathname) || request.headers.has('X-Inertia-Partial-Component')) {
        return;
    }
    const text = await response.text();
    const page = response.headers.has('X-Inertia') ? text : PAGE_JSON.exec(text)?.[2];
    if (page === undefined) {
        // The Classic look, which cannot be kept and does not bring up to date what was kept of the other.
        await forgetReading();
        return;
    }
    await keepPage(JSON.parse(page), url, Date.now(), { since, opened: true });
}

/** Only what is the page's own: what every page carries is the shell's, and newer there. */
function ownProps(page) {
    const shared = new Set(page.sharedProps ?? []);
    return Object.fromEntries(Object.entries(page.props).filter(([name]) => !shared.has(name)));
}

/** The row of a page that was read at `at`. */
function rowOf(page, at, stamp) {
    const rest = Object.fromEntries(Object.entries(page).filter(([name]) => name !== 'props' && name !== 'sharedProps'));
    return { at, readAt: at, stamp, page: rest, props: ownProps(page) };
}

async function keepPage(page, url, at, { since, opened = false, stamp }) {
    const shell = await kept('shell');
    // Of a newer version of the site it waits for the refresh, which brings the files to draw it.
    if (shell === undefined || page.version !== shell.page.version || page.props.auth?.user?.id !== shell.memberId || !READ_PAGES.test(url.pathname)) {
        return null;
    }
    const held = rowOf(page, at, stamp);
    await keep(since, (rows) => {
        rows.get(pageName(url)).onsuccess = ({ target: { result } }) => {
            if (result === undefined || result.at <= at) {
                rows.put({ ...held, openedAt: opened ? at : result?.openedAt }, pageName(url));
            }
        };
    });
    return held;
}

/** The shell, while what is kept may still be read; null otherwise. */
async function readable() {
    const shell = await kept('shell');
    if (shell === undefined) {
        return null;
    }
    if (Date.now() - shell.confirmedAt > READABLE_DAYS * DAY) {
        await forgetReading();
        return null;
    }
    return shell;
}

/** The page the site would have sent, made of the shell and what is kept. */
async function keptPage(url, room, asInertia) {
    const shell = await readable();
    if (shell === null) {
        return null;
    }
    const held = await kept(room === undefined ? pageName(url) : roomName(room));
    // Of another version of the site than the files kept here, which could not draw it.
    if (held === undefined || (room === undefined && held.page.version !== shell.page.version)) {
        return null;
    }
    const page = room === undefined ? held.page : { component: 'group/talk/index' };
    return drawn(shell, page, { ...held.props, keptAt: new Date(held.at).toISOString() }, url, asInertia);
}

/** What every page carries, without what was said once. */
function sharedOf(shell) {
    const names = new Set(shell.page.sharedProps);
    return { ...Object.fromEntries(Object.entries(shell.page.props).filter(([name]) => names.has(name))), flash: { status: null, error: null }, errors: {}, passwordUnprepared: false, readOnly: false };
}

/** At the address of a page that is not kept, for a member whose pages may still be read here. */
async function missingPage(url, asInertia) {
    const shell = await readable();
    return shell === null ? null : drawn(shell, { component: 'offline/missing' }, {}, url, asInertia);
}

function drawn(shell, page, props, url, asInertia) {
    const { version, sharedProps } = shell.page;
    const made = { version, sharedProps, ...page, props: { ...sharedOf(shell), ...props }, url: url.pathname + url.search };
    if (asInertia) {
        return new Response(JSON.stringify(made), { headers: { 'Content-Type': 'application/json', 'X-Inertia': 'true', Vary: 'X-Inertia' } });
    }
    // "<" is what would end the script the page is written in.
    const json = JSON.stringify(made).replace(/</g, '\\u003c');
    return new Response(shell.before + json + shell.after, { headers: { 'Content-Type': 'text/html; charset=utf-8', ...shell.headers } });
}

/** The row of the list, brought up to what its talk was just seen to hold: also when its newest message was deleted. */
function rowAfter(row, messages) {
    const last = messages.at(-1);
    if (last !== undefined && last.createdAt === row.latest?.createdAt) {
        return { ...row, unread: 0 };
    }
    const latest = last === undefined || last.body === '' ? null : { body: last.body.replace(/\s+/g, ' ').slice(0, 200), authorName: last.author?.name ?? null, authorIsAi: last.author?.isAi ?? false, createdAt: last.createdAt };
    return { ...row, unread: 0, latest };
}

const PAGE_JSON = /(<script data-page="app" type="application\/json">)([\s\S]*?)(<\/script>)/;
/** The policy must be the one its document was sent with, whose nonce its scripts carry. */
const KEPT_HEADERS = ['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options', 'Permissions-Policy', 'Cross-Origin-Opener-Policy', 'Referrer-Policy'];

let refreshing = null;
let refreshingSince = 0;
/** Reads what is kept anew from the site, which decides afresh what the member may read. */
async function refresh(memberId, force) {
    // One for a device emptied since ends without having written anything.
    while (refreshing !== null && refreshingSince !== emptied) {
        await refreshing.catch(() => {});
    }
    if (refreshing === null) {
        refreshingSince = emptied;
    }
    refreshing ??= refreshOnce(memberId, force)
        // One under way when something was taken back may have read it before that.
        .then((outcome) => (outcome.result === 'kept' && staleAt >= outcome.at ? refreshOnce(memberId, true) : outcome))
        .finally(() => (refreshing = null));
    return refreshing;
}

async function refreshOnce(memberId, force) {
    const held = await kept('shell');
    if (held !== undefined && held.memberId !== memberId) {
        await forgetAll();
    } else if (!force && held?.finishedAt !== undefined && Date.now() - held.finishedAt < REFRESH_MS) {
        return { result: 'fresh', at: held.confirmedAt };
    }
    const since = emptied;
    const startedAt = Date.now();
    let answer = await askStamps();
    if (answer.status === 401 || answer.status === 419) {
        await forgetReading();
        return { result: 'login' };
    }
    if (answer.status === 404) {
        await forgetAll();
        return { result: 'off' };
    }
    if (!answer.ok) {
        return { result: 'failed' };
    }
    let told = await answer.json();
    if (told.memberId !== memberId) {
        await forgetAll();
        return { result: 'other' };
    }
    const asIs = (row, stamp) => stamp !== undefined && row !== undefined && row.stamp === stamp && startedAt - row.readAt < DAY && held?.page.version === told.version;

    const homeStamp = told.pages['/'];
    const homeAsIs = asIs(await kept('page:/'), homeStamp);
    const shell = homeAsIs ? { ...held, confirmedAt: startedAt } : await readShell(memberId, startedAt);
    if (shell === null) {
        return { result: 'failed' };
    }
    const roomsHeld = new Map();
    const changed = [];
    for (const [id, stamp] of Object.entries(told.rooms)) {
        roomsHeld.set(id, await kept(roomName(id)));
        if (!asIs(roomsHeld.get(id), stamp)) {
            changed.push(id);
        }
    }
    const newVersion = held?.page.version !== shell.page.version;
    let rooms = [];
    if (newVersion || changed.length > 0) {
        answer = await fetch(`/offline/talk?only=${changed.join(',')}`, { headers: { Accept: 'application/json', 'X-Openpne-Keep': '1' }, credentials: 'same-origin' });
        if (!answer.ok) {
            return { result: 'failed' };
        }
        const talk = await answer.json();
        rooms = talk.rooms;
        // Ahead of the document that names them, so that what is kept can always be drawn. Those of the document before
        // this one go last of all.
        await fill(FILES, talk.files, { since, all: true });
        told.files = talk.files;
    }
    await keep(since, (rows) => {
        rows.put(shell, 'shell');
        if (homeAsIs) {
            rows.get('page:/').onsuccess = ({ target: { result: row } }) => row !== undefined && row.at < startedAt && rows.put({ ...row, at: startedAt }, 'page:/');
        } else {
            rows.put(rowOf(shell.page, startedAt, homeStamp), 'page:/');
        }
        for (const [id, before] of roomsHeld) {
            const room = rooms.find((one) => String(one.group.id) === id);
            const name = roomName(id);
            rows.get(name).onsuccess = ({ target: { result: now } }) => {
                if (now !== undefined && now.at >= startedAt) {
                    // An open talk was kept while this was being read, and is the newer of the two.
                } else if (room !== undefined) {
                    rows.put({ at: startedAt, readAt: startedAt, stamp: told.rooms[id], gone: goneSince(now, room), props: room }, name);
                } else if (now !== undefined && now.stamp === before?.stamp && !changed.includes(id)) {
                    rows.put({ ...now, at: startedAt }, name);
                } else if (now !== undefined && changed.includes(id)) {
                    // Asked for and not given: the member has left it since the stamps were told.
                    rows.delete(name);
                }
            };
        }
        rows.openCursor().onsuccess = ({ target: { result: cursor } }) => {
            if (cursor !== null) {
                // Of a talk the site no longer names. The pages are gone over below.
                if (String(cursor.key).startsWith('room:') && !roomsHeld.has(String(cursor.key).slice(5))) {
                    cursor.delete();
                }
                cursor.continue();
            }
        };
    });
    if (!homeAsIs) {
        // The new home may lead to pages the site was not asked about.
        answer = await askStamps();
        told = answer.ok ? { ...(await answer.json()), files: told.files } : told;
    }
    const pages = await refreshPages(startedAt, shell.page, told.pages, since);
    const pictures = [...(await picturesOfRooms(shell)), ...(await picturesOfPages())];
    await fill(PICTURES, pictures, { since });
    await prune(PICTURES, pictures);
    if (told.files !== undefined) {
        await prune(FILES, told.files);
    }
    await keep(since, (rows) => {
        // Only now: one cut off half way is tried again at the next chance.
        rows.get('shell').onsuccess = ({ target: { result: now } }) => now !== undefined && staleAt < startedAt && rows.put({ ...now, finishedAt: Date.now() }, 'shell');
    });
    return { result: 'kept', at: startedAt, rooms: roomsHeld.size, pages: pages.held, read: [...pages.read, ...(homeAsIs ? [] : ['/']), ...rooms.map((room) => roomName(room.group.id))] };
}

/** The document of the home, which every page is made with; null if it cannot be had for this member. */
async function readShell(memberId, startedAt) {
    const document = await fetch('/', { headers: { Accept: 'text/html', 'X-Openpne-Keep': '1' }, credentials: 'same-origin' });
    const html = await document.text();
    const found = PAGE_JSON.exec(html);
    if (document.ok && found === null) {
        await forgetReading();
        return null;
    }
    const page = found === null ? null : JSON.parse(found[2]);
    if (page === null || page.props.auth.user?.id !== memberId) {
        return null;
    }
    const at = found.index + found[1].length;
    return {
        memberId,
        confirmedAt: startedAt,
        page,
        before: html.slice(0, at),
        after: html.slice(at + found[2].length),
        headers: Object.fromEntries(KEPT_HEADERS.map((name) => [name, document.headers.get(name)]).filter(([, value]) => value !== null)),
    };
}

/** Beside what the site names by itself: what the kept home leads to, and the pages the member opened last. */
async function namedHere() {
    const home = await kept('page:/');
    const linked = home === undefined ? [] : linksIn(home.props).filter((address) => READ_PAGES.test(address) && address !== '/' && !YEAR.test(address));
    const names = (await store('kept', 'readonly', (rows) => rows.getAllKeys())).filter((name) => name.startsWith('page:') && name !== 'page:/');
    const opened = (await Promise.all(names.map(async (name) => [name.slice(5), (await kept(name))?.openedAt ?? 0]))).filter(([, at]) => at > 0).sort(([, a], [, b]) => b - a).slice(0, KEPT_OPENED);
    return [...new Set([...linked, ...opened.map(([address]) => address)])];
}

const askStamps = async () => fetch(`/offline/pages?also=${encodeURIComponent((await namedHere()).join(' '))}`, { headers: { Accept: 'application/json', 'X-Openpne-Keep': '1' }, credentials: 'same-origin' });

/**
 * Brings the pages up to what the site says now, so that one deleted, hidden or closed to the member since goes from
 * here too. The site tells a stamp for each, and one with the stamp it had is not read again for a day; a page without
 * a stamp is read each time.
 */
async function refreshPages(startedAt, home, stamps, since) {
    const { version } = home;
    const held = new Map();
    for (const key of (await store('kept', 'readonly', (rows) => rows.getAllKeys())).filter((name) => name.startsWith('page:'))) {
        held.set(key.slice(5), await kept(key));
    }
    const read = [];
    const unseen = new Set(held.keys());
    unseen.delete('/');
    const ask = async (address, stamp) => {
        const response = await fetch(address, { headers: { 'X-Inertia': 'true', 'X-Inertia-Version': version, 'X-Openpne-Keep': '1' }, credentials: 'same-origin' });
        if (response.status === 404 || response.status === 403) {
            return;
        }
        // The site had trouble: what is here stays until it says otherwise.
        unseen.delete(address);
        if (response.ok && response.headers.has('X-Inertia') && (await keepPage(await response.json(), new URL(address, self.location.origin), startedAt, { since, stamp })) !== null) {
            read.push(address);
        }
    };

    const wanted = new Map([...(await namedHere()).map((address) => [address, null]), ...Object.entries(stamps)]);
    wanted.delete('/');
    const waiting = [];
    const asBefore = [];
    for (const [address, stamp] of wanted) {
        const one = held.get(address);
        const good = stamp !== null && one !== undefined && one.page.version === version && one.stamp === stamp && startedAt - one.readAt < DAY;
        if (good) {
            unseen.delete(address);
            asBefore.push(address);
        } else {
            waiting.push([address, stamp]);
        }
    }
    const work = async () => {
        for (let next = waiting.shift(); next !== undefined; next = waiting.shift()) {
            await ask(...next);
        }
    };
    await Promise.all([work(), work(), work()]);
    await keep(since, (rows) => {
        unseen.forEach((address) => rows.delete(`page:${address}`));
        for (const address of asBefore) {
            rows.get(`page:${address}`).onsuccess = ({ target: { result } }) => result !== undefined && result.at < startedAt && rows.put({ ...result, at: startedAt }, `page:${address}`);
        }
    });
    return { read, held: read.length + asBefore.length };
}

async function picturesOfRooms(shell) {
    const names = (await store('kept', 'readonly', (rows) => rows.getAllKeys())).filter((name) => name.startsWith('room:'));
    const rooms = (await Promise.all(names.map(kept))).filter((one) => one !== undefined).map((one) => one.props);
    return picturesOf(shell, rooms);
}

/** The pictures of all kept pages: those not read again keep theirs. */
async function picturesOfPages() {
    const names = (await store('kept', 'readonly', (rows) => rows.getAllKeys())).filter((name) => name.startsWith('page:'));
    const pages = await Promise.all(names.map(kept));
    return pages.flatMap((one) => (one === undefined ? [] : picturesIn(one.props)));
}

function* valuesIn(value, name = '') {
    if (Array.isArray(value)) {
        // The first is the smallest that fits a phone.
        for (const one of name === 'fitSources' ? value.slice(0, 1) : value) {
            yield* valuesIn(one, name);
        }
    } else if (value !== null && typeof value === 'object') {
        for (const [key, one] of Object.entries(value)) {
            yield* valuesIn(one, key);
        }
    } else if (typeof value === 'string') {
        yield [name, value];
    }
}
const linksIn = (props) => [...valuesIn(props)].filter(([name]) => name === 'href').map(([, value]) => value);
const picturesIn = (props) => [...valuesIn(props)].map(([, value]) => value).filter((value) => /^https?:\/\/[^\s"<]+\/cache\/img\/[^\s"<]+$/.test(value) && value.startsWith(self.location.origin));

/** Faces and small pictures only: a photo at full size is asked of the site when it is opened. */
function picturesOf(shell, rooms) {
    const urls = new Set([shell.page.props.auth.user.imageUrl]);
    for (const room of rooms) {
        urls.add(room.group.imageUrl);
        for (const message of room.page.messages) {
            urls.add(message.author?.imageUrl);
            urls.add(message.inReplyTo?.author?.imageUrl);
            urls.add(message.inReplyTo?.thumbnailUrl);
            for (const image of message.images) {
                urls.add(image.fitSources[0]?.url ?? image.thumbnailUrl);
            }
        }
    }
    return [...urls].filter((url) => url && new URL(url, self.location.origin).origin === self.location.origin);
}

const addresses = (urls) => new Set(urls.map((url) => new URL(url, self.location.origin).href));

/** Makes a cache hold `urls` beside what it has. */
async function fill(name, urls, { since, all = false }) {
    const cache = await caches.open(name);
    const wanted = addresses(urls);
    (await cache.keys()).forEach(({ url }) => wanted.delete(url));
    const missing = [...wanted];
    for (let from = 0; from < missing.length; from += 6) {
        if (emptied !== since) {
            break;
        }
        const added = await Promise.allSettled(missing.slice(from, from + 6).map((url) => cache.add(url)));
        const failed = added.find((one) => one.status === 'rejected');
        if (all && failed) {
            throw failed.reason;
        }
    }
    if (emptied !== since) {
        // The one opened above may have come after the emptying.
        await caches.delete(name);
        throw new Error('emptied meanwhile');
    }
}

async function prune(name, urls) {
    const cache = await caches.open(name);
    const wanted = addresses(urls);
    await Promise.all((await cache.keys()).filter(({ url }) => !wanted.has(url)).map((request) => cache.delete(request)));
}

/** The messages kept before that the site no longer sends: an open page is not told of one deleted, and still has it. */
function goneSince(before, room) {
    const sent = new Set(room.page.messages.map(({ id }) => id));
    const missing = (before?.props.page.messages ?? []).map(({ id }) => id).filter((id) => !sent.has(id));
    return [...(before?.gone ?? []), ...missing].slice(-MOST_GONE);
}

/** What an open talk shows now, so that what was just read or said is there when the line is lost. */
async function keepRoom(memberId, props) {
    const shell = await kept('shell');
    if (shell?.memberId !== memberId) {
        return;
    }
    const name = roomName(props.group.id);
    let messages = [];
    // Only one the site has listed as the member's: a talk open to all members is not kept for being looked at.
    await store('kept', 'readwrite', (rows) => {
        rows.get(name).onsuccess = ({ target: { result: held } }) => {
            if (held !== undefined) {
                messages = props.page.messages.filter(({ id }) => !held.gone.includes(id)).slice(-KEPT_MESSAGES);
                const cut = messages.length < props.page.messages.length;
                rows.put({ at: Date.now(), gone: held.gone, props: { ...props, page: { ...props.page, messages, hasOlder: cut || props.page.hasOlder } } }, name);
            }
        };
        rows.get(`page:${LIST}`).onsuccess = ({ target: { result: now } }) => {
            const list = now?.props.rooms?.data;
            const at = list?.findIndex((row) => row.id === props.group.id) ?? -1;
            if (at !== -1 && messages.length > 0) {
                list[at] = rowAfter(list[at], messages);
                rows.put(now, `page:${LIST}`);
            }
        };
    });
}

// --- Writing ---

/** One at a time over every page and the background, so that messages go in the order they were written. */
function flush(xsrf) {
    return self.navigator.locks.request('openpne-outbox', () => flushAlone(xsrf));
}

async function flushAlone(xsrf) {
    let changed = false;
    // Read anew each time: another may have been written, or taken back, meanwhile.
    for (;;) {
        const item = (await outbox()).find((one) => one.state === 'waiting');
        if (item === undefined) {
            break;
        }
        const age = Date.now() - item.at;
        if (age > SEND_UNASKED_MS && !item.asked) {
            await change(item.key, { state: 'late' });
            changed = true;
            continue;
        }
        const outcome = await send(item, xsrf);
        if (outcome.type === 'sent') {
            await store('outbox', 'readwrite', (rows) => rows.delete(item.key));
            await tell({ type: 'outbox-sent', key: item.key, groupId: item.groupId, message: outcome.message });
        } else if (outcome.type === 'refused') {
            await change(item.key, { state: 'refused', status: outcome.status, errors: outcome.errors });
        } else {
            if (outcome.type === 'failed') {
                await change(item.key, item.failures + 1 >= MOST_FAILURES ? { state: 'refused', status: outcome.status, errors: {}, failures: 0 } : { failures: item.failures + 1 });
            }
            await tell({ type: 'outbox-changed' });
            return outcome.type;
        }
        changed = true;
    }
    if (changed) {
        await tell({ type: 'outbox-changed' });
    }
    return 'done';
}

const change = (key, to) =>
    store('outbox', 'readwrite', (rows) => {
        rows.get(key).onsuccess = ({ target: { result: held } }) => held !== undefined && rows.put({ ...held, ...to });
    });

async function send(item, xsrf) {
    const form = new FormData();
    form.append('body', item.body);
    item.fields.forEach(([name, value]) => form.append(name, value));
    item.images.forEach((image) => form.append('images[]', image, image.name));
    form.append('send_key', item.key);
    form.append('sender_id', String(item.memberId));
    form.append('written_seconds_ago', String(Math.max(0, Math.floor((Date.now() - item.at) / 1000))));
    let response;
    try {
        response = await fetch(`/groups/${item.groupId}/talk`, {
            method: 'POST',
            headers: { Accept: 'application/json', ...xsrf },
            credentials: 'same-origin',
            body: form,
            signal: AbortSignal.timeout(item.images.length > 0 ? SEND_FILES_TIMEOUT_MS : SEND_TIMEOUT_MS),
        });
        if (response.ok) {
            return { type: 'sent', message: response.status === 204 ? null : await response.json() };
        }
    } catch {
        // No answer, or half of one: it may have been written, which the key settles when it is sent again.
        return { type: 'unreached' };
    }
    const { status } = response;
    if (status === 401 || status === 419) {
        await forgetReading();
        return { type: 'login' };
    }
    if (status === 409) {
        return { type: 'other' };
    }
    if (status === 408 || status === 429 || status === 503) {
        return { type: 'unreached' };
    }
    if (status >= 500) {
        return { type: 'failed', status };
    }
    const errors = status === 422 ? await response.json().then((answer) => Object.fromEntries(Object.entries(answer.errors ?? {}).map(([field, messages]) => [field, messages[0]])), () => ({})) : {};
    return { type: 'refused', status, errors };
}

/** Where the browser can send later without a page. Safari and Firefox cannot, and send when the site is next opened. */
async function sendLater() {
    await self.registration.sync?.register('openpne-outbox').catch(() => {});
}

self.addEventListener('sync', (event) => {
    if (event.tag === 'openpne-outbox') {
        event.waitUntil(
            flush({}).then((outcome) => {
                if (outcome === 'unreached' || outcome === 'failed') {
                    // Thrown for the browser to try again later.
                    throw new Error('still unsent');
                }
            }),
        );
    }
});

let written = 0;
const ANSWERS = new Map(
    Object.entries({
        refresh: ({ memberId, force }) => refresh(memberId, force),
        'keep-room': ({ memberId, props }) => keepRoom(memberId, props),
        'forget-all': () => forgetAll(),
        /** For a page of another member: theirs is not to be found here. */
        'forget-others': ({ memberId }) => forgetOthers(memberId),
        /** Not after the device was emptied: the page of who signed out tells of its field once more as it goes. */
        'keep-draft': async ({ memberId, at, body }) =>
            (await kept('shell'))?.memberId === memberId && store('drafts', 'readwrite', (rows) => (body.trim() === '' ? rows.delete(at) : rows.put({ at, memberId, body, keptAt: Date.now() }))).then(() => null),
        draft: async ({ memberId, at }) => {
            const held = await store('drafts', 'readonly', (rows) => rows.get(at));
            return held?.memberId === memberId && Date.now() - held.keptAt <= KEEP_DAYS * DAY ? held.body : null;
        },
        outbox: async ({ memberId }) => {
            const now = Date.now();
            const items = await outbox();
            for (const item of items.filter((one) => now - one.at > KEEP_DAYS * DAY)) {
                await store('outbox', 'readwrite', (rows) => rows.delete(item.key));
            }
            return items.filter((item) => item.memberId === memberId && now - item.at <= KEEP_DAYS * DAY);
        },
        write: async ({ item }) => {
            await store('outbox', 'readwrite', (rows) => rows.put({ ...item, at: Date.now(), order: written++, state: 'waiting', failures: 0 }));
            await sendLater();
        },
        flush: async ({ xsrf }) => {
            await flush(xsrf);
            const waiting = (await outbox()).filter((item) => item.state === 'waiting').length;
            if (waiting > 0) {
                await sendLater();
            }
            return waiting;
        },
        /** Not while it is on its way: whether it went out would then be anyone's guess. */
        drop: ({ key }) => self.navigator.locks.request('openpne-outbox', () => store('outbox', 'readwrite', (rows) => rows.delete(key))).then(() => tell({ type: 'outbox-changed' })),
        again: async ({ key, without }) => {
            const item = (await outbox()).find((one) => one.key === key);
            if (item !== undefined) {
                await change(key, { state: 'waiting', asked: true, failures: 0, errors: {}, fields: item.fields.filter(([name]) => name !== without), ...(without === 'reply_to_message_id' ? { replyTo: null } : {}) });
                await tell({ type: 'outbox-changed' });
            }
        },
    }),
);

const reply = async (port, answer, data) => {
    try {
        port.postMessage({ value: await answer(data) });
    } catch (error) {
        port.postMessage({ error: String(error) });
    }
};

self.addEventListener('message', (event) => {
    const answer = ANSWERS.get(event.data?.type);
    const port = event.ports[0];
    if (typeof answer !== 'function' || port === undefined) {
        return;
    }
    event.waitUntil(reply(port, answer, event.data));
});
