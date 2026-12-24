import { type RefObject, useEffect, useRef } from 'react';

/**
 * Runs `drop` when the member sets out for another page; the page they leave stays mounted until that one
 * answers. Heard before the visit, since one answered by a prefetch has no start of its own.
 */
export function onLeaving(drop: () => void): () => void {
    const before = (event: Event) => {
        const { visit } = (event as CustomEvent<{ visit: { method: string; async: boolean; prefetch: boolean } }>).detail;
        // The guard on unsaved writing cancels the visit it asks about, and repeats it on a yes.
        if (!event.defaultPrevented && visit.method === 'get' && !visit.async && !visit.prefetch) {
            drop();
        }
    };
    document.addEventListener('inertia:before', before);

    return () => document.removeEventListener('inertia:before', before);
}

/**
 * While `busy`, a submit of the form around `ref` waits, and is made again by the same button once
 * the render that ends `busy` is on the page; several presses make one submit, and `data-held` marks the button. Leaving the page drops it.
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
        const drop = () => {
            held.current?.submitter?.removeAttribute('data-held');
            held.current = null;
        };
        const hold = (event: SubmitEvent) => {
            event.preventDefault();
            event.stopImmediatePropagation();
            drop();
            held.current = { form, submitter: event.submitter };
            event.submitter?.setAttribute('data-held', '');
        };
        form.addEventListener('submit', hold, true);
        const stopWatching = onLeaving(drop);

        return () => {
            form.removeEventListener('submit', hold, true);
            stopWatching();
            held.current?.submitter?.removeAttribute('data-held');
        };
    }, [ref, busy]);
}
