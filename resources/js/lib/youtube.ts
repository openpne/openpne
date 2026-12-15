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
type VisibilityEntry = IntersectionObserverEntry & { isVisible?: boolean };

export const DECISION_LIMIT_MS = 500;

export type PlayerOpening = { player: HTMLIFrameElement | null; cancel: () => void };

/**
 * A pressed player autoplays only when `vouched` holds on the browser's answer, and every other end of the wait builds it without (docs/internals/link-cards.md, "YouTube videos").
 * It takes focus unless the reader moved it elsewhere meanwhile; a rebuilt one only with `keepFocus`.
 */
export function openPlayer(box: HTMLElement, build: (autoplay: boolean) => HTMLIFrameElement | null, pressed: boolean, keepFocus: boolean): PlayerOpening {
    const from = document.activeElement;
    const opening: PlayerOpening = { player: null, cancel: () => {} };
    let observer: IntersectionObserver | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let settled = false;

    const settle = () => {
        if (!settled) {
            settled = true;
            observer?.disconnect();
            clearTimeout(timer);
        }
    };

    const join = (autoplay: boolean) => {
        if (settled) {
            return;
        }

        settle();
        const player = box.isConnected ? build(autoplay) : null;

        if (player === null) {
            return;
        }

        box.append(player);
        opening.player = player;
        const active = document.activeElement;

        if (pressed ? active === from || active === null || active === document.body : keepFocus) {
            player.focus({ preventScroll: true });
        }
    };

    opening.cancel = () => {
        settle();
        opening.player?.remove();
        opening.player = null;
    };

    if (!pressed) {
        join(false);

        return opening;
    }

    box.scrollIntoView({ block: 'nearest', behavior: 'instant' });

    if (typeof IntersectionObserver === 'undefined' || typeof IntersectionObserverEntry === 'undefined' || !('isVisible' in IntersectionObserverEntry.prototype)) {
        join(false);

        return opening;
    }

    try {
        const options: VisibilityInit = { threshold: 0.5, trackVisibility: true, delay: 100 };
        observer = new IntersectionObserver((entries) => join(vouched(box, entries[entries.length - 1] as VisibilityEntry | undefined)), options);
        observer.observe(box);
        timer = setTimeout(() => join(false), DECISION_LIMIT_MS);
    } catch {
        join(false);
    }

    return opening;
}

// The entry is from the last rendering update, so it counts only while the box still sits where it was measured; the observer clips to the layout viewport, and a pinch-zoomed or keyboard-shortened screen is the visual one.
function vouched(box: HTMLElement, entry: VisibilityEntry | undefined): boolean {
    if (entry?.isVisible !== true || document.visibilityState !== 'visible') {
        return false;
    }

    const now = box.getBoundingClientRect();
    const then = entry.boundingClientRect;

    if ([now.left - then.left, now.top - then.top, now.width - then.width, now.height - then.height].some((d) => Math.abs(d) >= 1)) {
        return false;
    }

    const shown = entry.intersectionRect;
    const view = window.visualViewport;
    const [left, top] = [Math.max(shown.left, view?.offsetLeft ?? -Infinity), Math.max(shown.top, view?.offsetTop ?? -Infinity)];
    const [right, bottom] = [Math.min(shown.right, view ? view.offsetLeft + view.width : Infinity), Math.min(shown.bottom, view ? view.offsetTop + view.height : Infinity)];

    return then.width * then.height > 0 && (Math.max(0, right - left) * Math.max(0, bottom - top)) / (then.width * then.height) > 0.5;
}
