import { hasCoarsePointer } from '@/lib/use-coarse-pointer';

const TYPED_IN = 'textarea, select, input:not([type="button"], [type="submit"], [type="reset"], [type="file"], [type="checkbox"], [type="radio"], [type="range"]), [contenteditable="true"]';

/** What holds the focus; null where nothing does, as after a press on a button in Safari. */
export function focused(): HTMLElement | null {
    const active = document.activeElement;

    return active instanceof HTMLElement && active !== document.body ? active : null;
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

/**
 * After the button that takes an item off a list has gone with it: the focus goes on to the button of the item now in
 * its place, or of the last one, and with none left to `otherwise`. Call it as the item is taken off, and give the buttons `pressOnce`.
 */
export function focusAfterRemoval(list: () => ArrayLike<HTMLElement> | undefined, index: number, otherwise: () => HTMLElement | null | undefined): void {
    requestAnimationFrame(() => {
        const left = list() ?? [];
        returnFocus(left[Math.min(index, left.length - 1)] ?? otherwise() ?? null);
    });
}

/** The `onKeyDown` of such a button: a held Enter is one press, and must not go on to the button that has the focus next. */
export function pressOnce(event: { key: string; repeat: boolean; preventDefault: () => void }): void {
    if (event.key === 'Enter' && event.repeat) {
        event.preventDefault();
    }
}
