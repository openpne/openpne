import { useEffect } from 'react';
import { focusPart } from '@/lib/focus-main';

/** For a part of a page that the box over the sidebar leads to, beside the `id` its address ends in (docs/internals/admin-navigation.md). */
export const foundPlace = 'scroll-mt-below-place-6 rounded-field outline-offset-8 data-found:outline-2 data-found:outline-primary';

let marked: HTMLElement | null = null;

function unmark(): void {
    delete marked?.dataset.found;
    marked = null;
}

/** Marks the part of this page whose `id` stands after the # and gives it the focus. */
export function markPlace(hash: string): HTMLElement | null {
    unmark();
    const place = hash.length > 1 ? document.getElementById(decodeURIComponent(hash.slice(1))) : null;
    // The skip link leads to the page itself.
    if (place === null || place.tagName === 'MAIN') {
        return null;
    }
    marked = place;
    place.dataset.found = '';
    focusPart(place);

    return place;
}

/** Marks the part an address leads to, until the next visit. The scroll to it is Inertia's. */
export function useFoundPlace(url: string): void {
    useEffect(() => {
        markPlace(hashOf(url));

        return unmark;
    }, [url]);
}

/** On a page loaded in full Inertia's own address has no # yet. */
export function hashOf(url: string): string {
    return url.includes('#') ? url.slice(url.indexOf('#')) : window.location.hash;
}
