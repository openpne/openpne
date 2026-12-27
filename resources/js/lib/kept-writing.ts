/**
 * What a member is writing, kept in this browser until it is sent or given up, so that a reload, a tab the
 * phone has put away or a sign-in that ran out does not cost it (docs/internals/modern-frame.md, "Unsaved writing").
 */

const PREFIX = 'openpne:writing:';
/** Set and taken away at once, for the other tabs to hear of a sign-out. */
const SIGNED_OUT = 'openpne:signed-out';
const CHANNEL = 'openpne-writing';
const KEEP_MS = 7 * 24 * 60 * 60_000;
/** For another tab to say that it still holds what was asked about. */
const ANSWER_MS = 150;

type Fields = Record<string, unknown>;

export interface Kept {
    /** What the member changed, or for a new entry the whole form. A field of named parts, as the profile's, holds the changed parts alone. */
    fields: Fields;
    /** The changed fields as they stood before; empty for a new entry, which nobody else changes. */
    was: Fields;
    /** Files were picked, which are not kept. */
    files: boolean;
}

interface Stored extends Kept {
    at: number;
}

const isFile = (value: unknown): boolean => value instanceof Blob || (Array.isArray(value) && value.some((item) => item instanceof Blob));
const isParts = (value: unknown): value is Fields => typeof value === 'object' && value !== null && !Array.isArray(value) && !(value instanceof Blob);
const same = (one: unknown, other: unknown): boolean => JSON.stringify(one) === JSON.stringify(other);

/**
 * Null where nothing that can be kept was changed. `whole` takes the unchanged fields along: who will read a new entry
 * must not follow a default changed in between.
 */
export function changed(was: Fields, now: Fields, whole = false): Kept | null {
    const kept: Kept = { fields: {}, was: {}, files: false };
    for (const [name, value] of Object.entries(now)) {
        if (isFile(value)) {
            kept.files = true;
        } else if (isParts(value) && isParts(was[name])) {
            const parts = changed(was[name], value);
            if (parts !== null) {
                kept.fields[name] = parts.fields;
                kept.was[name] = parts.was;
            }
        } else if (!same(value, was[name])) {
            kept.fields[name] = value;
            kept.was[name] = was[name] ?? null;
        }
    }

    if (Object.keys(kept.fields).length === 0) {
        return null;
    }
    if (whole) {
        return { ...kept, fields: Object.fromEntries(Object.entries(now).filter(([, value]) => !isFile(value))), was: {} };
    }
    // The text is read by it.
    if ('body' in kept.fields && 'format' in now) {
        kept.fields.format = now.format;
        kept.was.format = was.format ?? null;
    }

    return kept;
}

/** `now` with the kept fields in their place. A field the form no longer has is left out. */
export function restored<T extends object>(now: T, kept: Fields): T {
    const next: Fields = { ...(now as Fields) };
    for (const [name, value] of Object.entries(kept)) {
        if (name in next) {
            next[name] = isParts(value) && isParts(next[name]) ? restored(next[name], value) : value;
        }
    }

    return next as T;
}

/** Whether what was written over is no longer what stands there. */
export function isStale(now: Fields, was: Fields): boolean {
    return Object.entries(was).some(([name, value]) => name in now && (isParts(value) && isParts(now[name]) ? isStale(now[name], value) : !same(now[name] ?? null, value)));
}

/** A locked or full storage keeps nothing, and the page is then as it would be without this. */
function attempt<T>(work: () => T, otherwise: T): T {
    try {
        return work();
    } catch {
        return otherwise;
    }
}

function names(): string[] {
    return attempt(() => Object.keys(window.localStorage).filter((name) => name.startsWith(PREFIX)), []);
}

function read(name: string): Stored | null {
    return attempt(() => {
        const stored = JSON.parse(window.localStorage.getItem(name) ?? 'null') as Partial<Stored> | null;

        return stored !== null && typeof stored.at === 'number' && Date.now() - stored.at <= KEEP_MS && isParts(stored.fields) && isParts(stored.was) ? (stored as Stored) : null;
    }, null);
}

