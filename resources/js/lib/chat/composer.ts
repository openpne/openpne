/** The bar a conversation is written in (components/compose/chat-composer.tsx). */
export const COMPOSER = '[data-composer]';

/** How much of the conversation's end the composer hides; below zero is room between the two. */
export function behindComposer(composer: Element): number {
    const end = endAbove(composer);

    return end === null ? 0 : end - composer.getBoundingClientRect().top;
}

/**
 * How much of the conversation's end is out of sight, behind the composer or below what the keyboard
 * leaves of the screen. Null unless the composer is written in with a keyboard up.
 */
export function outOfSightWhileTyping(): number | null {
    const viewport = window.visualViewport;
    const composer = document.activeElement?.closest(COMPOSER) ?? null;
    if (!viewport || composer === null || viewport.scale > 1.01 || document.documentElement.clientHeight - viewport.height < KEYBOARD_PX) {
        return null;
    }

    const end = endAbove(composer);
    if (end === null) {
        return null;
    }

    // Against the page, since engines differ in whether a rect counts the pan of the visual viewport.
    const seenTo = document.documentElement.getBoundingClientRect().top + viewport.pageTop + viewport.height;

    return end - Math.min(composer.getBoundingClientRect().top, seenTo);
}

/** Less than any soft keyboard, more than a browser's own bars come and go by. */
const KEYBOARD_PX = 120;

function endAbove(composer: Element): number | null {
    let above = composer.previousElementSibling;
    while (above !== null && getComputedStyle(above).position !== 'static') {
        above = above.previousElementSibling;
    }

    return above === null ? null : above.getBoundingClientRect().bottom;
}
