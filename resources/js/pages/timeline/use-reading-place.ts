import { router } from '@inertiajs/react';
import { type RefObject, useEffect, useLayoutEffect, useRef } from 'react';
import { isPageLanding, pageLanded } from '@/lib/page-landing';
import { requestUnreadRefresh } from '@/lib/unread-refresh';
import type { TimelinePostEntry } from './types';

const SETTLE_MS = 200;
const PLACE_KEY = 'timeline-reading-place';

/** Where the reply named by the address stood in the view; a reload draws a shorter page, whose old offset is another reply's. */
interface Place {
    url: string;
    top: number;
}

let keptHere = false;

function keep(place: Place): void {
    keptHere = true;
    try {
        sessionStorage.setItem(PLACE_KEY, JSON.stringify(place));
    } catch {
        // A browser that stores nothing reloads to about the same place.
    }
}

/** The place the page kept before it was loaded anew, once: from here on the offset Inertia notes is right again. */
function takePlace(): Place | null {
    try {
        const place = JSON.parse(sessionStorage.getItem(PLACE_KEY) ?? 'null') as Place | null;
        sessionStorage.removeItem(PLACE_KEY);

        return !keptHere && place !== null && place.url === window.location.pathname + window.location.search ? place : null;
    } catch {
        return null;
    }
}

/** The first row that is not wholly above what the header leaves in view; the last one when all are. */
function rowBeingRead(list: HTMLElement): HTMLElement | null {
    const rows = [...list.children] as HTMLElement[];

    return rows.find((row) => row.getBoundingClientRect().bottom > parseFloat(getComputedStyle(row).scrollMarginTop || '0') + 1) ?? rows.at(-1) ?? null;
}

/**
 * Holds a reader's place in a thread they have read more of. Back draws one window again and not all
 * that was read in, so from the first load on the address names the reply being read, and the window
 * that comes back is around it (docs/internals/timeline.md, "A window of the replies").
 */
export function useReadingPlace(list: RefObject<HTMLElement | null>, postId: number, replies: TimelinePostEntry[], landedOn: number | null, generation: string): void {
    const drawn = useRef({ generation, count: replies.length });
    const grown = useRef(false);
    const first = replies[0]?.id;
    const last = replies.at(-1)?.id;

    useLayoutEffect(() => {
        const before = drawn.current;
        drawn.current = { generation, count: replies.length };
        if (before.generation === generation) {
            if (replies.length > before.count) {
                grown.current = true;
                // Reading them spent their notifications.
                requestUnreadRefresh();
            }
            return;
        }
        grown.current = false;
        if (landedOn !== null && replies.length < before.count) {
            document.getElementById(`timeline-${landedOn}`)?.scrollIntoView();
        }
    }, [generation, first, last, replies.length, landedOn]);

    // A login on the way keeps the address and drops its fragment.
    useEffect(() => {
        const place = takePlace();
        if (landedOn === null) {
            return;
        }
        if (place !== null) {
            // Inertia asks for a frame to put its old offset back and then fires this event: the next callback asked for comes after it.
            const off = router.on('navigate', () => {
                off();
                requestAnimationFrame(() => {
                    const row = document.getElementById(`timeline-${landedOn}`);
                    if (row !== null) {
                        window.scrollBy(0, row.getBoundingClientRect().top - place.top);
                    }
                });
            });

            return off;
        }
        let left = false;
        // Inertia takes a new page to its top after the page is on screen.
        void pageLanded().then(() => {
            if (!left && window.location.search !== '' && window.location.hash === '' && window.scrollY === 0) {
                document.getElementById(`timeline-${landedOn}`)?.scrollIntoView();
            }
        });

        return () => {
            left = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- once, for the address the page was opened at
    }, []);

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const settled = () => {
            // Back at the top the post is what is read, and a reply in the address would take the reader off it.
            const atPost = window.scrollY === 0;
            if (isPageLanding() || !(grown.current || (atPost && window.location.search !== ''))) {
                return;
            }
            const row = atPost || list.current === null ? null : rowBeingRead(list.current);
            const url = row === null ? `/timeline/${postId}` : `/timeline/${postId}?reply=${row.id.replace('timeline-', '')}`;
            if (row !== null) {
                keep({ url, top: row.getBoundingClientRect().top });
            }
            if (window.location.pathname + window.location.search !== url) {
                router.replace({ url, preserveScroll: true, preserveState: true });
            }
        };
        const scrolled = () => {
            clearTimeout(timer);
            timer = setTimeout(settled, SETTLE_MS);
        };
        window.addEventListener('scroll', scrolled, { passive: true });

        return () => {
            clearTimeout(timer);
            window.removeEventListener('scroll', scrolled);
        };
    }, [list, postId]);
}
