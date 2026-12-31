/** Set on `<html>` from a press until the next key. */
export const BY_POINTER = 'data-by-pointer';

/**
 * A menu worked with the mouse gives the focus back by script, and the browser then draws `:focus-visible` as if the
 * keyboard had come there. What appears for the keyboard's sake keys on this too.
 */
export function installByPointer(doc: Document = document): () => void {
    const root = doc.documentElement;
    const press = () => root.setAttribute(BY_POINTER, '');
    const key = () => root.removeAttribute(BY_POINTER);
    doc.addEventListener('pointerdown', press, true);
    doc.addEventListener('keydown', key, true);

    return () => {
        doc.removeEventListener('pointerdown', press, true);
        doc.removeEventListener('keydown', key, true);
        key();
    };
}
