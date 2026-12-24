import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { installViewportRealign } from './viewport-realign';

const PAN = 240;

let viewport: EventTarget & { offsetTop: number; scale: number };
let y: number;
let scrolls: number[];
/** What a scroll does to a page left panned. */
let heed: () => void;
let uninstall: () => void;

const settle = () => vi.advanceTimersByTime(2_000);

function field(): HTMLTextAreaElement {
    const textarea = document.createElement('textarea');
    document.body.append(textarea);

    return textarea;
}

function pan(offset: number): void {
    viewport.offsetTop = offset;
    viewport.dispatchEvent(new Event('scroll'));
}

beforeEach(() => {
    vi.useFakeTimers();
    viewport = Object.assign(new EventTarget(), { offsetTop: 0, scale: 1 });
    y = 1_000;
    scrolls = [];
    heed = () => {
        viewport.offsetTop = 0;
    };
    vi.stubGlobal('visualViewport', viewport);
    vi.spyOn(window, 'scrollY', 'get').mockImplementation(() => y);
    vi.spyOn(window, 'scrollTo').mockImplementation(((to: ScrollToOptions) => {
        y = to.top ?? y;
        scrolls.push(y);
        heed();
        window.dispatchEvent(new Event('scroll'));
    }) as typeof window.scrollTo);
    uninstall = installViewportRealign();
});

afterEach(() => {
    uninstall();
    document.body.replaceChildren();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

test('a page left panned after the keyboard is scrolled to where it is seen, once', () => {
    const textarea = field();
    textarea.focus();
    pan(PAN);
    settle();
    expect(scrolls).toEqual([]);

    textarea.blur();
    settle();
    expect(scrolls).toEqual([1_000 + PAN]);
});

test('a page the browser puts back by itself is left alone', () => {
    const textarea = field();
    textarea.focus();
    pan(PAN);
    textarea.blur();
    vi.advanceTimersByTime(200);
    pan(0);
    settle();
    expect(scrolls).toEqual([]);
});

test('a scroll that changes nothing is followed by one away and back, and then no more', () => {
    heed = () => {};
    pan(PAN);
    settle();
    expect(scrolls).toEqual([1_240, 1_000, 1_240]);

    window.dispatchEvent(new Event('scroll'));
    settle();
    expect(scrolls).toHaveLength(3);
});

test('the next use of a field may be put right again', () => {
    heed = () => {};
    pan(PAN);
    settle();
    scrolls = [];
    heed = () => {
        viewport.offsetTop = 0;
    };

    const textarea = field();
    textarea.focus();
    textarea.blur();
    settle();
    expect(scrolls).toHaveLength(1);
});

test('it waits for the finger to leave the screen', () => {
    const touch = (type: string, touches: number) => document.dispatchEvent(Object.assign(new Event(type), { touches: { length: touches } }));
    touch('touchstart', 1);
    pan(PAN);
    settle();
    expect(scrolls).toEqual([]);

    touch('touchend', 0);
    settle();
    expect(scrolls).toHaveLength(1);
});

test('a pinched page and the bounce at the top are not displacements', () => {
    viewport.scale = 2;
    pan(PAN);
    settle();
    viewport.scale = 1;
    pan(-40);
    settle();
    expect(scrolls).toEqual([]);
});
