import type { router as inertiaRouter } from '@inertiajs/react';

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

/** What the keys would scroll the window from: nothing in focus, or a control of the header over the box. Space presses that one. */
function keysAreForPage(box: HTMLElement, { key }: KeyboardEvent): boolean {
    const active = document.activeElement;

    return active === document.body || (key !== ' ' && active !== null && active.closest('header') !== null && !box.contains(active));
}

/** The window has nowhere to go here, so what would scroll it by key scrolls the box. */
export function scrollByKey(event: KeyboardEvent): void {
    const box = document.querySelector<HTMLElement>(PAGE_BOX);
    // Ctrl or Cmd is a part of the key for either end of a page, and else makes it a shortcut.
    const toEnd = (event.ctrlKey && /^(Home|End)$/.test(event.key)) || (event.metaKey && /^Arrow(Up|Down)$/.test(event.key));
    if (box === null || event.defaultPrevented || event.altKey || ((event.ctrlKey || event.metaKey) && !toEnd) || !keysAreForPage(box, event)) {
        return;
    }
    const by = event.metaKey ? (event.key === 'ArrowUp' ? -Infinity : Infinity) : keyScroll(event, box.clientHeight);
    if (by !== null) {
        event.preventDefault();
        box.scrollTo({ top: Math.min(Math.max(box.scrollTop + by, 0), box.scrollHeight) });
    }
}

/** A count, not a flag: a second return may come before the frame of the first. */
let returning = 0;

/** Told of right after Inertia has asked for the next frame to put a place back, so that this one's comes after it. */
export function installPlaceReturn(router: Pick<typeof inertiaRouter, 'on'>): void {
    router.on('navigate', ({ detail: { type } }) => {
        if (type === 'visit') {
            return;
        }
        returning++;
        requestAnimationFrame(() => {
            returning--;
        });
    });
}

/**
 * Fired on the box as it is put back to another place. The `scroll` of that comes a frame later, and what is drawn before it would
 * find the reader where the page opened.
 */
export const PUT_BACK_EVENT = 'openpne:put-back';

/**
 * Inertia notes the place of every scroll region as it draws a page and puts it back a frame or more later, not only
 * on a return in the history but after each read in the background too, such as the unread counts. A reader who
 * moved in between would be taken back.
 * It alone scrolls by two numbers.
 */
export function keepFromBeingPutBack(box: HTMLElement): void {
    const scrollTo = box.scrollTo.bind(box) as (...to: unknown[]) => void;
    box.scrollTo = (...to: [ScrollToOptions?] | [number, number]) => {
        const { scrollTop } = box;
        if (to.length < 2 || returning > 0) {
            scrollTo(...to);
        }
        if (to.length === 2 && box.scrollTop !== scrollTop) {
            box.dispatchEvent(new Event(PUT_BACK_EVENT));
        }
    };
}

/**
 * Inertia keeps the place of the box from its last `scroll`, but hears those of all the page as one: the window
 * coming back to its top, as a visit in the history does, would hide the one by which the box took its place.
 */
export function tellBoxPlace({ target }: Event): void {
    if (target === document) {
        document.querySelector(PAGE_BOX)?.dispatchEvent(new Event('scroll'));
    }
}
