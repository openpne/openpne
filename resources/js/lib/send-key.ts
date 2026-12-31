import type { Page, PendingVisit, VisitCallbacks } from '@inertiajs/core';

/**
 * Names every form the router sends, so that one sent again because its answer was lost is not written twice
 * (docs/internals/feature-modules.md, "Sent once"). The key stays with its address until an answer comes. After a reload it
 * counts again only where the text comes back into the form: whoever writes the same anew has seen what is there.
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

/** The keys of this document's forms, and those from before a reload, which wait for their text. */
const unanswered = new Map<string, string>();
const waiting = new Map<string, string>();

/** The text a form sent without an answer is back in it. `form` is its address, a query of the page's own after it. */
export function sendKeyComesBack(form: string): void {
    const address = form.split('?')[0]!;
    const key = waiting.get(address);
    if (key !== undefined && !unanswered.has(address)) {
        unanswered.set(address, key);
    }
    waiting.delete(address);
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
    unanswered.clear();
    waiting.clear();
    stored().forEach((key, address) => waiting.set(address, key));
    let shown: string | null = null;
    const store = () => {
        try {
            window.sessionStorage.setItem(STORED, JSON.stringify(Object.fromEntries([...waiting, ...unanswered])));
        } catch {
            // It still holds for as long as the page is open.
        }
    };
    const forget = () => {
        if (unanswered.size + waiting.size > 0) {
            unanswered.clear();
            waiting.clear();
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
        waiting.delete(address);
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
