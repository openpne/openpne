/** Set on `<html>` while a held mouse button is sweeping out a text selection. */
export const DRAG_SELECTING = 'data-drag-selecting';

/**
 * Marks only a sweep that has selected something, so a plain click on a row never flickers what keys on the mark.
 * A release the page never hears (a native context menu, a link dragged away) is caught by the next move with the button up.
 */
export function installDragSelect(doc: Document = document): () => void {
    const root = doc.documentElement;
    let held = false;

    const release = () => {
        held = false;
        root.removeAttribute(DRAG_SELECTING);
    };
    const down = (event: PointerEvent) => {
        if (event.pointerType === 'mouse' && event.button === 0) {
            held = true;
        }
    };
    const move = (event: PointerEvent) => {
        if (held && (event.buttons & 1) === 0) {
            release();
        }
    };
    const change = () => {
        if (held && doc.getSelection()?.isCollapsed === false) {
            root.setAttribute(DRAG_SELECTING, '');
        }
    };

    // The window's blur is listened to without capture: capturing would also hear every element
    // losing focus, which a press on the text does to the composer.
    const listeners: [EventTarget, string, EventListener, boolean][] = [
        [doc, 'pointerdown', down as EventListener, true],
        [doc, 'pointermove', move as EventListener, true],
        [doc, 'pointerup', release, true],
        [doc, 'pointercancel', release, true],
        // A native drag ends without a pointerup or pointercancel in WebKit.
        [doc, 'dragstart', release, true],
        [doc, 'selectionchange', change, false],
        [doc.defaultView ?? doc, 'blur', release, false],
    ];
    for (const [target, type, listener, capture] of listeners) {
        target.addEventListener(type, listener, capture);
    }

    return () => {
        for (const [target, type, listener, capture] of listeners) {
            target.removeEventListener(type, listener, capture);
        }
        release();
    };
}
