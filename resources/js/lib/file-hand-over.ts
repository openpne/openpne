import { useSyncExternalStore } from 'react';
import { raiseHttpFailure } from '@/lib/http-exception';
import { isIos } from '@/lib/ios';
import { inAppHref, isBytesHref, isPlainClick } from '@/lib/link-target';
import { isStandalone } from '@/lib/standalone';

/** Put on a link that answers with a file at an address outside `BYTES_SEGMENTS`. */
export const FILE_LINK = { 'data-file-link': '' };

/**
 * Whether files go to the share sheet here. In an app on the iPhone's Home Screen a followed file takes
 * the whole window and iOS offers no way back, so the member has to close the app (WebKit bug 290847).
 */
export function handsFilesOver(): boolean {
    return isIos() && isStandalone() && typeof navigator.canShare === 'function';
}

export interface HandOver {
    /** Null while it is being fetched. */
    file: File | null;
    /** The link that was pressed, which Safari does not focus. */
    from: HTMLElement;
}

let current: HandOver | null = null;
let fetching: AbortController | null = null;
const listeners = new Set<() => void>();

function set(next: HandOver | null): void {
    current = next;
    listeners.forEach((listener) => listener());
}

export function useHandOver(): HandOver | null {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => current,
        () => null,
    );
}

export function dismissHandOver(): void {
    fetching?.abort();
    fetching = null;
    set(null);
}

/** The name in a Content-Disposition, whose `filename*` holds what plain `filename` cannot. */
export function dispositionName(header: string | null): string | null {
    const encoded = /filename\*=utf-8''([^;]+)/i.exec(header ?? '')?.[1];
    if (encoded !== undefined) {
        try {
            return decodeURIComponent(encoded);
        } catch {
            // The plain one follows.
        }
    }
    const plain = /filename=(?:"((?:\\.|[^"\\])*)"|([^;\s]+))/i.exec(header ?? '');

    return plain?.[1]?.replace(/\\(.)/g, '$1') ?? plain?.[2] ?? null;
}

/** Must run in a press: iOS opens the sheet only shortly after one, so a slow fetch leaves the dialog's button to be pressed. */
export async function shareHandOver(): Promise<void> {
    const held = current;
    if (held === null || held.file === null) {
        return;
    }
    try {
        await navigator.share({ files: [held.file] });
    } catch (error) {
        const name = error instanceof Error ? error.name : '';
        // The press is too long ago, or a sheet is still open: the button stays to be pressed again.
        if (name === 'NotAllowedError' || name === 'InvalidStateError') {
            return;
        }
        if (name !== 'AbortError' && current === held) {
            dismissHandOver();
            raiseHttpFailure(500, held.from, true);
        }
    }
    if (current === held) {
        dismissHandOver();
    }
}

/** A file that needs a login answers a guest as one that does not exist. */
async function loginEnded(): Promise<boolean> {
    return (await fetch('/unread-counts', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })).status === 401;
}

async function handOver(href: string, from: HTMLElement): Promise<void> {
    dismissHandOver();
    const controller = new AbortController();
    fetching = controller;
    set({ file: null, from });

    // Stays 0, which says that nothing answered, when the connection fails before or after the headers.
    let status = 0;
    try {
        // Asking for JSON makes a refusal a status rather than the login page.
        const response = await fetch(href, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
        if (response.ok) {
            if (response.headers.get('Content-Type')?.startsWith('text/html')) {
                dismissHandOver();
                window.location.assign(response.url);

                return;
            }
            const name = dispositionName(response.headers.get('Content-Disposition')) ?? href.replace(/[?#].*$/, '').split('/').pop() ?? '';
            const blob = await response.blob();
            if (!controller.signal.aborted) {
                set({ file: new File([blob], name, { type: blob.type }), from });
                await shareHandOver();
            }

            return;
        }
        status = response.status === 404 && (await loginEnded()) ? 401 : response.status;
    } catch {
        // Told below.
    }
    if (!controller.signal.aborted) {
        dismissHandOver();
        raiseHttpFailure(status, from, true);
    }
}

/** One listener for every link to a file, those inside a body's HTML included, wherever it would have opened. */
export function installFileHandOver(): void {
    document.addEventListener('click', (event) => {
        const anchor = event.target instanceof Element ? event.target.closest('a') : null;
        if (anchor === null || !isPlainClick(event) || !handsFilesOver()) {
            return;
        }
        const path = inAppHref(anchor.href, window.location.host);
        if (path === null || !(isBytesHref(path) || anchor.hasAttribute('data-file-link'))) {
            return;
        }
        event.preventDefault();
        void handOver(path, anchor);
    });
}
