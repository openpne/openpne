/**
 * A conversation scrolls in a box of its own, laid over the part of the screen that is seen (AppShell,
 * `page-box` in app.css); every other page scrolls the window.
 */
export const PAGE_BOX = '[data-page-box]';

export interface PageScroll {
    top: () => number;
    /** How much of the page lies below what is seen. */
    below: () => number;
    to: (top: number) => void;
    /** What fires `scroll`. */
    source: HTMLElement | Window;
}

export function pageScroll(): PageScroll {
    const box = document.querySelector<HTMLElement>(PAGE_BOX);
    if (box === null) {
        const root = document.documentElement;

        return {
            top: () => window.scrollY,
            below: () => root.scrollHeight - window.innerHeight - window.scrollY,
            to: (top) => window.scrollTo({ top }),
            source: window,
        };
    }

    return {
        top: () => box.scrollTop,
        below: () => box.scrollHeight - box.clientHeight - box.scrollTop,
        to: (top) => box.scrollTo({ top }),
        source: box,
    };
}

/** How a scroll key moves the box, given how much of it is seen; null where it is not one. */
export function keyScroll({ key, shiftKey }: Pick<KeyboardEvent, 'key' | 'shiftKey'>, seen: number): number | null {
    const page = seen * 0.875;
    switch (key) {
        case 'ArrowDown':
            return 40;
        case 'ArrowUp':
            return -40;
        case 'PageDown':
            return page;
        case 'PageUp':
            return -page;
        case ' ':
            return shiftKey ? -page : page;
        case 'End':
            return Infinity;
        case 'Home':
            return -Infinity;
        default:
            return null;
    }
}

/** A browser scrolls the window by key where nothing holds the focus, and the window has nowhere to go here. */
export function scrollByKey(event: KeyboardEvent): void {
    const box = document.querySelector<HTMLElement>(PAGE_BOX);
    if (box === null || event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || document.activeElement !== document.body) {
        return;
    }
    const by = keyScroll(event, box.clientHeight);
    if (by !== null) {
        event.preventDefault();
        box.scrollTo({ top: Math.min(Math.max(box.scrollTop + by, 0), box.scrollHeight) });
    }
}
