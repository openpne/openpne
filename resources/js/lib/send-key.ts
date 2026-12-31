import type { Page, PendingVisit, VisitCallbacks } from '@inertiajs/core';

/**
 * Names every form the router sends, so that one sent again because its answer was lost is not written twice
 * (docs/internals/feature-modules.md, "Sent once"). The key stays with its address until an answer comes, over a reload of
 * the page too, after which the text is brought back (lib/kept-writing.ts).
 */
export const SEND_KEY_HEADER = 'X-Send-Key';

const STORED = 'openpne.send-keys';

/** Not `crypto.randomUUID`, which a site without HTTPS has not got. */
export function newSendKey(): string {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

interface Events {
    on(type: 'start', listener: (event: { detail: { visit: PendingVisit & Partial<VisitCallbacks> } }) => void): () => void;
    on(type: 'location', listener: () => void): () => void;
    on(type: 'navigate', listener: (event: { detail: { page: Page } }) => void): () => void;
}

/** What the tab kept from before a reload; nothing where the browser refuses the storage. */
function stored(): Map<string, string> {
    try {
        return new Map(Object.entries(JSON.parse(window.sessionStorage.getItem(STORED) ?? '{}') as Record<string, string>));
    } catch {
        return new Map();
    }
}

export function installSendKey(router: Events): () => void {
    const unanswered = stored();
    let shown: string | null = null;
    const store = () => {
        try {
            window.sessionStorage.setItem(STORED, JSON.stringify(Object.fromEntries(unanswered)));
        } catch {
            // It still holds for as long as the page is open.
        }
    };
    const forget = () => {
        if (unanswered.size > 0) {
            unanswered.clear();
            store();
        }
    };

    const offStart = router.on('start', ({ detail: { visit } }) => {
        if (visit.method === 'get') {
            return;
        }
        const address = visit.url.pathname;
        const key = unanswered.get(address) ?? newSendKey();
        unanswered.set(address, key);
        store();
        visit.headers = { ...visit.headers, [SEND_KEY_HEADER]: key };

        // An error page is no answer to this: what failed may have failed after the write.
        const answered = () => {
            if (unanswered.get(address) === key) {
                unanswered.delete(address);
                store();
            }
        };
        const { onSuccess, onError } = visit;
        visit.onSuccess = (page) => {
            answered();

            return onSuccess?.(page);
        };
        visit.onError = (errors) => {
            answered();

            return onError?.(errors);
        };
    });
    // The site was updated meanwhile, and the answer is a full load.
    const offLocation = router.on('location', forget);
    // On another page what was written is gone from the form, and the same words written anew are meant.
    const offNavigate = router.on('navigate', ({ detail: { page } }) => {
        const to = page.url.split(/[?#]/)[0]!;
        if (shown !== null && shown !== to) {
            forget();
        }
        shown = to;
    });

    return () => {
        offStart();
        offLocation();
        offNavigate();
    };
}
