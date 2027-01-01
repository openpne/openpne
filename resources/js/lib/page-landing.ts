/**
 * Whether Inertia is between a page's answer and its commit. The page's module is loaded in that gap,
 * and a client-side write to the props (`router.replace`, `router.replaceProp`) made in it supersedes
 * the page about to be shown: the link does nothing, and a history step is left on the other page's
 * address. So a write waits for the gap to end, and goes in one call: Inertia queues a second one,
 * which can then run inside a gap that was not there when it was asked for. No event covers the gap
 * for a prefetched visit or a popstate, so it is read off the resolver they all use. Before a popstate
 * gets there, the stored page is decrypted; `installReturnLanding` covers that.
 */

let landing: Promise<void> | null = null;

const nextTask = () =>
    new Promise<void>((resolve) => {
        setTimeout(resolve);
    });

/**
 * Wraps the resolver's answer; a module that fails to load ends the gap too. Only the latest load
 * counts: the page on screen has replaced any earlier one, whose module may never arrive.
 */
export function trackPageLanding<T>(load: Promise<T>): Promise<T> {
    const landed: Promise<void> = load
        .then(nextTask, nextTask)
        // Twice: on Chrome for iOS Inertia commits from a timer it sets after this first one.
        .then(nextTask)
        .then(() => {
            if (landing === landed) {
                landing = null;
            }
        });
    landing = landed;
    if (returning > 0 && --returning === 0) {
        settleReturn();
    }

    return load;
}

export function isPageLanding(): boolean {
    return landing !== null || returned !== null;
}

/** Resolves once no page is landing; at once when none is. */
export async function pageLanded(): Promise<void> {
    while (landing !== null || returned !== null) {
        await (returned ?? landing);
    }
}

/** Pages that Back or Forward has asked for and whose module is not asked for yet; a count, as several may be pressed in a row. */
let returning = 0;
let returned: Promise<void> | null = null;
let endReturning = () => {};
let returns = 0;

const settleReturn = () => {
    returning = 0;
    returned = null;
    endReturning();
};

/** How often Back or Forward has been pressed, for a write that has to know whether one came while it was under way. */
export const returnCount = () => returns;

/** Longer than a slow phone takes to encrypt a page. */
const LATE_MS = 3000;

const withoutHash = (url: string | URL) => new URL(url, window.location.href).href.replace(/#.*$/, '');

interface LandingVisit {
    url: URL;
    method: string;
    async: boolean;
    prefetch: boolean;
    replace: boolean;
}

interface LandingRouter {
    on(type: 'before', callback: (event: { detail: { visit: LandingVisit } }) => void): () => void;
}

let installed = false;

/**
 * Keeps the page that is being left from undoing Back or Forward. At the popstate the address has already moved, but
 * Inertia holds the old page until it has decrypted the stored one, and a page writes to the history shortly after it
 * opens or scrolls (`InfiniteScroll` remembers its place). Inertia encrypts that write first, so it may come after the
 * popstate, and would put the old page and its address on the entry just returned to.
 */
export function installReturnLanding(router: LandingRouter): void {
    if (installed) {
        return;
    }
    installed = true;

    /** The addresses left by Back or Forward a moment ago, with the time until which a write under one is late. */
    const left = new Map<string, number>();
    let at = withoutHash(window.location.href);

    window.addEventListener('popstate', (event) => {
        const from = at;
        at = withoutHash(window.location.href);
        // Without Inertia's page it is a place within this one.
        if ((event.state as { page?: unknown } | null)?.page === undefined) {
            return;
        }
        left.set(from, performance.now() + LATE_MS);
        returns += 1;
        returning += 1;
        returned ??= new Promise((resolve) => {
            endReturning = resolve;
        });
    });
    router.on('before', ({ detail: { visit } }) => {
        if (visit.async || visit.prefetch) {
            return;
        }
        // A stored page that cannot be used is asked for anew, by a visit.
        settleReturn();
        // Its answer may take this entry for an address left just now, as a form sent once more does.
        if (visit.method !== 'get' || (visit.replace && withoutHash(visit.url) !== at)) {
            left.clear();
        }
    });

    const { history } = window;
    const pushState = history.pushState.bind(history);
    const replaceState = history.replaceState.bind(history);
    history.pushState = (state: unknown, unused: string, url?: string | URL | null) => {
        pushState(state, unused, url);
        at = withoutHash(window.location.href);
    };
    history.replaceState = (state: unknown, unused: string, url?: string | URL | null) => {
        // A page that writes of itself names its own address. Inertia names none when it only notes the scroll.
        const to = url == null ? at : withoutHash(url);
        if (to !== at && performance.now() < (left.get(to) ?? 0)) {
            return;
        }
        replaceState(state, unused, url);
        at = withoutHash(window.location.href);
    };
}
