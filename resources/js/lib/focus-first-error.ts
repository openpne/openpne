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
 * form is brought to what has to be put right. Someone writing in the form with a refused field in view is left there, and
 * so is someone who has gone on to a field outside it.
 * An error that no field can take the focus for is brought into view.
 */
export function focusFirstError(form: HTMLFormElement): void {
    const refused = [...form.querySelectorAll('[aria-invalid="true"]')];
    const active = form.ownerDocument.activeElement;
    if (active !== null && active.matches(FIELD) && (!form.contains(active) || refused.some(inView))) {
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

/** The longest wait for the errors, when the page draws nothing new for them. */
const DRAWN_WITHIN_MS = 500;
/** How long an error may stand before its field is marked: the rich text editor marks itself after the page has drawn. */
const MARKED_WITHIN_MS = 100;

/** Calls back once the form shows what was refused. The page draws it after the router's event, and how soon differs by browser. */
function onceDrawn(form: HTMLFormElement, then: () => void): () => void {
    let timer: ReturnType<typeof setTimeout>;
    let said = false;
    const stop = () => {
        changes.disconnect();
        clearTimeout(timer);
    };
    const callIn = (ms: number) => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            stop();
            then();
        }, ms);
    };
    const changes = new MutationObserver(() => {
        if (form.querySelector('[aria-invalid="true"]') !== null) {
            changes.disconnect();
            // After keep-focus.ts, which gives the focus back to the send button in this same change.
            callIn(0);
        } else if (!said && form.querySelector('[role="alert"]') !== null) {
            said = true;
            callIn(MARKED_WITHIN_MS);
        }
    });
    changes.observe(form, { subtree: true, childList: true, attributes: true });
    callIn(DRAWN_WITHIN_MS);

    return stop;
}

/** Only the form that was sent is looked at: a page may hold several, and an older error still stands in another. */
export function installFocusFirstError(router: Pick<typeof inertiaRouter, 'on'>, doc: Document = document): () => void {
    let submitted: HTMLFormElement | null = null;
    let sent: HTMLFormElement | null = null;
    let stopWaiting = () => {};
    const onSubmit = ({ target }: Event) => {
        submitted = target instanceof HTMLFormElement ? target : null;
    };
    doc.addEventListener('submit', onSubmit, true);
    const stopBefore = router.on('before', ({ detail }) => {
        if (detail.visit.method !== 'get') {
            sent = submitted;
            submitted = null;
            stopWaiting();
        }
    });
    const stopError = router.on('error', () => {
        const form = sent;
        if (form !== null) {
            stopWaiting = onceDrawn(form, () => {
                if (form.isConnected) {
                    focusFirstError(form);
                }
            });
        }
    });

    return () => {
        doc.removeEventListener('submit', onSubmit, true);
        stopBefore();
        stopError();
        stopWaiting();
    };
}
