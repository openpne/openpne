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

/** As far from the foot as a conversation still follows what is said. */
const NEAR_FOOT_PX = 96;

/** The bar a conversation is written in (components/compose/chat-composer.tsx). */
const COMPOSER = '[data-composer]';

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
 * The other way about, iOS may bring its keyboard up and pan nothing, and a conversation's composer, at the
 * foot of the screen, is then behind it. While that is written in, `--viewport-keyboard` is how much of
 * the screen's foot is out of sight, whatever iOS has panned, and the composer stands above it.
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
    let covered = 0;
    /** Whether the reader was at the foot of the conversation when they turned to its composer. */
    let atFoot = false;
    /** As high as what is fixed takes the screen to be: the keyboard leaves that alone, and no property says it. */
    let screen: HTMLElement | null = null;

    const cover = (height: number) => {
        if (height === covered) {
            return;
        }
        covered = height;
        if (height === 0) {
            root.style.removeProperty('--viewport-keyboard');
        } else {
            root.style.setProperty('--viewport-keyboard', `${height}px`);
        }
    };
    const underKeyboard = (): number => {
        if (screen === null) {
            screen = document.createElement('div');
            screen.ariaHidden = 'true';
            screen.style.cssText = 'position:fixed;top:0;bottom:0;left:0;width:0;visibility:hidden;pointer-events:none';
        }
        if (!screen.isConnected) {
            document.body.append(screen);
        }
        const height = Math.round(screen.offsetHeight - viewport.offsetTop - viewport.height);

        return height > ROUNDING_PX ? height : 0;
    };
    /** What was said last would stay behind the keyboard, where iOS has not panned to it. */
    const toFoot = () => {
        if (atFoot) {
            atFoot = false;
            window.scrollTo({ top: root.scrollHeight });
        }
    };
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
        const field = document.activeElement?.matches(FIELD) ? document.activeElement : null;
        if (field === null) {
            cover(0);
        }
        if (field !== null) {
            // What the pan is for.
            known = false;
            show(0);
            if (!isPinched() && field.closest(COMPOSER)) {
                cover(underKeyboard());
                if (covered !== 0) {
                    timer = setTimeout(toFoot, SETTLE_MS);
                }
            }
        } else if (isPinched()) {
            // Panned by the reader, over bars that stay where they stood.
        } else if (known || viewport.offsetTop <= ROUNDING_PX) {
            settled();
        } else {
            // It may be the keyboard still leaving.
            timer = setTimeout(settled, SETTLE_MS);
        }
    };

    const turnTo = ({ target }: FocusEvent) => {
        atFoot = target instanceof Element && target.closest(COMPOSER) !== null && window.innerHeight + window.scrollY >= root.scrollHeight - NEAR_FOOT_PX;
    };
    // The place is the reader's again.
    const letGo = () => {
        atFoot = false;
    };
    document.addEventListener('focusin', turnTo);
    document.addEventListener('touchstart', letGo, { passive: true });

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
        cover(0);
        screen?.remove();
        document.removeEventListener('focusin', turnTo);
        document.removeEventListener('touchstart', letGo);
        targets.forEach(([target, type]) => target.removeEventListener(type, update));
    };
}
