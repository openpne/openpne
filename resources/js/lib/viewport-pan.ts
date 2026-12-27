import { COMPOSER } from './chat/composer.ts';
import { isIos } from './ios.ts';
import { isPinched } from './use-swipe-deck.ts';

/** How long a pan has to outlast the field it was made for: iOS slides its keyboard away over about 250ms. */
const SETTLE_MS = 300;

/** How long a click has to follow the release that makes it. */
const CLICK_MS = 150;

/** Offsets are reported in fractions; less than this is not a displacement anyone sees. */
const ROUNDING_PX = 1;

/** What brings the keyboard or a picker up. */
const FIELD = [
    'input:not([type="checkbox"], [type="radio"], [type="file"], [type="range"], [type="button"], [type="submit"], [type="reset"])',
    'textarea',
    'select',
    '[contenteditable]:not([contenteditable="false"])',
].join();

/** When iOS is asked again: it may tell of its keyboard before the new height can be read. */
const ASK_AGAIN_MS = [300, 1000];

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
 * While a conversation's composer is written in, `--seen-top` and `--seen-height` say which part of the
 * screen the keyboard leaves, and the box the conversation scrolls in is laid over just that (`page-box`
 * in app.css). Nothing is scrolled for it: the page around the box has nowhere to go, and the box keeps a
 * reader at its foot by itself (lib/chat/use-foot-held.ts). Any browser whose keyboard lies over the page.
 *
 * The pan is minded on iOS only, because the whole screen is taken to be in use again: the height iOS
 * reports beside such a pan may still be the one it had above the keyboard, so it cannot say where the lower
 * edge is, and elsewhere a pan with no field in use is a page smaller than the screen it is on.
 */
export function installViewportPan(): () => void {
    const viewport = window.visualViewport;
    if (!viewport) {
        return () => {};
    }

    const ios = isIos();
    const root = document.documentElement;
    let shown = 0;
    /** Whether a pan was left over since a field was last used: it goes at the top of a page and comes back with the scroll. */
    let known = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let seen = '';
    let asking: ReturnType<typeof setTimeout>[] = [];
    /** The composer whose field was just left. A press on its button is what takes the focus, and would miss it if it moved. */
    let leaving: Element | null = null;
    let leaveTimer: ReturnType<typeof setTimeout> | undefined;
    let pressed = false;
    /** As high as what is fixed takes the screen to be: the keyboard leaves that alone, and no property says it. */
    let screen: HTMLElement | null = null;

    const see = (top: number, height: number | null) => {
        const now = height === null ? '' : `${top} ${height}`;
        if (now === seen) {
            return;
        }
        seen = now;
        if (height === null) {
            root.style.removeProperty('--seen-top');
            root.style.removeProperty('--seen-height');
        } else {
            root.style.setProperty('--seen-top', `${top}px`);
            // The strip a bar at the foot pads for lies behind the keyboard.
            root.style.setProperty('--seen-height', `calc(${height}px + env(safe-area-inset-bottom))`);
        }
    };
    /** A bar no higher than the home indicator's strip leaves the box where it is. */
    const seeAboveKeyboard = () => {
        if (screen === null) {
            screen = document.createElement('div');
            screen.ariaHidden = 'true';
            screen.style.cssText = 'position:fixed;top:0;bottom:0;left:0;width:0;visibility:hidden;pointer-events:none;padding-bottom:env(safe-area-inset-bottom)';
        }
        if (!screen.isConnected) {
            document.body.append(screen);
        }
        const strip = parseFloat(getComputedStyle(screen).paddingBottom) || 0;
        if (screen.offsetHeight - viewport.height > strip + ROUNDING_PX) {
            see(viewport.offsetTop, viewport.height);
        } else {
            see(0, null);
        }
    };
    const composerInUse = (): Element | null => {
        const active = document.activeElement;

        return active?.matches(FIELD) ? active.closest(COMPOSER) : null;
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
        const composer = composerInUse() ?? leaving;
        if (composer === null) {
            see(0, null);
        } else if (!isPinched()) {
            seeAboveKeyboard();
        }
        if (leaving !== null || !ios) {
            return;
        }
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

    const left = () => {
        clearTimeout(leaveTimer);
        if (leaving !== null && !pressed) {
            leaveTimer = setTimeout(() => {
                leaving = null;
                update();
            }, CLICK_MS);
        }
    };
    const onFocusIn = () => {
        if (composerInUse() !== null) {
            clearTimeout(leaveTimer);
            leaving = null;
            asking.forEach(clearTimeout);
            asking = ASK_AGAIN_MS.map((ms) => setTimeout(update, ms));
        }
    };
    const onFocusOut = ({ target }: FocusEvent) => {
        if (seen !== '' && target instanceof Element && target.matches(FIELD)) {
            leaving = target.closest(COMPOSER);
            left();
        }
    };
    const onPress = () => {
        pressed = true;
    };
    const onRelease = () => {
        pressed = false;
        left();
    };
    const targets = [
        [document, 'focusin', onFocusIn],
        [document, 'focusout', onFocusOut],
        [window, 'pointerdown', onPress],
        [window, 'pointerup', onRelease],
        [window, 'pointercancel', onRelease],
        [viewport, 'resize', update],
        [viewport, 'scroll', update],
        [window, 'scroll', update],
        [window, 'pageshow', update],
        [document, 'visibilitychange', update],
        [document, 'focusin', update],
        [document, 'focusout', update],
    ] as const;
    // A press is heard whatever the page does with it; an inner box's scroll is no concern of ours.
    const how = (type: string) => ({ capture: type.startsWith('pointer'), passive: true });
    targets.forEach(([target, type, listener]) => target.addEventListener(type, listener as EventListener, how(type)));
    update();

    return () => {
        [timer, leaveTimer, ...asking].forEach(clearTimeout);
        show(0);
        see(0, null);
        screen?.remove();
        targets.forEach(([target, type, listener]) => target.removeEventListener(type, listener as EventListener, how(type)));
    };
}
