import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

export interface HttpFailure {
    /** 0 when no answer came at all. */
    status: number;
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

/** What the member is waiting for: neither a poll nor a prefetch, whose failure they did not ask about. */
let awaited: string | null = null;

/** Leaving the page ends a request as if the connection were lost, a moment before the page goes (WebKit). */
const LEAVING_MS = 200;
let unanswered: number | undefined;

function addressOf(visit: { url: URL; async: boolean; prefetch: boolean }): string | null {
    return visit.async || visit.prefetch ? null : visit.url.href.replace(/#.*$/, '');
}

function focused(): HTMLElement | null {
    const active = document.activeElement;

    return active instanceof HTMLElement && active !== document.body ? active : null;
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

/** @param from what the request was made from, for one made outside a visit whose control was disabled meanwhile */
export function raiseHttpFailure(status: number, from: HTMLElement | null = null): void {
    // A second failure while the dialog is up finds focus inside the dialog.
    current = { status, returnTo: current ? current.returnTo : (focused() ?? from ?? focusedAtStart) };
    emit();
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
    // Not on start, which a visit answered by the prefetch of its press does not have.
    const offBefore = router.on('before', ({ detail: { visit } }) => {
        awaited = addressOf(visit) ?? awaited;
    });
    const offStart = router.on('start', () => {
        focusedAtStart = confirmedFrom ?? focused();
    });
    // After the failure itself is raised, so only a failure outside a visit finds it empty.
    const offFinish = router.on('finish', ({ detail: { visit } }) => {
        focusedAtStart = null;
        if (addressOf(visit) === awaited) {
            awaited = null;
        }
    });
    const offException = router.on('httpException', (event) => {
        if (event.detail.response.headers['x-inertia']) {
            return;
        }
        event.preventDefault();
        raiseHttpFailure(event.detail.response.status);
    });
    const offNetworkError = router.on('networkError', (event) => {
        if (awaited === null || (event.detail.error as { url?: string }).url !== awaited) {
            return;
        }
        // Not cancelled: a prefetch would wait for ever.
        awaited = null;
        const from = focusedAtStart;
        window.clearTimeout(unanswered);
        unanswered = window.setTimeout(() => raiseHttpFailure(0, from), LEAVING_MS);
    });
    // The other end of a visit answered by a prefetch.
    const offSuccess = router.on('success', () => {
        awaited = null;
    });
    const forget = () => window.clearTimeout(unanswered);
    window.addEventListener('pagehide', forget);

    return () => {
        offBefore();
        offSuccess();
        offStart();
        offFinish();
        offException();
        offNetworkError();
        window.removeEventListener('pagehide', forget);
        forget();
        awaited = null;
    };
}
