import { xsrfHeader } from '@/lib/csrf';
import type { PageProps } from '@/types';
import { isKeeping, setKeeping, workerUrl } from './worker-url';

/**
 * The site used without a connection (docs/internals/offline.md). What is kept, and what waits to be sent, belongs to
 * public/sw-offline.js; the pages ask it. Nothing here runs for a member who has not turned it on.
 */

/** Holds the id of the member who turned it on here: someone else signing in on this device did not. */
const CHOSEN_KEY = 'openpne-offline-by';
const ANSWER_MS = 3000;
const SWAP_MS = 10_000;
const EMPTY_MS = 8000;
/** After the page has loaded what it needs itself. */
const SETTLE_MS = 3000;
const RETRY_MS = 15_000;

/** `stale` is for the device alone. */
export type OfflineMessage = { type: 'stale' } | { type: 'outbox-changed' } | { type: 'outbox-sent'; key: string; groupId: number; message: unknown };

export type Refreshed = { result: 'kept' | 'fresh'; at: number; rooms?: number } | { result: 'login' | 'off' | 'other' | 'failed' };

export function offlineSupported(): boolean {
    return window.isSecureContext && 'serviceWorker' in navigator && 'indexedDB' in window && 'caches' in window && 'locks' in navigator;
}

function chosenBy(): number | null {
    try {
        return Number(window.localStorage.getItem(CHOSEN_KEY)) || null;
    } catch {
        return null;
    }
}

const isOffline = (worker: ServiceWorker | null | undefined): worker is ServiceWorker => Boolean(worker?.scriptURL.includes('?offline'));

async function offlineWorker(): Promise<ServiceWorker | null> {
    const active = (await navigator.serviceWorker.getRegistration())?.active;

    return isOffline(active) ? active : null;
}

/** Rejects when the worker does not answer: a phone may stop one at any time. */
export async function ask<T>(message: { type: string; [field: string]: unknown }, within = ANSWER_MS): Promise<T> {
    const worker = await offlineWorker();
    if (worker === null) {
        throw new Error('no worker keeps pages here');
    }

    return new Promise<T>((resolve, reject) => {
        const { port1, port2 } = new MessageChannel();
        const timer = window.setTimeout(() => reject(new Error(`no answer to ${message.type}`)), within);
        port1.onmessage = ({ data }: MessageEvent<{ value: T } | { error: string }>) => {
            window.clearTimeout(timer);
            port1.close();
            if ('error' in data) {
                reject(new Error(data.error));
            } else {
                resolve(data.value);
            }
        };
        worker.postMessage(message, [port2]);
    });
}

const listeners = new Set<(message: OfflineMessage) => void>();
export function onOffline(listener: (message: OfflineMessage) => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}
/** For a change this page made itself, or a member it has changed to. */
export function outboxChanged(): void {
    listeners.forEach((listener) => listener({ type: 'outbox-changed' }));
}

let memberId: number | null = null;
export const keepingMember = (): number | null => (isKeeping() ? memberId : null);

/** False where the browser can send only while the site is open, as Safari and Firefox. */
let sendsAlone = false;
export const sendsWithoutPage = (): boolean => sendsAlone;

