import { useEffect, useSyncExternalStore } from 'react';

/** What a search page's box holds, for the tabs above it: the frame that draws them is outside the page. */
let current: string | null = null;
const listeners = new Set<() => void>();

const set = (draft: string | null) => {
    current = draft;
    listeners.forEach((listener) => listener());
};

const subscribe = (listener: () => void) => {
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
    };
};

/** Called by the page that owns the box. */
export function useSearchDraft(text: string): void {
    useEffect(() => {
        set(text);
        return () => set(null);
    }, [text]);
}

/** Null when no search page is open. */
export const useCurrentSearchDraft = (): string | null => useSyncExternalStore(subscribe, () => current, () => null);

/** `href` with its query replaced by the draft. */
export function searchHref(href: string, param: string, draft: string): string {
    const path = href.replace(/\?.*/, '');

    return draft === '' ? path : `${path}?${param}=${encodeURIComponent(draft)}`;
}
