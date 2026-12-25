import { type RefObject, useLayoutEffect, useRef } from 'react';

const STEP: Record<string, number> = { ArrowRight: 1, ArrowLeft: -1 };

/**
 * Makes a toolbar one stop of the Tab key, with the left and right arrows, Home and End going between its buttons
 * (the ARIA toolbar pattern). A button marked `data-no-stop` stays out of both.
 */
export function useOneTabStop(toolbar: RefObject<HTMLElement | null>): void {
    const stop = useRef<HTMLElement | null>(null);
    const buttons = () => [...(toolbar.current?.querySelectorAll<HTMLElement>('button:not(:disabled, [data-no-stop])') ?? [])];

    // On every render, since the row's buttons change with its width.
    useLayoutEffect(() => {
        const all = buttons();
        if (stop.current === null || !all.includes(stop.current)) {
            stop.current = all[0] ?? null;
        }
        all.forEach((button) => (button.tabIndex = button === stop.current ? 0 : -1));
    });

    useLayoutEffect(() => {
        const element = toolbar.current;
        if (element === null) {
            return;
        }
        const enter = ({ target }: FocusEvent) => {
            const all = buttons();
            if (all.includes(target as HTMLElement)) {
                stop.current = target as HTMLElement;
                all.forEach((button) => (button.tabIndex = button === target ? 0 : -1));
            }
        };
        const step = (event: KeyboardEvent) => {
            const all = buttons();
            const from = all.indexOf(event.target as HTMLElement);
            if (from === -1 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
                return;
            }
            const by = STEP[event.key];
            const to = event.key === 'Home' ? 0 : event.key === 'End' ? all.length - 1 : by === undefined ? null : (from + by + all.length) % all.length;
            if (to !== null) {
                event.preventDefault();
                all[to]?.focus();
            }
        };
        element.addEventListener('focusin', enter);
        element.addEventListener('keydown', step);

        return () => {
            element.removeEventListener('focusin', enter);
            element.removeEventListener('keydown', step);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- `buttons` reads the ref alone
    }, [toolbar]);
}
