import { useEffect } from 'react';
import { focusPart } from '@/lib/focus-main';

/** For a part of a page that the box over the sidebar leads to, beside the `id` its address ends in (docs/internals/admin-navigation.md). */
export const foundPlace = 'scroll-mt-below-place-6 rounded-field outline-offset-8 data-found:outline-2 data-found:outline-primary';

/** Marks the part an address leads to, until the next visit. The scroll to it is Inertia's. */
export function useFoundPlace(url: string): void {
    useEffect(() => {
        const place = url.includes('#') ? document.getElementById(decodeURIComponent(url.slice(url.indexOf('#') + 1))) : null;
        // The skip link leads to the page itself.
        if (place === null || place.tagName === 'MAIN') {
            return;
        }
        place.dataset.found = '';
        focusPart(place);

        return () => {
            delete place.dataset.found;
        };
    }, [url]);
}
