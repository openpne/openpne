import { type RefObject, useEffect } from 'react';

/** A phone's keyboard takes far more of the window than an address bar that comes or goes. */
const KEYBOARD_AT_LEAST = 120;

/** The height of the page's window, which a keyboard does not change; `innerHeight` does on some phones. */
const windowHeight = () => document.documentElement.clientHeight;

/** Scrolls until the form's send button is in what the window shows, as long as the field above it stays in as well. */
function show(field: HTMLElement): void {
    const button = field.closest('form')?.querySelector('button[type="submit"]');
    const seen = window.visualViewport;
    if (!button || !seen) {
        return;
    }
    const style = getComputedStyle(field);
    // The bottom tabs, which a keyboard covers.
    const tabs = windowHeight() - seen.height * seen.scale > KEYBOARD_AT_LEAST ? 0 : parseFloat(style.scrollMarginBottom) || 0;
    const hidden = () => button.getBoundingClientRect().bottom + tabs - (seen.offsetTop + seen.height);
    if (hidden() <= 0 || button.getBoundingClientRect().bottom + tabs - field.getBoundingClientRect().top > seen.height) {
        return;
    }
    button.scrollIntoView({ block: 'nearest' });
    // To a browser that counts what is behind the keyboard as shown, it was in view already.
    if (hidden() > 0) {
        window.scrollBy(0, hidden() + (parseFloat(style.paddingBottom) || 0));
    }
}

/**
 * Someone writing keeps the send button under their field in sight. The browser shows only the caret,
 * and a field that grows pushes the button behind a phone's keyboard. `written` is what makes the form
 * taller: the text, and what is attached; empty once it is sent.
 */
export function useSendInSight(field: RefObject<HTMLElement | null>, written: string, enabled = true): void {
    useEffect(() => {
        if (enabled && written !== '' && field.current !== null && document.activeElement === field.current) {
            show(field.current);
        }
    }, [field, written, enabled]);

    useEffect(() => {
        const viewport = window.visualViewport;
        if (!enabled || !viewport) {
            return;
        }
        let height = viewport.height;
        let whole = windowHeight();
        const resized = () => {
            const lost = height - viewport.height;
            // A window made smaller, or a phone turned, is not someone about to write: they may be reading further up.
            const sameWindow = whole === windowHeight();
            height = viewport.height;
            whole = windowHeight();
            if (sameWindow && lost > KEYBOARD_AT_LEAST && field.current !== null && document.activeElement === field.current) {
                show(field.current);
            }
        };
        viewport.addEventListener('resize', resized);

        return () => viewport.removeEventListener('resize', resized);
    }, [field, enabled]);
}
