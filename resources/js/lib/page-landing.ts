/**
 * Whether Inertia is between a page's answer and its commit. The page's module is loaded in that gap,
 * and a client-side write to the props (`router.replace`, `router.replaceProp`) made in it supersedes
 * the page about to be shown: the link does nothing, and a history step is left on the other page's
 * address. So a write waits for the gap to end, and goes in one call: Inertia queues a second one,
 * which can then run inside a gap that was not there when it was asked for. No event covers the gap
 * for a prefetched visit or a popstate, so it is read off the resolver they all use.
 */

let landing: Promise<void> | null = null;

const nextTask = () =>
    new Promise<void>((resolve) => {
        setTimeout(resolve);
    });

/**
 * Wraps the resolver's answer; a module that fails to load ends the gap too. Only the latest load
 * counts: the page on screen has replaced any earlier one, whose module may never arrive.
 */
export function trackPageLanding<T>(load: Promise<T>): Promise<T> {
    const landed: Promise<void> = load
        .then(nextTask, nextTask)
        // Twice: on Chrome for iOS Inertia commits from a timer it sets after this first one.
        .then(nextTask)
        .then(() => {
            if (landing === landed) {
                landing = null;
            }
        });
    landing = landed;

    return load;
}

export function isPageLanding(): boolean {
    return landing !== null;
}

/** Resolves once no page is landing; at once when none is. */
export async function pageLanded(): Promise<void> {
    while (landing !== null) {
        await landing;
    }
}
