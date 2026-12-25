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

/** Within this of its foot a conversation still follows what is said. */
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
    /** Whether the reader stood at the foot of the conversation, as of the last time the page came to rest. */
    let nearFoot = false;
    /** Whether the reader has touched the page since they turned to the composer: the place is theirs again. */
    let taken = false;
    /** The height at the last word of the keyboard, which only has to be followed as it takes more of the screen. */
    let height = viewport.height;
    /** Whether the reader is to be brought to the foot of the conversation once the keyboard stands still. */
    let atFoot = false;
    let footTimer: ReturnType<typeof setTimeout> | undefined;
    /** The composer whose field was just left. A press on its button is what takes the focus, and would miss it if it moved. */
    let leaving: Element | null = null;
    let leaveTimer: ReturnType<typeof setTimeout> | undefined;
    let pressed = false;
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
        const under = Math.round(screen.offsetHeight - viewport.offsetTop - viewport.height);

        return under > ROUNDING_PX ? under : 0;
    };
    /** How much of the conversation's end the composer hides. */
    const behind = (composer: Element): number => {
        let above = composer.previousElementSibling;
        while (above !== null && getComputedStyle(above).position !== 'static') {
            above = above.previousElementSibling;
        }

        return above === null ? 0 : above.getBoundingClientRect().bottom - composer.getBoundingClientRect().top;
    };
    const composerInUse = (): Element | null => {
        const active = document.activeElement;

        return active?.matches(FIELD) ? active.closest(COMPOSER) : null;
    };
    const standing = () => {
        const composer = composerInUse();
        nearFoot = !taken && composer !== null && behind(composer) <= NEAR_FOOT_PX;
    };
    // A scroll is the browser panning to the keyboard, or the reader's own.
    const onScroll = () => {
        if (atFoot) {
            settleFoot();
        } else {
            standing();
        }
    };
    const settleFoot = () => {
        clearTimeout(footTimer);
        footTimer = setTimeout(() => {
            if (!atFoot) {
                return;
            }
            atFoot = false;
            const composer = composerInUse();
            const hidden = composer === null || isPinched() ? 0 : behind(composer);
            if (hidden > ROUNDING_PX) {
                window.scrollBy({ top: hidden });
            }
            standing();
        }, SETTLE_MS);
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
            cover(0);
        } else if (!isPinched()) {
            cover(underKeyboard());
        }
        if (leaving !== null) {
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
            taken = false;
            standing();
            // A height left over from the last time: the same keyboard changes nothing, so no resize will tell of it.
            if (nearFoot && underKeyboard() > 0) {
                atFoot = true;
                settleFoot();
            }
        }
    };
    const onFocusOut = ({ target }: FocusEvent) => {
        atFoot = false;
        if (covered !== 0 && target instanceof Element && target.matches(FIELD)) {
            leaving = target.closest(COMPOSER);
            left();
        }
    };
    const onPress = ({ target }: PointerEvent) => {
        pressed = true;
        if (!(target instanceof Element && target.closest(COMPOSER))) {
            taken = true;
            nearFoot = false;
            atFoot = false;
        }
    };
    const onRelease = () => {
        pressed = false;
        left();
    };
    // The keyboard comes, or grows. The page may have been panned by now, so where the reader stood is asked of the time before.
    const onKeyboard = () => {
        const grown = viewport.height < height;
        height = viewport.height;
        if (grown && composerInUse() !== null && (atFoot || nearFoot)) {
            atFoot = true;
            settleFoot();
        }
    };

    const targets = [
        [viewport, 'resize', onKeyboard],
        [document, 'focusin', onFocusIn],
        [document, 'focusout', onFocusOut],
        [window, 'pointerdown', onPress],
        [window, 'pointerup', onRelease],
        [window, 'pointercancel', onRelease],
        [viewport, 'resize', update],
        [viewport, 'scroll', update],
        [window, 'scroll', update],
        [viewport, 'scroll', onScroll],
        [window, 'scroll', onScroll],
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
        [timer, footTimer, leaveTimer].forEach(clearTimeout);
        show(0);
        cover(0);
        screen?.remove();
        targets.forEach(([target, type, listener]) => target.removeEventListener(type, listener as EventListener, how(type)));
    };
}
