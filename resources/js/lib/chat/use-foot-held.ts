import { type RefObject, useLayoutEffect, useRef } from 'react';
import { PAGE_BOX, pageScroll } from '../page-box.ts';

/** Within this of its foot a conversation still follows what is said. */
export const NEAR_FOOT_PX = 96;

const ROUNDING_PX = 1;

/** How long a click has to follow the release that makes it. */
const CLICK_MS = 100;

/** How long after a swipe, a turn of the wheel or a Tab a scroll is taken for theirs. */
const THEIRS_MS = 500;

/**
 * Keeps a reader near the foot of a conversation as far from it as they were, whatever changes height:
 * the box, as a phone's keyboard comes and goes, or what is in it, as a draft grows or a link card arrives.
 *
 * Not under a press, whose click would land on something else.
 *
 * @param live whether the page ends in the newest message; below any other end, more has been asked for
 * @return whether the reader has been put further up with the scroll still to be told of, as Back does a frame ahead
 */
export function useFootHeld(live: RefObject<boolean>): RefObject<() => boolean> {
    const putFurtherUp = useRef<() => boolean>(() => false);

    useLayoutEffect(() => {
        const box = document.querySelector<HTMLElement>(PAGE_BOX);
        if (box === null || typeof ResizeObserver === 'undefined') {
            return;
        }

        const page = pageScroll();
        let below = page.below();
        let top = page.top();
        let height = box.clientHeight;
        let length = box.scrollHeight;
        let pressed = false;
        let owed = false;
        let taken = -Infinity;
        let release: ReturnType<typeof setTimeout> | undefined;

        // Further than the browser itself takes the page up as the heights change.
        const movedUp = () =>
            page.top() < Math.min(top, Math.min(length, box.scrollHeight) - Math.max(height, box.clientHeight)) - ROUNDING_PX;
        putFurtherUp.current = movedUp;

        const hold = () => {
            // An observer speaks once as it starts, which may be just after a restored place was taken up.
            if (box.clientHeight === height && box.scrollHeight === length) {
                return;
            }
            if (movedUp()) {
                below = page.below();
                top = page.top();
            }
            const resized = box.clientHeight !== height;
            height = box.clientHeight;
            length = box.scrollHeight;
            if (below > NEAR_FOOT_PX || (!live.current && !resized)) {
                return;
            }
            if (pressed) {
                owed = true;

                return;
            }
            owed = false;
            if (Math.abs(page.below() - below) > ROUNDING_PX) {
                page.to(page.top() + page.below() - below);
            }
        };
        const onScroll = () => {
            // Told of before the observer is: the browser's doing as the heights changed, and no choice of the reader's.
            if (performance.now() - taken > THEIRS_MS && (box.clientHeight !== height || box.scrollHeight !== length)) {
                hold();
            }
            // While a press is on, the page may be short of the foot for its sake alone.
            if (!owed) {
                below = page.below();
            }
            top = page.top();
        };
        const onPress = () => {
            clearTimeout(release);
            pressed = true;
        };
        const onRelease = () => {
            clearTimeout(release);
            release = setTimeout(() => {
                pressed = false;
                if (owed) {
                    height = -1;
                    hold();
                }
            }, CLICK_MS);
        };
        // The finger, or the wheel, takes the page itself.
        const onTaken = () => {
            owed = false;
            taken = performance.now();
        };

        // The Tab key too, as the browser brings what it reached into sight. Not a field, whose keyboard is what changes the height.
        const onFocus = ({ target }: FocusEvent) => {
            if (target instanceof HTMLElement && target.matches(':focus-visible:not(input, textarea, [contenteditable])')) {
                taken = performance.now();
            }
        };

        const observer = new ResizeObserver(hold);
        observer.observe(box);
        if (box.firstElementChild !== null) {
            observer.observe(box.firstElementChild);
        }
        box.addEventListener('scroll', onScroll, { passive: true });
        box.addEventListener('wheel', onTaken, { passive: true });
        box.addEventListener('focusin', onFocus);
        window.addEventListener('pointerdown', onPress, true);
        window.addEventListener('pointerup', onRelease, true);
        window.addEventListener('pointercancel', onRelease, true);
        window.addEventListener('pointercancel', onTaken, true);

        return () => {
            observer.disconnect();
            clearTimeout(release);
            box.removeEventListener('scroll', onScroll);
            box.removeEventListener('wheel', onTaken);
            box.removeEventListener('focusin', onFocus);
            window.removeEventListener('pointerdown', onPress, true);
            window.removeEventListener('pointerup', onRelease, true);
            window.removeEventListener('pointercancel', onRelease, true);
            window.removeEventListener('pointercancel', onTaken, true);
        };
    }, [live]);

    return putFurtherUp;
}
