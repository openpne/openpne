import type { GlobalEvent, PendingVisit, VisitCallbacks } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { focused } from '@/lib/return-focus';

export interface HttpFailure {
    /** 0 when no answer came at all. */
    status: number;
    /** The site takes no write for now, and says so. */
    readOnly?: boolean;
    /** Where focus goes back to once the dialog closes. */
    returnTo: HTMLElement | null;
}

/** What had focus when the last visit started: a submit button is disabled while it waits, which drops its focus. */
let focusedAtStart: HTMLElement | null = null;

/** What an accepted confirmation was asked from, until its dialog has closed: a visit starts sooner, with focus still on the dialog's own button. */
let confirmedFrom: HTMLElement | null = null;

export function setConfirmedFrom(opener: HTMLElement | null): void {
    confirmedFrom = opener;
}

/** The last press that was a visit: one answered by the prefetch of that press sends nothing itself. */
let pressed: GlobalEvent<'before'> | null = null;

/** Leaving the page ends its requests as if the connection were lost, before the page goes (Safari). */
const LEAVING_MS = 1000;
let unanswered: number | undefined;

function address(url: URL): string {
    return url.href.replace(/#.*$/, '');
}

/** Whether a member waits for this request: not for a poll or a refresh, nor for a prefetch unless their press took it up. */
function isAwaited(visit: PendingVisit): boolean {
    if (!visit.prefetch) {
        return !visit.async || visit.method !== 'get';
    }

    return pressed !== null && !pressed.defaultPrevented && address(pressed.detail.visit.url) === address(visit.url);
}

let current: HttpFailure | null = null;
const listeners = new Set<() => void>();

function emit(): void {
    listeners.forEach((listener) => listener());
}

export function dismissHttpFailure(): void {
    current = null;
    emit();
}

/**
 * @param from what the request was made from, for one made outside a visit whose control was disabled meanwhile
 * @param focusGoes whether the focus is now in a dialog that closes with this
 */
export function raiseHttpFailure(status: number, from: HTMLElement | null = null, focusGoes = false, readOnly = false): void {
    // A second failure while the dialog is up finds focus inside the dialog.
    current = { status, readOnly, returnTo: current ? current.returnTo : ((focusGoes ? null : focused()) ?? from ?? focusedAtStart) };
    emit();
}

/** For a request that got no answer. Returns what takes the word back before it is said. */
export function raiseUnanswered(from: HTMLElement | null = null): () => void {
    window.clearTimeout(unanswered);
    const said = window.setTimeout(() => raiseHttpFailure(0, from), navigator.onLine ? LEAVING_MS : 0);
    unanswered = said;

    return () => window.clearTimeout(said);
}

export function useHttpFailure(): HttpFailure | null {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => current,
        () => null,
    );
}

/**
 * Inertia shows any non-Inertia reply (a maintenance page, an uncaught 500, an expired session) as
 * a raw overlay in every environment; cancelling the event keeps that overlay away and raises our
 * dialog instead, with the page the member was on left as it was. An Inertia page that carries an
 * error status is left to the router, which renders it. A request that got no answer Inertia only
 * reports as an event, so without the dialog a press on a lost connection would do nothing at all.
 */
export function installHttpExceptionHandling(): () => void {
    const offBefore = router.on('before', (event) => {
        if (!event.detail.visit.async) {
            pressed = event;
        }
    });
    const offStart = router.on('start', ({ detail }) => {
        focusedAtStart = confirmedFrom ?? focused();

        const visit: PendingVisit & Partial<VisitCallbacks> = detail.visit;
        if (visit.prefetch) {
            pressed = null;
        }
        // The networkError event does not name its visit; the visit's own callback does.
        const own = visit.onNetworkError;
        visit.onNetworkError = (error) => {
            const handled = own?.(error);
            if (handled !== false && isAwaited(visit)) {
                raiseUnanswered(focusedAtStart);
            }

            return handled;
        };
    });
    // After the failure itself is raised, so only a failure outside a visit finds it empty.
    const offFinish = router.on('finish', () => {
        focusedAtStart = null;
    });
    const offException = router.on('httpException', (event) => {
        if (event.detail.response.headers['x-inertia']) {
            return;
        }
        event.preventDefault();
        raiseHttpFailure(event.detail.response.status, null, false, event.detail.response.headers['x-openpne-read-only'] === '1');
    });
    const forget = () => window.clearTimeout(unanswered);
    // It is about a page that is gone from the screen.
    const offNavigate = router.on('navigate', () => {
        forget();
        if (current !== null) {
            dismissHttpFailure();
        }
    });
    window.addEventListener('pagehide', forget);

    return () => {
        offBefore();
        offStart();
        offFinish();
        offException();
        offNavigate();
        window.removeEventListener('pagehide', forget);
        forget();
        pressed = null;
    };
}
