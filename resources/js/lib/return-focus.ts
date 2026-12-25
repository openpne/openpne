import { hasCoarsePointer } from '@/lib/use-coarse-pointer';

const TYPED_IN = 'textarea, select, input:not([type="button"], [type="submit"], [type="reset"], [type="file"], [type="checkbox"], [type="radio"], [type="range"]), [contenteditable="true"]';

/** What an overlay was opened from: what holds the focus as it opens. */
export function focusHolder(): HTMLElement | null {
    return document.activeElement instanceof HTMLElement ? document.activeElement : null;
}

/**
 * Gives the focus back as an overlay closes, and says whether it was taken. Under a finger a field to type
 * in does not get it, since the soft keyboard would come up with it.
 */
export function returnFocus(to: HTMLElement | null): boolean {
    if (to === null || !to.isConnected || (hasCoarsePointer() && to.matches(TYPED_IN))) {
        return false;
    }
    to.focus({ preventScroll: true });

    return document.activeElement === to;
}
