/** Before each further try. A host with few PHP processes is busy with the page's other pictures meanwhile. */
const PAUSES_MS = [1000, 5000];

/** A try that neither loads nor fails holds up the others no longer than this. */
const PATIENCE_MS = 15_000;

interface Failed {
    img: HTMLImageElement;
    address: string;
    dueAt: number;
}

/** Those that will be loaded once more. */
const waiting = new WeakSet<HTMLImageElement>();

/** Whether a picture that has just failed gets another try, for whoever would show something else in its place. */
export const isLoadedAgain = (img: HTMLImageElement): boolean => waiting.has(img);

const wait = (ms: number) => new Promise<void>((done) => setTimeout(done, ms));

/** What the browser chose to load, or null for a picture that is not this site's own. */
function ownAddress(img: HTMLImageElement): string | null {
    const address = img.currentSrc || img.src;

    return address.startsWith(`${window.location.origin}/`) ? address : null;
}

function loadAgain(img: HTMLImageElement): Promise<void> {
    return new Promise((done) => {
        const over = () => {
            clearTimeout(patience);
            img.removeEventListener('load', over);
            img.removeEventListener('error', over);
            done();
        };
        const patience = setTimeout(over, PATIENCE_MS);
        img.addEventListener('load', over);
        img.addEventListener('error', over);
        // One in a list may be told to wait until it is near the window, and would hold up the rest.
        img.loading = 'eager';
        // Setting either to what it is loads a picture that failed once more.
        if (img.srcset !== '') {
            img.srcset = img.getAttribute('srcset') ?? '';
        } else {
            img.src = img.getAttribute('src') ?? '';
        }
    });
}

/**
 * Loads a picture of the site's own again that failed (docs/internals/images.md, "A picture that did not come").
 * One at a time: a page of many asks for them all at once, which is what the host refused.
 */
export function installRetryImages(): void {
    const tries = new WeakMap<HTMLImageElement, { address: string; count: number }>();
    const failed: Failed[] = [];
    let running = false;

    const run = async () => {
        running = true;
        for (let next = failed.shift(); next !== undefined; next = failed.shift()) {
            await wait(Math.max(0, next.dueAt - Date.now()));
            waiting.delete(next.img);
            if (next.img.isConnected && ownAddress(next.img) === next.address) {
                await loadAgain(next.img);
            }
        }
        running = false;
    };

    const add = (img: HTMLImageElement) => {
        const address = ownAddress(img);
        if (address === null) {
            return;
        }
        const before = tries.get(img);
        const count = before?.address === address ? before.count : 0;
        const pause = PAUSES_MS[count];
        if (pause === undefined) {
            return;
        }
        tries.set(img, { address, count: count + 1 });
        waiting.add(img);
        failed.push({ img, address, dueAt: Date.now() + pause });
        if (!running) {
            void run();
        }
    };

    // An error of a picture does not bubble.
    document.addEventListener('error', ({ target }) => target instanceof HTMLImageElement && add(target), true);
    // Those of a page made by the server can have failed before this script ran.
    for (const img of document.querySelectorAll('img')) {
        if (img.complete && img.naturalWidth === 0) {
            add(img);
        }
    }
}
