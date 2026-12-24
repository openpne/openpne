import { type RefObject, useEffect, useRef } from 'react';

/**
 * While `busy`, a submit of the form around `ref` waits, and is made again by the same button once
 * the render that ends `busy` is on the page; several presses make one submit, and `data-held` marks the button. Unmounting drops it.
 */
export function useSubmitHold(ref: RefObject<HTMLElement | null>, busy: boolean): void {
    const held = useRef<{ form: HTMLFormElement; submitter: HTMLElement | null } | null>(null);

    useEffect(() => {
        if (!busy) {
            const again = held.current;
            held.current = null;
            const button = again?.submitter ?? null;
            // A button gone or switched off since (the body emptied meanwhile) would not take a press now either.
            if (again !== null && (button === null || (button.isConnected && !button.matches(':disabled')))) {
                again.form.requestSubmit(button);
            }

            return;
        }
        const form = ref.current?.closest('form');
        // Without requestSubmit a held submit could not be made again.
        if (!form || typeof form.requestSubmit !== 'function') {
            return;
        }
        // On the way down, so React's own listener at the root never hears of a held one.
        const hold = (event: SubmitEvent) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            held.current?.submitter?.removeAttribute('data-held');
            held.current = { form, submitter: event.submitter };
            event.submitter?.setAttribute('data-held', '');
        };
        form.addEventListener('submit', hold, true);

        return () => {
            form.removeEventListener('submit', hold, true);
            held.current?.submitter?.removeAttribute('data-held');
        };
    }, [ref, busy]);
}
