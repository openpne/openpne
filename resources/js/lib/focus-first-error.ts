import type { router as inertiaRouter } from '@inertiajs/react';

const FIELD = 'input, select, textarea, [contenteditable="true"]';

/** Whether any of it stands in the window. */
function inView(element: Element): boolean {
    const { top, bottom } = element.getBoundingClientRect();

    return bottom > 0 && top < window.innerHeight;
}

/** The control a refused element is answered in, if it can be answered: a file input at its limit is disabled. */
function control(refused: Element): HTMLElement | null {
    // A group's legend may carry a control of its own, the choice of who sees the field.
    const candidates = refused.matches('fieldset') ? [...refused.querySelectorAll(FIELD)].filter((el) => el.closest('legend') === null) : [refused];

    return (candidates.find((el) => el instanceof HTMLElement && !el.matches(':disabled')) as HTMLElement | undefined) ?? null;
}

/**
 * The first field an answer refused takes the focus, so that a reader who pressed a button at the other end of a long
 * form is brought to what has to be put right. Someone writing in the form with a refused field in view is left there.
 * An error that no field can take the focus for is brought into view.
 */
export function focusFirstError(form: HTMLFormElement): void {
    const refused = [...form.querySelectorAll('[aria-invalid="true"]')];
    const active = form.ownerDocument.activeElement;
    if (active !== null && form.contains(active) && active.matches(FIELD) && refused.some(inView)) {
        return;
    }
    for (const element of refused) {
        const field = control(element);
        if (field !== null) {
            field.focus();

            return;
        }
    }
    const said = form.querySelector('[role="alert"]');
    if (said !== null) {
        const { top, bottom } = said.getBoundingClientRect();
        if (top < 0 || bottom > window.innerHeight) {
            said.scrollIntoView({ block: 'center' });
        }
    }
}

/** Only the form that was sent is looked at: a page may hold several, and an older error still stands in another. */
export function installFocusFirstError(router: Pick<typeof inertiaRouter, 'on'>, doc: Document = document): () => void {
    let submitted: HTMLFormElement | null = null;
    let sent: HTMLFormElement | null = null;
    const onSubmit = ({ target }: Event) => {
        submitted = target instanceof HTMLFormElement ? target : null;
    };
    doc.addEventListener('submit', onSubmit, true);
    const stopBefore = router.on('before', ({ detail }) => {
        if (detail.visit.method !== 'get') {
            sent = submitted;
            submitted = null;
        }
    });
    const stopError = router.on('error', () => {
        const form = sent;
        // The page draws the errors after this event.
        setTimeout(() => {
            if (form?.isConnected) {
                focusFirstError(form);
            }
        }, 0);
    });

    return () => {
        doc.removeEventListener('submit', onSubmit, true);
        stopBefore();
        stopError();
    };
}
