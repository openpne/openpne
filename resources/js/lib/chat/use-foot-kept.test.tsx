import { cleanup, fireEvent, render } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { useFootKept } from './use-foot-kept';

const SCREEN = 600;
const TABS = 59;
const STRIP = 72;

let bar = 0;
let page = 0;
let y = 0;
let resize: () => void = () => {};
let observed: ResizeObserverOptions | undefined;

function Bar() {
    const form = useRef<HTMLFormElement>(null);
    useFootKept(form);

    return (
        <form ref={form}>
            <textarea aria-label="Message" />
            <button type="button">Attach</button>
        </form>
    );
}

const fromFoot = () => page - SCREEN - y;

function scrollTo(to: number): void {
    y = Math.min(to, page - SCREEN);
    fireEvent.scroll(window);
}

/** The bar stands in the page, so the two change together, and the browser holds the page to its foot. */
function resizeBar(...steps: number[]): void {
    const before = y;
    for (const by of steps) {
        bar += by;
        page += by;
        y = Math.min(y, page - SCREEN);
    }
    if (y !== before) {
        fireEvent.scroll(window);
    }
    resize();
}

const settle = () => vi.advanceTimersByTime(1_000);

beforeEach(() => {
    vi.useFakeTimers();
    bar = 120;
    page = 2000;
    y = page - SCREEN;
    vi.stubGlobal(
        'ResizeObserver',
        class {
            constructor(callback: () => void) {
                resize = callback;
            }
            observe(_: Element, options?: ResizeObserverOptions) {
                observed = options;
            }
            disconnect() {}
        },
    );
    vi.stubGlobal('innerHeight', SCREEN);
    vi.spyOn(window, 'scrollY', 'get').mockImplementation(() => y);
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockImplementation(() => bar);
    vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockImplementation(() => page);
    vi.spyOn(window, 'scrollTo').mockImplementation(((to: ScrollToOptions) => scrollTo(to.top ?? 0)) as typeof window.scrollTo);
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

test('a reader at the foot is back there once the tabs have come back', () => {
    render(<Bar />);

    resizeBar(20);
    resizeBar(TABS - 20);
    settle();

    expect(fromFoot()).toBe(0);
    // The tabs' room is padding: a content box would never report it.
    expect(observed?.box).toBe('border-box');
});

test('the strip leaving and the tabs coming back in one frame still end at the foot', () => {
    render(<Bar />);
    resizeBar(STRIP);
    settle();

    resizeBar(-STRIP, 40);
    expect(fromFoot()).toBe(40);
    settle();

    expect(fromFoot()).toBe(0);
});

test('nothing moves until a press that started before the bar grew has made its click', () => {
    render(<Bar />);

    fireEvent.pointerDown(document.body);
    resizeBar(TABS);
    settle();
    expect(window.scrollTo).not.toHaveBeenCalled();

    fireEvent.pointerUp(document.body);
    expect(window.scrollTo).not.toHaveBeenCalled();
    settle();

    expect(fromFoot()).toBe(0);
});

test('a scroll that sets off while the bar grows is left to finish', () => {
    render(<Bar />);

    resizeBar(TABS);
    scrollTo(y - 10);
    settle();

    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('a reader a little above the foot stays put when the tabs go and come', () => {
    render(<Bar />);
    scrollTo(y - 110);
    const place = y;

    resizeBar(-TABS);
    settle();
    resizeBar(TABS);
    settle();

    expect(y).toBe(place);
    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('a scroll to the foot while the bar grows counts, though the bar has outgrown it when it is reported', () => {
    render(<Bar />);
    scrollTo(500);

    resizeBar(20);
    y = page - SCREEN;
    bar += 20;
    page += 20;
    fireEvent.scroll(window);
    resizeBar(TABS - 40);
    settle();

    expect(fromFoot()).toBe(0);
});

test('a page of messages loaded under the reader is not scrolled past', () => {
    render(<Bar />);

    page += 900;
    resizeBar(TABS);
    settle();

    expect(window.scrollTo).not.toHaveBeenCalled();
});

test('the page holds still while the field is typed in, and follows once it is left', () => {
    const { getByLabelText, getByRole } = render(<Bar />);

    getByLabelText('Message').focus();
    resizeBar(24);
    settle();
    expect(window.scrollTo).not.toHaveBeenCalled();

    getByRole('button', { name: 'Attach' }).focus();
    resizeBar(TABS);
    settle();
    expect(fromFoot()).toBe(0);
});

test('the room for the iPhone keyboard going from under the page is no choice of the reader', () => {
    page += 300;
    y = page - SCREEN;
    render(<Bar />);
    scrollTo(y);

    // The room goes while the tabs are still coming back.
    resizeBar(20);
    page -= 300;
    y = page - SCREEN;
    // Told a frame late, with the bar taller by then.
    bar += 9;
    page += 9;
    fireEvent.scroll(window);
    resizeBar(TABS - 29);
    settle();
    expect(fromFoot()).toBe(0);

    resizeBar(STRIP);
    settle();
    expect(fromFoot()).toBe(0);
});
