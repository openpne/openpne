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

/**
 * Scrolls the player's reserved box into view and says whether more than half of it then shows on screen,
 * uncovered: YouTube's Required Minimum Functionality lets a player start on its own in no other case
 * (docs/internals/link-cards.md, "YouTube videos").
 */
export function revealForAutoplay(box: HTMLElement): boolean {
    box.scrollIntoView({ block: 'nearest', behavior: 'instant' });

    return shownShare(box) > 0.5;
}

const SAMPLES = 10;

// What the browser would hit at each point of a grid: off screen, clipped by a scrolling box or under a bar all miss.
function shownShare(box: HTMLElement): number {
    const rect = box.getBoundingClientRect();
    let shown = 0;

    for (let i = 0; i < SAMPLES; i++) {
        for (let j = 0; j < SAMPLES; j++) {
            const hit = box.ownerDocument.elementFromPoint(rect.left + ((i + 0.5) * rect.width) / SAMPLES, rect.top + ((j + 0.5) * rect.height) / SAMPLES);
            shown += hit !== null && box.contains(hit) ? 1 : 0;
        }
    }

    return shown / (SAMPLES * SAMPLES);
}
