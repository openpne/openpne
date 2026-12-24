import { isPinched } from './use-swipe-deck.ts';

/** How long the viewport and the page have to stand still: iOS slides its keyboard away over about 250ms. */
const SETTLE_MS = 300;

/** Offsets are reported in fractions; less than this is not a displacement anyone sees. */
const ROUNDING_PX = 1;

/** What brings the keyboard or a picker up. A frame may hold a field of its own. */
const FIELD = 'input:not([type="checkbox"], [type="radio"], [type="file"]), textarea, select, iframe, [contenteditable]:not([contenteditable="false"])';

/**
 * iOS pans the visual viewport over the page to keep a focused field above its keyboard, and since
 * iOS 26 may leave it panned once the keyboard is gone (https://bugs.webkit.org/show_bug.cgi?id=297779):
 * every fixed or sticky bar then stands that much too high, with the page showing below it.
 *
 * Scrolling the page to where the reader already sees it takes the pan out without moving anything
 * but the bars. If that changes nothing, a scroll away and back makes the browser place them again.
 * Two tries for each displacement, so a browser that heeds neither is not scrolled forever.
 */
export function installViewportRealign(): () => void {
    const viewport = window.visualViewport;
    if (!viewport) {
        return () => {};
    }

    let tries = 0;
    /** Where the reader saw the page at the first try, until they scroll on from it. */
    let seen: number | null = null;
    let touching = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let frame = 0;

    const scroll = (top: number) => window.scrollTo({ top, left: window.scrollX, behavior: 'instant' });

    const settled = () => {
        // A field in use is what the pan is for, and a pinched page is panned by the reader.
        if (touching || isPinched() || document.activeElement?.matches(FIELD)) {
            return;
        }
        const offset = viewport.offsetTop;
        if (offset <= ROUNDING_PX) {
            tries = 0;
            seen = null;

            return;
        }
        if (tries === 2) {
            return;
        }

        tries += 1;
        const to = seen ?? window.scrollY + offset;
        seen = to;
        if (tries === 1) {
            scroll(to);
        } else {
            scroll(Math.max(0, to - offset));
            frame = requestAnimationFrame(() => scroll(to));
        }
        // A scroll the browser takes for no move at all sends no event to look again on.
        restart();
    };
    const restart = () => {
        clearTimeout(timer);
        timer = setTimeout(settled, SETTLE_MS);
    };
    const onTouch = (event: TouchEvent) => {
        touching = event.touches.length > 0;
        seen = null;
        restart();
    };
    // A keyboard that opens again may leave a displacement of its own.
    const onFocusIn = () => {
        tries = 0;
        seen = null;
    };

    viewport.addEventListener('resize', restart);
    viewport.addEventListener('scroll', restart);
    window.addEventListener('scroll', restart, { passive: true });
    document.addEventListener('focusin', onFocusIn);
    document.addEventListener('focusout', restart);
    const touches = ['touchstart', 'touchend', 'touchcancel'] as const;
    touches.forEach((type) => document.addEventListener(type, onTouch, { capture: true, passive: true }));

    return () => {
        clearTimeout(timer);
        cancelAnimationFrame(frame);
        viewport.removeEventListener('resize', restart);
        viewport.removeEventListener('scroll', restart);
        window.removeEventListener('scroll', restart);
        document.removeEventListener('focusin', onFocusIn);
        document.removeEventListener('focusout', restart);
        touches.forEach((type) => document.removeEventListener(type, onTouch, { capture: true }));
    };
}
