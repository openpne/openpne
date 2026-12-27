/**
 * What a member is writing, kept in this browser until it is sent or given up, so that a reload, a tab the
 * phone has put away or a sign-in that ran out does not cost it (docs/internals/modern-frame.md, "Unsaved writing").
 */

const PREFIX = 'openpne:writing:';
const CHANNEL = 'openpne-writing';
const KEEP_MS = 7 * 24 * 60 * 60_000;
/** For another tab to say that it still holds what was asked about. */
const ANSWER_MS = 150;

type Fields = Record<string, unknown>;

export interface Kept {
    /** Only what the member changed. A field of named parts, as the profile's, holds the changed parts alone. */
    fields: Fields;
    /** The same fields as they stood before. */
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

/** Null where nothing that can be kept was changed. */
export function changed(was: Fields, now: Fields): Kept | null {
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

    return Object.keys(kept.fields).length === 0 ? null : kept;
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

        return stored !== null && typeof stored.at === 'number' && isParts(stored.fields) && isParts(stored.was) ? (stored as Stored) : null;
    }, null);
}

const remove = (name: string): void => attempt(() => window.localStorage.removeItem(name), undefined);

/** Signed out here or in another tab: what the page still shows is not kept again. */
let signedOut = false;

/** Whose writing it is and which form it belongs to. */
export const placeOf = (member: number, form: string): string => `${PREFIX}${member}:${form}#`;

const holding = new Map<string, { complete: boolean }>();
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
    if (signedOut) {
        return;
    }
    const stored = attempt(() => {
        window.localStorage.setItem(name, JSON.stringify({ ...kept, at: Date.now() } satisfies Stored));

        return true;
    }, false);
    if (stored) {
        holding.set(name, { complete: !kept.files });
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
        listen();
    }
}

/** How many forms of this page would come back whole if it were loaded anew. */
export function heldWhole(): number {
    return [...holding.values()].filter((held) => held.complete).length;
}

/** The last writing of a form that no other open tab holds. From here on it is the caller's, to keep or to let go. */
export async function takeUp(place: string): Promise<{ name: string; kept: Kept } | null> {
    const found = names()
        .filter((name) => name.startsWith(place) && !holding.has(name))
        .map((name) => ({ name, kept: read(name) }))
        .filter((one): one is { name: string; kept: Stored } => one.kept !== null)
        .sort((one, other) => other.kept.at - one.kept.at);
    if (found.length === 0) {
        return null;
    }
    const elsewhere = await heldElsewhere(found.map(({ name }) => name));

    return found.find(({ name }) => !elsewhere.has(name)) ?? null;
}

function heldElsewhere(asked: string[]): Promise<Set<string>> {
    const held = new Set<string>();
    if (typeof BroadcastChannel === 'undefined') {
        return Promise.resolve(held);
    }

    return new Promise((resolve) => {
        const asking = new BroadcastChannel(CHANNEL);
        asking.onmessage = (event: MessageEvent<{ holds?: string }>) => {
            if (event.data.holds !== undefined) {
                held.add(event.data.holds);
            }
        };
        asked.forEach((asks) => asking.postMessage({ asks }));
        setTimeout(() => {
            asking.close();
            resolve(held);
        }, ANSWER_MS);
    });
}

interface KeepingRouter {
    on(type: 'start', callback: (event: { detail: { visit: { url: URL } } }) => void): () => void;
    on(type: 'navigate', callback: (event: { detail: { page: { props: object } } }) => void): () => void;
}

/** On a shared computer nothing written stays behind a sign-out, nor past the next member's sign-in. */
export function installKeptWriting(router: KeepingRouter): void {
    router.on('start', ({ detail }) => {
        if (detail.visit.url.pathname === '/logout') {
            signedOut = true;
            holding.clear();
            listen();
            names().forEach(remove);
        }
    });
    window.addEventListener('storage', (event) => {
        if (event.newValue === null && (event.key === null || holding.has(event.key))) {
            signedOut = true;
            holding.clear();
            listen();
        }
    });
    router.on('navigate', ({ detail }) => {
        signedOut = false;
        const member = (detail.page.props as { auth?: { user?: { id: number } | null } }).auth?.user?.id;
        // A guest's page is also what a sign-in that ran out leads to, before the same member comes back.
        if (member === undefined) {
            return;
        }
        for (const name of names()) {
            if (!name.startsWith(`${PREFIX}${member}:`) || Date.now() - (read(name)?.at ?? 0) > KEEP_MS) {
                remove(name);
            }
        }
    });
}
