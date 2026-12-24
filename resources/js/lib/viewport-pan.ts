import { isIos } from './ios.ts';
import { isPinched } from './use-swipe-deck.ts';

/** How long a pan has to outlast the field it was made for: iOS slides its keyboard away over about 250ms. */
const SETTLE_MS = 300;

/** Offsets are reported in fractions; less than this is not a displacement anyone sees. */
const ROUNDING_PX = 1;

/** What brings the keyboard or a picker up. */
const FIELD = [
    'input:not([type="checkbox"], [type="radio"], [type="file"], [type="range"], [type="button"], [type="submit"], [type="reset"])',
    'textarea',
    'select',
    '[contenteditable]:not([contenteditable="false"])',
].join();

/**
 * iOS pans the visual viewport over the page to keep a focused field above its keyboard, and since
 * iOS 26 may leave it panned once the keyboard is gone (https://bugs.webkit.org/show_bug.cgi?id=297779),
 * through navigations too: every fixed or sticky bar then stands that much too high, with the page
 * showing below it.
 *
 * `--viewport-pan` says how far, and what is pinned to an edge of the screen counts it in (`top-screen`
 * and its kin in app.css). The page itself is not scrolled: WebKit counts the pan in `scrollY`, and iOS
 * may well pan again on the next scroll.
 *
 * iOS only, because the whole screen is taken to be in use again: the height iOS reports beside such a
 * pan may still be the one it had above the keyboard, so it cannot say where the lower edge is, and
 * elsewhere a pan with no field in use is a page smaller than the screen it is on.
 */
export function installViewportPan(): () => void {
    const viewport = window.visualViewport;
    if (!viewport || !isIos()) {
        return () => {};
    }

    const root = document.documentElement;
    let shown = 0;
    /** Whether a pan was left over since a field was last used: it goes at the top of a page and comes back with the scroll. */
    let known = false;
    let timer: ReturnType<typeof setTimeout> | undefined;

    const show = (pan: number) => {
        known ||= pan !== 0;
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
    const settled = () => show(viewport.offsetTop > ROUNDING_PX ? viewport.offsetTop : 0);
    const update = () => {
        clearTimeout(timer);
        if (document.activeElement?.matches(FIELD)) {
            // What the pan is for.
            known = false;
            show(0);
        } else if (isPinched()) {
            // Panned by the reader, over bars that stay where they stood.
        } else if (known || viewport.offsetTop <= ROUNDING_PX) {
            settled();
        } else {
            // It may be the keyboard still leaving.
            timer = setTimeout(settled, SETTLE_MS);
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
