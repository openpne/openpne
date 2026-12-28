import { type RefObject, useLayoutEffect } from 'react';
import { keyScroll, PAGE_BOX, pageScroll, PUT_BACK_EVENT } from '../page-box.ts';
import { COMPOSER } from './composer.ts';

/** Within this of its foot a conversation still follows what is said. */
export const NEAR_FOOT_PX = 96;

const ROUNDING_PX = 1;

/** How long a click has to follow the release that makes it. */
const CLICK_MS = 100;

/** How long after a swipe, a turn of the wheel, a key or a move of the focus a scroll is taken for theirs. */
const THEIRS_MS = 500;

/**
 * Keeps a reader near the foot of a conversation as far from it as they were, whatever changes height:
 * the box, as a phone's keyboard comes and goes, or what is in it, as a draft grows or a link card arrives.
 *
 * Not under a press, whose click would land on something else.
 *
 * @param live whether the page ends in the newest message; below any other end, more has been asked for
 */
export function useFootHeld(live: RefObject<boolean>): void {
    useLayoutEffect(() => {
        const box = document.querySelector<HTMLElement>(PAGE_BOX);
        if (box === null || typeof ResizeObserver === 'undefined') {
            return;
        }

        const page = pageScroll();
        let below = page.below();
        let height = box.clientHeight;
        let length = box.scrollHeight;
        let pressed = false;
        let owed = false;
        let taken = -Infinity;
        /** Where the box was left standing: a scroll that finds it there is the one made here. */
        let place = page.top();
        let release: ReturnType<typeof setTimeout> | undefined;

        const hold = () => {
            // An observer speaks once as it starts, which may be just after a restored place was taken up.
            if (box.clientHeight === height && box.scrollHeight === length) {
                return;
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
            place = page.top();
        };
        const onScroll = () => {
            // Told of before the observer is: the browser's doing as the heights changed, and no choice of the reader's.
            const theirs = performance.now() - taken <= THEIRS_MS && Math.abs(page.top() - place) > ROUNDING_PX;
            if (!theirs && (box.clientHeight !== height || box.scrollHeight !== length)) {
                hold();
            }
            // While a press is on, the page may be short of the foot for its sake alone.
            if (!owed) {
                below = page.below();
            }
            place = page.top();
        };
        const onPutBack = () => {
            below = page.below();
            place = page.top();
            height = box.clientHeight;
            length = box.scrollHeight;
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

        const onKey = (event: KeyboardEvent) => {
            if (keyScroll(event, 1) !== null && !(event.target instanceof Element && event.target.closest('input, textarea'))) {
                onTaken();
            }
        };
        // The browser brings what a Tab goes to into sight, often as the tabs come back for a composer just left. A tap moves
        // nothing, and with a field, or a button of the composer beside one, it is the keyboard that changes the height.
        const onFocus = ({ target }: FocusEvent) => {
            if (target instanceof Element && target.closest(`${COMPOSER}, input, textarea, [contenteditable]`) !== null) {
                taken = -Infinity;
            } else if (target instanceof Element && target.matches(':focus-visible')) {
                taken = performance.now();
            }
        };

        const observer = new ResizeObserver(hold);
        observer.observe(box);
        if (box.firstElementChild !== null) {
            observer.observe(box.firstElementChild);
        }
        box.addEventListener('scroll', onScroll, { passive: true });
        box.addEventListener(PUT_BACK_EVENT, onPutBack);
        box.addEventListener('wheel', onTaken, { passive: true });
        box.addEventListener('focusin', onFocus);
        document.addEventListener('keydown', onKey, true);
        window.addEventListener('pointerdown', onPress, true);
        window.addEventListener('pointerup', onRelease, true);
        window.addEventListener('pointercancel', onRelease, true);
        window.addEventListener('pointercancel', onTaken, true);

        return () => {
            observer.disconnect();
            clearTimeout(release);
            box.removeEventListener('scroll', onScroll);
            box.removeEventListener(PUT_BACK_EVENT, onPutBack);
            box.removeEventListener('wheel', onTaken);
            box.removeEventListener('focusin', onFocus);
            document.removeEventListener('keydown', onKey, true);
            window.removeEventListener('pointerdown', onPress, true);
            window.removeEventListener('pointerup', onRelease, true);
            window.removeEventListener('pointercancel', onRelease, true);
            window.removeEventListener('pointercancel', onTaken, true);
        };
    }, [live]);
}
