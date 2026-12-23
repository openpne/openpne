import { type RefObject, useLayoutEffect } from 'react';

/**
 * Publishes the composer's height on `<main>` as `--modern-composer`, which the scroll margin of a
 * focused control reads: the bar grows with its draft, and a control must not come to rest behind it.
 */
export function useComposerHeight(composer: RefObject<HTMLElement | null>): void {
    useLayoutEffect(() => {
        const bar = composer.current;
        const main = bar?.closest('main');
        if (!bar || !main) {
            return;
        }
        const observer = new ResizeObserver(() => main.style.setProperty('--modern-composer', `${bar.offsetHeight}px`));
        observer.observe(bar);

        return () => {
            observer.disconnect();
            main.style.removeProperty('--modern-composer');
        };
    }, [composer]);
}
