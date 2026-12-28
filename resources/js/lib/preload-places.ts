import type { router as inertiaRouter } from '@inertiajs/react';
import { fetchAhead } from '@/lib/page-modules';
import type { PageProps } from '@/types';

/** What the bottom tabs open, then what a member goes on to from there, then what the menu opens. A site may have either of the two home pages at the top. */
export const PLACES = ['home/issue', 'community/list', 'diary/feed', 'notifications/index', 'group/talk/index', 'diary/show', 'timeline/index', 'message/conversations/index', 'dashboard'];

/** A page has mostly shown its pictures by then. */
const WAIT_MS = 3_000;

/**
 * Fetches the code of the places a member goes next, so that the first move to each does not wait for it. One at a
 * time, and only while no visit is under way, which on a slow line it would hold up; not at all for a member who asked
 * their browser to save data.
 */
export function preloadPlaces(router: Pick<typeof inertiaRouter, 'on'>, ahead: (name: string) => Promise<boolean> = fetchAhead): void {
    if ((navigator as { connection?: { saveData?: boolean } }).connection?.saveData) {
        return;
    }
    const left = [...PLACES];
    let signedIn = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let run = 0;

    const stop = () => {
        run++;
        clearTimeout(timer);
    };
    const fetchLeft = async () => {
        const mine = ++run;
        while (mine === run && left.length > 0) {
            // Offline, or a release has replaced the files: the others would only fail as well.
            if (!(await ahead(left[0]!))) {
                left.length = 0;
            }
            left.shift();
        }
    };
    const wait = () => {
        stop();
        if (signedIn && left.length > 0) {
            timer = setTimeout(() => void fetchLeft(), WAIT_MS);
        }
    };
    router.on('start', stop);
    router.on('finish', wait);
    router.on('navigate', (event) => {
        signedIn = Boolean((event.detail.page.props as Partial<PageProps>).auth?.user);
        wait();
    });
}
