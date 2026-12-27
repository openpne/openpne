/** Focuses the page's own content, without a scroll. */
export function focusMain(): void {
    const main = document.querySelector('main');
    if (main === null) {
        return;
    }
    // Focusable only for this moment: left so, a press on any text of the page would focus it.
    main.tabIndex = -1;
    main.addEventListener('blur', () => main.removeAttribute('tabindex'), { once: true });
    main.focus({ preventScroll: true });
}