async function swapWorker(): Promise<void> {
    const registration = await navigator.serviceWorker.register(workerUrl());
    const until = Date.now() + SWAP_MS;
    while (isOffline(registration.active) !== isKeeping() && Date.now() < until) {
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    sendsAlone = 'sync' in registration;
}

/** Emptied from here where the worker does not say that it was: it is about to go, and what it left would stay for good. */
async function emptyDevice(): Promise<void> {
    try {
        await ask({ type: 'forget-all' }, EMPTY_MS);
    } catch {
        await Promise.all([caches.delete('openpne-offline-files'), caches.delete('openpne-offline-pictures')]).catch(() => {});
        await new Promise<void>((resolve) => {
            const request = indexedDB.deleteDatabase('openpne-offline');
            request.onsuccess = request.onerror = request.onblocked = () => resolve();
        });
    }
}

/** The plain worker stays only for push. */
async function backToPlain(): Promise<void> {
    if ('Notification' in window && Notification.permission === 'granted') {
        await swapWorker();
    } else {
        await (await navigator.serviceWorker.getRegistration())?.unregister();
    }
}

export async function turnOn(member: number): Promise<Refreshed> {
    window.localStorage.setItem(CHOSEN_KEY, String(member));
    memberId = member;
    setKeeping(true);
    try {
        await swapWorker();
        // Asked for so that a phone short of room does not clear it first; most browsers decide without a question.
        void navigator.storage?.persist?.();
        const refreshed = await ask<Refreshed>({ type: 'refresh', memberId: member, force: true }, 60_000);
        if (refreshed.result !== 'kept') {
            throw new Error(refreshed.result);
        }

        return refreshed;
    } catch (error) {
        await turnOff();
        throw error;
    } finally {
        outboxChanged();
    }
}

export async function turnOff(): Promise<void> {
    await emptyDevice();
    try {
        window.localStorage.removeItem(CHOSEN_KEY);
    } catch {
        // Nothing was stored where it is blocked.
    }
    setKeeping(false);
    await backToPlain();
    outboxChanged();
}

/** After what the member does at once in a row, and after the page it leads to. */
const STALE_MS = 2000;
let stale: number | undefined;

let retry: number | undefined;
let sending: Promise<void> | null = null;

/** Sends what waits, and tries again while the page is open and any is left. */
export function sendWaiting(): Promise<void> {
    if (!isKeeping()) {
        return Promise.resolve();
    }
    window.clearTimeout(retry);
    sending ??= ask<number>({ type: 'flush', xsrf: xsrfHeader() }, 200_000)
        .catch(() => 1)
        .then((waiting) => {
            sending = null;
            if (waiting > 0) {
                window.clearTimeout(retry);
                retry = window.setTimeout(() => void sendWaiting(), RETRY_MS);
            }
        });

    return sending;
}

/** One already under way may have passed the message just written. */
export const sendWaitingAfterThis = (): Promise<void> => (sending ?? Promise.resolve()).then(sendWaiting);

function catchUp(): void {
    if (!isKeeping() || document.visibilityState !== 'visible') {
        return;
    }
    void sendWaiting();
    void ask({ type: 'refresh', memberId, force: false }, 60_000).catch(() => {});
}

interface OfflineRouter {
    on(type: 'navigate', callback: (event: { detail: { page: { props: unknown } } }) => void): () => void;
}

export function installOffline(router: OfflineRouter): void {
    if (!offlineSupported()) {
        return;
    }
    let last: string | null = null;
    router.on('navigate', ({ detail: { page } }) => {
        const props = page.props as PageProps;
        const user = props.auth?.user;
        // A page of a guest, the login included, says nothing of whose device it is.
        if (!user) {
            return;
        }
        const keeps = props.enabledFeatures.offline && chosenBy() === user.id;
        const state = `${user.id}:${keeps}`;
        if (state === last) {
            return;
        }
        last = state;
        memberId = user.id;
        setKeeping(keeps);
        if (keeps) {
            void swapWorker()
                .then(() => ask({ type: 'forget-others', memberId }))
                .then(outboxChanged)
                // Tried again with the next page.
                .catch(() => (last = null));
            window.setTimeout(catchUp, SETTLE_MS);
        } else {
            void offlineWorker().then(async (worker) => {
                if (worker !== null) {
                    await emptyDevice();
                    await backToPlain();
                    outboxChanged();
                }
            });
        }
    });
    navigator.serviceWorker.addEventListener('message', ({ data }: MessageEvent<OfflineMessage | undefined>) => {
        if (data?.type === 'stale') {
            window.clearTimeout(stale);
            stale = window.setTimeout(catchUp, STALE_MS);
        } else if (data?.type === 'outbox-changed' || data?.type === 'outbox-sent') {
            listeners.forEach((listener) => listener(data));
        }
    });
    window.addEventListener('online', catchUp);
    document.addEventListener('visibilitychange', catchUp);
}
