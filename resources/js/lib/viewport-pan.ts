import { isPinched } from './use-swipe-deck.ts';

/** How long a pan has to outlast the field it was made for: iOS slides its keyboard away over about 250ms. */
const SETTLE_MS = 300;

/** Offsets are reported in fractions; less than this is not a displacement anyone sees. */
const ROUNDING_PX = 1;

/** What brings the keyboard or a picker up. A frame may hold a field of its own. */
const FIELD = 'input:not([type="checkbox"], [type="radio"], [type="file"]), textarea, select, iframe, [contenteditable]:not([contenteditable="false"])';

/**
 * iOS pans the visual viewport over the page to keep a focused field above its keyboard, and since
 * iOS 26 may leave it panned once the keyboard is gone (https://bugs.webkit.org/show_bug.cgi?id=297779),
 * through navigations too: every fixed or sticky bar then stands that much too high, with the page
 * showing below it.
 *
 * `--viewport-pan` says how far, and what is pinned to an edge of the screen counts it in (`top-screen`
 * and its kin in app.css). The page itself is not scrolled: WebKit counts the pan in `scrollY` and
 * Chromium does not, and iOS may well pan again on the next scroll.
 */
export function installViewportPan(): () => void {
    const viewport = window.visualViewport;
    if (!viewport) {
        return () => {};
    }

    const root = document.documentElement;
    let shown = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;

    const show = (pan: number) => {
        if (pan === shown) {
            return;
        }
        shown = pan;
        if (pan === 0) {
            root.style.removeProperty('--viewport-pan');
        } else {
            root.style.setProperty('--viewport-pan', `${pan}px`);
        }
    };
    const leftOver = (): number => {
        // A field in use is what the pan is for, and a pinched page is panned by the reader.
        if (isPinched() || document.activeElement?.matches(FIELD)) {
            return 0;
        }

        return viewport.offsetTop > ROUNDING_PX ? viewport.offsetTop : 0;
    };
    const update = () => {
        clearTimeout(timer);
        const pan = leftOver();
        // Followed at once where the bars already stand by it; a new one may be the keyboard still leaving.
        if (pan === 0 || shown !== 0) {
            show(pan);
        } else {
            timer = setTimeout(() => show(leftOver()), SETTLE_MS);
        }
    };

    const targets = [
        [viewport, 'resize'],
        [viewport, 'scroll'],
        [window, 'scroll'],
        [window, 'pageshow'],
        [document, 'visibilitychange'],
        [document, 'focusin'],
        [document, 'focusout'],
    ] as const;
    targets.forEach(([target, type]) => target.addEventListener(type, update, { passive: true }));
    update();

    return () => {
        clearTimeout(timer);
        show(0);
        targets.forEach(([target, type]) => target.removeEventListener(type, update));
    };
}
