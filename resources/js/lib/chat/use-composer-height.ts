import { type RefObject, useLayoutEffect } from 'react';

/**
 * Publishes the composer's height on `<main>` as `--modern-composer`, which the scroll margin of a
 * focused control and the way back to the newest message read: the bar grows with its draft and its sticker panel,
 * and neither may come to stand on it or behind it. A composer out of sight leaves the word to the bar in its place.
 */
export function useComposerHeight(composer: RefObject<HTMLElement | null>): void {
    useLayoutEffect(() => {
        const bar = composer.current;
        const main = bar?.closest('main');
        if (!bar || !main) {
            return;
        }
        const observer = new ResizeObserver(() => bar.offsetHeight > 0 && main.style.setProperty('--modern-composer', `${bar.offsetHeight}px`));
        // The tabs' room is padding, which the content box does not count.
        observer.observe(bar, { box: 'border-box' });

        return () => {
            observer.disconnect();
            main.style.removeProperty('--modern-composer');
        };
    }, [composer]);
}
