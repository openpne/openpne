import { hasCoarsePointer } from './use-coarse-pointer.ts';

/**
 * A search answers under the field it was typed in, where a phone's keyboard stands over half of the
 * results. A browser puts the keyboard away when it leaves for another document, which a search here does
 * not do, so the field is left as the search is sent. Not with a cursor: there the words can be typed on.
 */
export function installPutKeyboardAway(doc: Document = document): () => void {
    const sent = ({ target }: SubmitEvent) => {
        const field = doc.activeElement;
        if (hasCoarsePointer() && field instanceof HTMLInputElement && field.type === 'search' && field.form === target) {
            field.blur();
        }
    };
    // While it is on its way down: the page's own handler may stop it.
    doc.addEventListener('submit', sent, true);

    return () => doc.removeEventListener('submit', sent, true);
}
