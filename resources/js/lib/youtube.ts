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

/** YouTube starts a player on its own only while more than half of it is visible. */
export function revealPlayer(frame: HTMLIFrameElement): void {
    frame.scrollIntoView({ block: 'nearest' });
    frame.focus({ preventScroll: true });
}
