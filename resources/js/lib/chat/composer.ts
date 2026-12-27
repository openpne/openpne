/** The bar a conversation is written in (components/compose/chat-composer.tsx). */
export const COMPOSER = '[data-composer]';

/** Where its messages end. Marked, not looked for beside the composer: what wraps either may change. */
const END = '[data-conversation-end]';

/** How much of the conversation's end the composer hides; below zero is room between the two. */
export function behindComposer(composer: Element): number {
    const end = endOfConversation();

    return end === null ? 0 : end - composer.getBoundingClientRect().top;
}

/**
 * How much of the conversation's end is out of sight, behind the composer or below what the keyboard
 * leaves of the screen. Null unless the composer is written in with a keyboard up.
 */
export function outOfSightWhileTyping(): number | null {
    const viewport = window.visualViewport;
    const composer = document.activeElement?.closest(COMPOSER) ?? null;
    const root = document.documentElement;
    // What lib/viewport-pan.ts has measured counts however low it is, since the page is longer by it.
    const keyboard = root.style.getPropertyValue('--viewport-keyboard') !== '' || root.clientHeight - (viewport?.height ?? 0) >= KEYBOARD_PX;
    if (!viewport || composer === null || viewport.scale > 1.01 || !keyboard) {
        return null;
    }

    const end = endOfConversation();
    if (end === null) {
        return null;
    }

    // Against the page, since engines differ in whether a rect counts the pan of the visual viewport.
    const seenTo = document.documentElement.getBoundingClientRect().top + viewport.pageTop + viewport.height;

    return end - Math.min(composer.getBoundingClientRect().top, seenTo);
}

/** Less than any soft keyboard, more than a browser's own bars come and go by. */
const KEYBOARD_PX = 120;

const endOfConversation = (): number | null => document.querySelector(END)?.getBoundingClientRect().bottom ?? null;
