import { pageModules, pagePath } from '@/lib/page-modules';

/** The pages the bottom tabs and the menu open. */
export const PLACES = ['home/issue', 'timeline/index', 'diary/list', 'group/talk/index', 'notifications/index', 'message/conversations/index'];

/** Well after the page has shown its own pictures. */
const WAIT_MS = 3_000;

/**
 * Fetches the code of the places a member goes next while nothing else is loading, so that the first move to each does
 * not wait for it. One at a time, and not for a member who asked their browser to save data.
 */
export function preloadPlaces(load: (name: string) => unknown = (name) => pageModules[pagePath(name)]?.()): void {
    if ((navigator as { connection?: { saveData?: boolean } }).connection?.saveData) {
        return;
    }
    setTimeout(() => {
        void (async () => {
            for (const name of PLACES) {
                await load(name);
            }
        })().catch(() => {
            // Offline, or a release has replaced the files: the move itself asks again, and says what is wrong.
        });
    }, WAIT_MS);
}
