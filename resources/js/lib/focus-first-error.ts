import type { router as inertiaRouter } from '@inertiajs/react';

const FIELD = 'input, select, textarea, [contenteditable="true"]';

/** Whether any of it stands between the bars; a field scrolled away takes its error with it. */
function inView(element: Element): boolean {
    const { top, bottom } = element.getBoundingClientRect();

    return bottom > 0 && top < window.innerHeight;
}

/**
 * The first field an answer refused takes the focus, so that a reader who pressed a button at the other end of a long
 * form is brought to what has to be put right. Someone still in a refused field, or in one beside it, is left there.
 */
export function focusFirstError(doc: Document = document): void {
    const dialogs = doc.querySelectorAll('[role="dialog"], [role="alertdialog"]');
    const scope = dialogs[dialogs.length - 1] ?? doc;
    const refused = [...scope.querySelectorAll('[aria-invalid="true"]')];
    const first = refused[0];
    if (first === undefined) {
        return;
    }
    if (doc.activeElement?.matches(FIELD) && refused.some(inView)) {
        return;
    }
    const field = first.matches('fieldset') ? first.querySelector(FIELD) : first;
    if (field instanceof HTMLElement) {
        field.focus();
    }
}

export function installFocusFirstError(router: Pick<typeof inertiaRouter, 'on'>): () => void {
    // The page draws the errors after this event.
    return router.on('error', () => {
        setTimeout(focusFirstError, 0);
    });
}