const remove = (name: string): void => attempt(() => window.localStorage.removeItem(name), undefined);

/** Signed out here or in another tab: what the page still shows is not kept again. */
let signedOut = false;

/** What a write took to the site: the address of its form, and the text where it has one. */
export interface Sent {
    path: string;
    body?: unknown;
}

/** The page is on its way out, by a send or by the member's word, and what was sent, or else all that it still shows, is done with. */
let done: Sent | 'all' | null = null;
let stays: ReturnType<typeof setTimeout> | undefined;
/** As it stood when it was done with. Written on after that, in a page whose load was stopped, it is kept again. */
const released = new Map<string, string>();

/** Whose writing it is and which form it belongs to. */
export const placeOf = (member: number, form: string): string => `${PREFIX}${member}:${form}#`;
const placeIn = (name: string): string => name.slice(0, name.lastIndexOf('#') + 1);

/** A sticker goes to the address of the comments too, and leaves the draft beside it. */
function isDone(name: string, { fields }: Kept): boolean {
    if (done === null || done === 'all') {
        return done === 'all';
    }
    const form = placeIn(name).slice(PREFIX.length, -1).replace(/^\d+:/, '');

    return /^($|[?\n])/.test(form.startsWith(done.path) ? form.slice(done.path.length) : 'another') && (typeof done.body !== 'string' || !('body' in fields) || fields.body === done.body);
}

const holding = new Map<string, Kept>();
let channel: BroadcastChannel | null = null;

/** Open only while something is held: a page with a channel open may not be kept for the browser's Back. */
function listen(): void {
    if (holding.size === 0) {
        channel?.close();
        channel = null;
    } else if (channel === null && typeof BroadcastChannel !== 'undefined') {
        channel = new BroadcastChannel(CHANNEL);
        channel.onmessage = (event: MessageEvent<{ asks?: string }>) => {
            if (event.data.asks !== undefined && holding.has(event.data.asks)) {
                channel?.postMessage({ holds: event.data.asks });
            }
        };
    }
}

export function keep(name: string, kept: Kept): void {
    if (signedOut || (isDone(name, kept) && (released.get(name) ?? JSON.stringify(kept)) === JSON.stringify(kept))) {
        return;
    }
    const stored = attempt(() => {
        window.localStorage.setItem(name, JSON.stringify({ ...kept, at: Date.now() } satisfies Stored));

        return true;
    }, false);
    if (stored) {
        holding.set(name, kept);
        attempt(() => window.sessionStorage.setItem(placeIn(name), name), undefined);
    } else {
        // An older text must not come back as if it were the last.
        holding.delete(name);
        remove(name);
    }
    listen();
}

export function letGo(name: string): void {
    if (holding.delete(name)) {
        remove(name);
        attempt(() => window.sessionStorage.removeItem(placeIn(name)), undefined);
        listen();
    }
}

/** Nothing that the page holds is to come back, or nothing that was sent. */
export function letAllGo(sent: Sent | 'all' = 'all'): void {
    clearTimeout(stays);
    done = sent;
    [...holding].filter(([name, kept]) => isDone(name, kept)).forEach(([name, kept]) => {
        released.set(name, JSON.stringify(kept));
        letGo(name);
    });
}

/** The page stays after all, or did if it is still here after `ms`. */
export function keepOn(ms = 0): void {
    clearTimeout(stays);
    if (ms === 0) {
        done = null;
        released.clear();
    } else {
        stays = setTimeout(keepOn, ms);
    }
}

/** At a sign-out, for every tab of this browser. */
export function forgetWriting(): void {
    signedOut = true;
    holding.clear();
    listen();
    names().forEach(remove);
    attempt(() => {
        window.localStorage.setItem(SIGNED_OUT, '1');
        window.localStorage.removeItem(SIGNED_OUT);
    }, undefined);
}

/** How many forms of this page would come back whole if it were loaded anew. */
export function heldWhole(): number {
    return [...holding.values()].filter((held) => !held.files).length;
}

