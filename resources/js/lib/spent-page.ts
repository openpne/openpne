import type { Page } from '@inertiajs/core';

/**
 * The options of a write that ends the page it is sent from: a form whose post is made, or a post that is
 * deleted. What the site answers with takes that page's place in the history, or Back would show an empty
 * form, which reads as if nothing had been posted, or the deleted post once more.
 *
 * Inertia says no `navigate` for a visit that replaces, as if the same page were still there. Another one is,
 * and what follows the pages (the announcer, the error dialog, the reload after a long absence) has to know which.
 */
export function spent(): { replace: true; onSuccess: (page: Page) => void } {
    const from = window.location.pathname;

    return {
        replace: true,
        onSuccess: (page) => {
            // A refusal answers with the page it came from.
            if (new URL(page.url, window.location.href).pathname !== from) {
                document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page, type: 'replace' } }));
            }
        },
    };
}
