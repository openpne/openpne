import { useEffect, useRef, type RefObject } from 'react';

/**
 * For what is pinned to an edge of the window: while it is, the browser scrolls a focused control, and the line being
 * written in a long text, clear of it. As tall as it is drawn, which larger text and a narrow window change.
 */
export function useScrollPadding<T extends HTMLElement>(edge: 'top' | 'bottom', pinned: boolean): RefObject<T | null> {
    const ref = useRef<T>(null);

    useEffect(() => {
        const element = ref.current;
        if (!pinned || element === null) {
            return;
        }
        const property = edge === 'top' ? 'scroll-padding-top' : 'scroll-padding-bottom';
        const { style } = document.documentElement;
        const observer = new ResizeObserver(() => style.setProperty(property, `${element.offsetHeight + 8}px`));
        observer.observe(element);

        return () => {
            observer.disconnect();
            style.removeProperty(property);
        };
    }, [edge, pinned]);

    return ref;
}
