/** Focuses the page's own content, without a scroll. */
export function focusMain(): void {
    const main = document.querySelector('main');
    if (main !== null) {
        focusPart(main);
    }
}

/** Focuses a part of the page that is no control, without a scroll. */
export function focusPart(part: HTMLElement): void {
    // Focusable only for this moment: left so, a press on any text of it would focus it.
    part.tabIndex = -1;
    part.addEventListener('blur', () => part.removeAttribute('tabindex'), { once: true });
    part.focus({ preventScroll: true });
}