/**
 * What this tab wrote in the form before, or else the last writing no open tab holds. From here on it is the caller's,
 * to keep or to let go.
 */
export async function takeUp(place: string): Promise<{ name: string; kept: Kept } | null> {
    const own = attempt(() => window.sessionStorage.getItem(place), null);
    const found = names()
        .filter((name) => name.startsWith(place) && !holding.has(name))
        .map((name) => ({ name, kept: read(name) }))
        .filter((one): one is { name: string; kept: Stored } => one.kept !== null)
        .sort((one, other) => Number(other.name === own) - Number(one.name === own) || other.kept.at - one.kept.at);
    if (found.length === 0) {
        return null;
    }
    const elsewhere = await heldElsewhere(found.map(({ name }) => name), own);

    return found.find(({ name }) => !elsewhere.has(name)) ?? null;
}

/** Tabs that a browser opens again together ask at the same time: the one whose own it was goes first, and else the lower number. */
function heldElsewhere(asked: string[], own: string | null): Promise<Set<string>> {
    const held = new Set<string>();
    if (typeof BroadcastChannel === 'undefined') {
        return Promise.resolve(held);
    }
    const number = Math.random();

    return new Promise((resolve) => {
        const asking = new BroadcastChannel(CHANNEL);
        const turn = (name: string) => number + (name === own ? 0 : 1);
        asking.onmessage = (event: MessageEvent<{ holds?: string; asks?: string; turn?: number }>) => {
            const { holds, asks, turn: theirs } = event.data;
            if (holds !== undefined) {
                held.add(holds);
            } else if (asks !== undefined && asked.includes(asks) && theirs !== undefined) {
                if (theirs < turn(asks)) {
                    held.add(asks);
                } else {
                    asking.postMessage({ holds: asks });
                }
            }
        };
        asked.forEach((asks) => asking.postMessage({ asks, turn: turn(asks) }));
        setTimeout(() => {
            asking.close();
            resolve(held);
        }, ANSWER_MS);
    });
}

interface KeepingRouter {
    on(type: 'start' | 'finish', callback: (event: { detail: { visit: { url: URL; method: string; async: boolean } } }) => void): () => void;
    on(type: 'location', callback: () => void): () => void;
    on(type: 'navigate', callback: (event: { detail: { page: { props: object } } }) => void): () => void;
}

const SIGN_OUTS = ['/logout', '/member/config/withdrawal'];

/** On a shared computer nothing written stays behind a sign-out, nor past the next member's sign-in. */
export function installKeptWriting(router: KeepingRouter): void {
    let member: number | undefined;
    let sending: string | null = null;

    router.on('start', ({ detail: { visit } }) => {
        if (!visit.async) {
            sending = visit.method === 'get' ? null : visit.url.pathname;
        }
    });
    router.on('finish', ({ detail: { visit } }) => {
        if (!visit.async) {
            sending = null;
        }
    });
    // The site was updated meanwhile, and the answer is a full load.
    router.on('location', () => {
        if (sending !== null && SIGN_OUTS.includes(sending)) {
            forgetWriting();
        }
    });
    window.addEventListener('storage', (event) => {
        const signOut = event.key === null || (event.key === SIGNED_OUT && event.newValue !== null);
        if (signOut || (event.newValue === null && event.key !== null && holding.has(event.key))) {
            signedOut = true;
            holding.clear();
            listen();
        }
    });
    router.on('navigate', ({ detail }) => {
        const before = member;
        member = (detail.page.props as { auth?: { user?: { id: number } | null } }).auth?.user?.id;
        // A guest's page is also what a sign-in that ran out leads to, before the same member comes back, but not after a send.
        if (member === undefined && before !== undefined && sending !== null) {
            forgetWriting();
        }
        if (member !== undefined) {
            signedOut = false;
        }
        for (const name of names()) {
            if (read(name) === null || (member !== undefined && !name.startsWith(`${PREFIX}${member}:`))) {
                remove(name);
            }
        }
    });
}
