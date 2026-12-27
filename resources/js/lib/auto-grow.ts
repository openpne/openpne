import { useCallback, useEffect, useLayoutEffect, useRef, type RefObject } from 'react';
import { pageScroll } from './page-box.ts';

/**
 * Hold a textarea at the height of its own text, so a chat bar rests one line tall and grows with
 * what is typed. The resting height and the ceiling stay CSS's (`min-h-*` / `max-h-*`); this only
 * ever writes the measured height, and gives it back the moment the field is empty.
 */
export function useAutoGrow(field: RefObject<HTMLTextAreaElement | null>, value: string, enabled = true): void {
    // Whether the previous render held text — the transition to empty is the moment below.
    const held = useRef(false);
    const width = useRef(0);

    useLayoutEffect(() => {
        const element = field.current;
        if (!enabled || element === null) {
            return;
        }
        // An empty box stands at its CSS height: the placeholder renders into scrollHeight, so
        // measuring here would size the bar to a wrapped placeholder instead of one line.
        if (value === '') {
            element.style.height = '';
            // iOS WebKit intermittently keeps the placeholder's box at the cleared text's
            // width until something re-lays the field out, and the reflow read between the
            // writes is what stops them coalescing.
            if (held.current) {
                const placeholder = element.placeholder;
                element.placeholder = '';
                void element.offsetWidth;
                element.placeholder = placeholder;
            }
            held.current = false;

            return;
        }
        held.current = true;
        fit(element);
        width.current = element.offsetWidth;
    }, [enabled, field, value]);

    // The same text wraps anew in another width: buttons beside it come or go with a render, or the
    // phone is turned. No ResizeObserver, which reports an error when its callback resizes what it observes.
    const refit = useCallback(() => {
        const element = field.current;
        if (enabled && element !== null && element.value !== '' && element.offsetWidth !== width.current) {
            fit(element);
            width.current = element.offsetWidth;
            showCaret(element);
        }
    }, [enabled, field]);
    useLayoutEffect(refit);
    useEffect(() => {
        window.addEventListener('resize', refit);

        return () => window.removeEventListener('resize', refit);
    }, [refit]);
}

/** Past the ceiling the text scrolls, and wrapped anew it may leave the caret out of sight. Its place is judged by its share of the text. */
function showCaret(element: HTMLTextAreaElement): void {
    const at = (element.selectionEnd / element.value.length) * element.scrollHeight;
    if (at <= element.scrollTop || at >= element.scrollTop + element.clientHeight) {
        element.scrollTop = at - element.clientHeight / 2;
    }
}

function fit(element: HTMLTextAreaElement): void {
    const page = pageScroll();
    const y = page.top();
    // Measured from nothing: an already-set height is a floor the content can never shrink under.
    element.style.height = 'auto';
    // The box is border-box, so scrollHeight — the padding box — is short by the two borders.
    element.style.height = `${element.scrollHeight + element.offsetHeight - element.clientHeight}px`;
    // WebKit takes a page at its foot up by what the box gave way while it was measured, and leaves it there.
    if (page.top() < y) {
        page.to(y);
    }
}
