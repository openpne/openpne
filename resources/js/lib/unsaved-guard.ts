/**
 * Asks before a page holding unsaved writing is left. A form arms the guard while it holds some
 * (`useUnsavedGuard`), and each way off the page is caught where it can still be stopped: a router
 * visit before it is sent, history before Inertia reads the popstate, and the document's own unload
 * (docs/internals/modern-frame.md, "Unsaved writing").
 */

import { heldWhole, keepOn, letAllGo, type Sent } from './kept-writing.ts';

/** What of Inertia's visit the guard reads; the rest is carried to the repeated visit as it is. */
export interface GuardedVisit {
    url: URL;
    method: string;
    async: boolean;
    prefetch: boolean;
    data?: unknown;
    preserveState: unknown;
}

interface GuardRouter {
    on(type: 'before', callback: (event: { detail: { visit: GuardedVisit } }) => boolean | void): () => void;
    on(type: 'start' | 'finish', callback: (event: { detail: { visit: GuardedVisit } }) => void): () => void;
    on(type: 'location' | 'navigate' | 'httpException' | 'networkError', callback: () => void): () => void;
    visit(url: URL, options: object): void;
}

/** Longer than the unload a finished visit may have started takes to begin. */
const UNLOAD_GRACE_MS = 1000;
/** Longer than a slow line takes to bring the document that replaces this one. */
const LOAD_GRACE_MS = 60_000;

const guards = new Set<() => Promise<boolean>>();

/** The guarded page's own history entry: by the time a popstate says it was left, it can no longer be read. */
let entry: { state: unknown; url: string } | null = null;

/** The member said yes: the next departure goes through unasked. */
let leaving = false;

/** Whether a visit that shows a page is under way. */
let visiting = false;

/** The visit that ends what the page holds, or what it sends, once it is answered by a full load. */
let ending: GuardedVisit | null = null;

/** Whether a full load has begun, whose document may be long in coming. */
let loading = false;

function rememberEntry(): void {
    entry = { state: window.history.state, url: window.location.href };
}

/** `ask` resolves true to leave. Returns the disarm. */
export function armUnsavedGuard(ask: () => Promise<boolean>): () => void {
    guards.add(ask);
    rememberEntry();

    return () => {
        guards.delete(ask);
    };
}

/** Whether the page holds writing that leaving it would lose. */
export function holdsUnsavedWriting(): boolean {
    return guards.size > 0;
}

/** For a departure that costs nothing written, as all of it comes back (lib/kept-writing.ts). */
export function leaveUnasked(): void {
    leaving = true;
}

/** Whether all that the page holds comes back when it is loaded anew. */
export function allIsKept(): boolean {
    return guards.size > 0 && heldWhole() >= guards.size;
}

/**
 * Resolves true at once on a page that holds nothing. For a control that plays something before it
 * navigates; anything else is asked on its way out.
 */
export async function confirmLeave(): Promise<boolean> {
    const [ask] = guards;
    if (ask === undefined || leaving) {
        return true;
    }
    if (!(await ask())) {
        return false;
    }
    leaving = true;
    letAllGo();

    return true;
}

/** A second departure while the question stands asks anew: the dialog shows one question, and the older one is never answered. */
function askThen(leave: () => void): void {
    void confirmLeave().then((ok) => {
        if (ok) {
            leave();
        }
    });
}

/**
 * Any other write either is the form's own submission or answers with the same page, which keeps
 * what the form holds; so does a visit that preserves state.
 */
function losesWriting(visit: GuardedVisit): boolean {
    if (visit.async || visit.prefetch) {
        return false;
    }

    return visit.method === 'get' ? visit.preserveState !== true : visit.url.pathname === '/logout';
}

function sentBy({ url, data }: GuardedVisit): Sent {
    return { path: url.pathname, body: data instanceof FormData ? data.get('body') : (data as { body?: unknown } | undefined)?.body };
}

let installed = false;

/** Called ahead of Inertia's own setup: the popstate has to reach this listener first. */
export function installUnsavedGuard(router: GuardRouter): void {
    if (installed) {
        return;
    }
    installed = true;

    const armed = () => guards.size > 0 && !leaving;

    // Not at once: the visit may have ended by loading a document outright, whose unload is still to come.
    const stayed = () => {
        setTimeout(() => {
            leaving = false;
        }, UNLOAD_GRACE_MS);
        keepOn(loading ? LOAD_GRACE_MS : UNLOAD_GRACE_MS);
    };

    router.on('before', ({ detail: { visit } }) => {
        if (!armed() || !losesWriting(visit)) {
            return;
        }
        const { url, ...options } = visit;
        askThen(() => router.visit(url, options));

        return false;
    });

    router.on('start', ({ detail: { visit } }) => {
        if (visit.async) {
            return;
        }
        visiting = true;
        loading = false;
        if (visit.method !== 'get' || losesWriting(visit)) {
            ending ??= visit;
        }
    });
    router.on('finish', ({ detail: { visit } }) => {
        if (visit.async) {
            return;
        }
        visiting = false;
        ending = null;
        stayed();
    });
    // A visit answered by a prefetch has no finish of its own.
    router.on('httpException', stayed);
    router.on('networkError', stayed);
    router.on('location', () => {
        // A stored submission is answered by a full load once the site has been updated; a refused
        // one is not (HandleInertiaRequests::onVersionChange), so its text stays.
        if (visiting) {
            leaving = true;
        }
        loading = true;
        if (ending !== null) {
            letAllGo(losesWriting(ending) ? 'all' : sentBy(ending));
        }
    });
    router.on('navigate', () => {
        leaving = false;
        loading = false;
        keepOn();
        rememberEntry();
    });

    window.addEventListener(
        'popstate',
        (event) => {
            // Without Inertia state it is a hash on this same page.
            if (!armed() || entry === null || event.state === null) {
                return;
            }
            event.stopImmediatePropagation();
            // The address has already moved. Put on top of where it went, this page is one step back
            // from there, whichever way and however far the member was going.
            window.history.pushState(entry.state, '', entry.url);
            askThen(() => window.history.back());
        },
        true,
    );
    window.addEventListener('beforeunload', (event) => {
        if (armed()) {
            event.preventDefault();
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            leaving = false;
            loading = false;
            keepOn();
        }
    });
}
