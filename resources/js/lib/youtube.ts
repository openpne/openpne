/** App\LinkCard\YoutubeVideo::ID_PATTERN, checked again so nothing else reaches the player's address. */
const VIDEO_ID = /^[A-Za-z0-9_-]{11}$/;

/** YouTube's smallest player; a narrower place gets a link instead. */
export const MIN_PLAYER_WIDTH = 200;

const MAX_START = 86400;

export function isVideoId(id: unknown): id is string {
    return typeof id === 'string' && VIDEO_ID.test(id);
}

export function startSeconds(value: unknown): number | null {
    const n = typeof value === 'string' ? Number(value) : value;

    return typeof n === 'number' && Number.isInteger(n) && n > 0 ? Math.min(n, MAX_START) : null;
}

/** Only for an ID that passed isVideoId. */
export function thumbnailUrl(id: string): string {
    return `https://i.ytimg.com/vi/${id}/mqdefault.jpg`;
}

/**
 * Every attribute is set before `src`, and `src` last, so the frame never starts loading without
 * its sandbox (docs/internals/link-cards.md, "YouTube videos").
 */
export function createPlayer(doc: Document, id: string, start: number | null, title: string, autoplay: boolean): HTMLIFrameElement | null {
    if (!isVideoId(id)) {
        return null;
    }

    const frame = doc.createElement('iframe');
    frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox');
    frame.setAttribute('allow', `${autoplay ? 'autoplay; ' : ''}encrypted-media; picture-in-picture; fullscreen`);
    frame.setAttribute('allowfullscreen', '');
    frame.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
    frame.setAttribute('title', title);
    const seconds = startSeconds(start);
    frame.setAttribute('src', `https://www.youtube-nocookie.com/embed/${id}?playsinline=1${autoplay ? '&autoplay=1' : ''}${seconds === null ? '' : `&start=${seconds}`}`);

    return frame;
}

/** IntersectionObserver v2, which DOM typings do not carry yet. */
type VisibilityInit = IntersectionObserverInit & { trackVisibility: boolean; delay: number };

/**
 * Scrolls the player's reserved box into view, then resolves true only when the browser's IntersectionObserver v2
 * reports more than half of it intersecting with nothing drawn over it, and false where the browser cannot say:
 * YouTube's Required Minimum Functionality lets a player start on its own in no other case (docs/internals/link-cards.md, "YouTube videos").
 */
export function revealForAutoplay(box: HTMLElement): Promise<boolean> {
    box.scrollIntoView({ block: 'nearest', behavior: 'instant' });

    if (typeof IntersectionObserver === 'undefined' || typeof IntersectionObserverEntry === 'undefined' || !('isVisible' in IntersectionObserverEntry.prototype)) {
        return Promise.resolve(false);
    }

    const options: VisibilityInit = { threshold: 0.5, trackVisibility: true, delay: 100 };

    return new Promise((resolve) => {
        const observer = new IntersectionObserver(
            (entries) => {
                const entry = entries[entries.length - 1] as (IntersectionObserverEntry & { isVisible?: boolean }) | undefined;
                observer.disconnect();
                resolve(entry?.isVisible === true && shownShare(entry) > 0.5);
            },
            options,
        );
        observer.observe(box);
    });
}

// The observer clips to the layout viewport; a pinch-zoomed or keyboard-shortened screen is the visual one.
function shownShare(entry: IntersectionObserverEntry): number {
    const { width, height } = entry.boundingClientRect;
    const shown = entry.intersectionRect;
    const view = window.visualViewport;
    const [left, top] = [Math.max(shown.left, view?.offsetLeft ?? -Infinity), Math.max(shown.top, view?.offsetTop ?? -Infinity)];
    const [right, bottom] = [Math.min(shown.right, view ? view.offsetLeft + view.width : Infinity), Math.min(shown.bottom, view ? view.offsetTop + view.height : Infinity)];

    return width * height > 0 ? (Math.max(0, right - left) * Math.max(0, bottom - top)) / (width * height) : 0;
}
