import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

export interface HttpFailure {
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
 * error status is left to the router, which renders it.
 */
export function installHttpExceptionHandling(): () => void {
    const offStart = router.on('start', () => {
        focusedAtStart = confirmedFrom ?? focused();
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
        raiseHttpFailure(event.detail.response.status);
    });

    return () => {
        offStart();
        offFinish();
        offException();
    };
}
