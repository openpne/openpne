import { type RefObject, useEffect } from 'react';

/** Room for the fractions a scroll position and a height are rounded by. */
const ROUNDING_PX = 2;

/** How long the bar has to stand still, and how long a click has to follow the release that makes it. */
const SETTLE_MS = 100;

const fromFoot = (): number => document.documentElement.scrollHeight - window.innerHeight - window.scrollY;

/**
 * Brings a reader at the foot of a conversation back to it once the bar standing on it has changed
 * height, since the list ends behind the bar and its last message would stay out of sight: the
 * phone's tabs come back under the composer once the message is sent, a picked file adds its strip.
 *
 * Only once the bar and the pointer are at rest: the press that leaves the field is what brings the
 * tabs back, and a list that moved under it would take its click. And not while the field is typed
 * in: scrolling the page under iOS's keyboard pan shoves the sticky bar around.
 */
export function useFootKept(bar: RefObject<HTMLElement | null>): void {
    useEffect(() => {
        const element = bar.current;
        if (element === null || typeof ResizeObserver === 'undefined') {
            return;
        }

        let height = element.offsetHeight;
        let y = window.scrollY;
        let page = document.documentElement.scrollHeight;
        // What the reader last chose; a bar that grows leaves them off the foot without a scroll.
        let atFoot = fromFoot() <= ROUNDING_PX;
        let pressed = false;
        let settling: ReturnType<typeof setTimeout> | null = null;

        const settle = () => {
            settling = null;
            const typing = document.activeElement instanceof HTMLTextAreaElement && element.contains(document.activeElement);
            // What the bar covers is never more than its own height; a longer way down is a page of messages just loaded.
            if (atFoot && !typing && !pressed && fromFoot() > ROUNDING_PX && fromFoot() <= element.offsetHeight) {
                window.scrollTo({ top: document.documentElement.scrollHeight });
            }
        };
        const restart = () => {
            if (settling !== null) {
                clearTimeout(settling);
            }
            settling = setTimeout(settle, SETTLE_MS);
        };

        const observer = new ResizeObserver(() => {
            if (element.offsetHeight !== height) {
                height = element.offsetHeight;
                restart();
            }
        });
        const onScroll = () => {
            const up = window.scrollY < y;
            y = window.scrollY;
            // Taken up by a page that got shorter, as the room for iOS's keyboard goes: no choice of the reader's either.
            const shorter = document.documentElement.scrollHeight < page;
            page = document.documentElement.scrollHeight;
            if (up && shorter) {
                restart();

                return;
            }
            // A scroll to the foot is reported a frame late, when a bar on the move has already gone past it.
            const moving = settling !== null || element.offsetHeight !== height;
            if (fromFoot() <= (!up && moving ? element.offsetHeight : ROUNDING_PX)) {
                atFoot = true;
            } else if (up && element.offsetHeight >= height) {
                // A bar that has just shrunk pulls the page up by itself, which is no choice of the reader's.
                atFoot = false;
            }
        };
        const onPress = () => {
            pressed = true;
        };
        const onRelease = () => {
            pressed = false;
            restart();
        };

        // The tabs' room is padding, which the content box does not count.
        observer.observe(element, { box: 'border-box' });
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('pointerdown', onPress, true);
        window.addEventListener('pointerup', onRelease, true);
        window.addEventListener('pointercancel', onRelease, true);

        return () => {
            observer.disconnect();
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('pointerdown', onPress, true);
            window.removeEventListener('pointerup', onRelease, true);
            window.removeEventListener('pointercancel', onRelease, true);
            if (settling !== null) {
                clearTimeout(settling);
            }
        };
    }, [bar]);
}
