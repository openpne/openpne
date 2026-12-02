/**
 * The back/forward cache restores a document whole, without asking the server, so codes shown once
 * are wiped from the copy it stores and from the one it brings back.
 */
export function wipeOnPageCache(target: Pick<EventTarget, 'addEventListener' | 'removeEventListener'>, wipe: () => void): () => void {
    const handle = (event: Event) => {
        if ((event as PageTransitionEvent).persisted) {
            wipe();
        }
    };
    target.addEventListener('pageshow', handle);
    target.addEventListener('pagehide', handle);

    return () => {
        target.removeEventListener('pageshow', handle);
        target.removeEventListener('pagehide', handle);
    };
}
