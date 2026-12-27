import { cleanup, fireEvent, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { PUT_BACK_EVENT } from '../page-box';
import { useFootHeld } from './use-foot-held';

let box: HTMLElement;
let seen = 600;
let length = 2000;
let top = 0;
let observer: () => void;
const live = { current: true };

const below = () => length - seen - top;
/** The browser holds the box within its ends, and tells of it as of any scroll. */
const clamp = (tell = true) => {
    const held = Math.max(0, Math.min(top, length - seen));
    if (held !== top) {
        top = held;
        if (tell) {
            fireEvent.scroll(box);
        }
    }
};
const change = (to: { seen?: number; length?: number }) => {
    seen = to.seen ?? seen;
    length = to.length ?? length;
    clamp();
    observer();
};
const scroll = (to: number) => {
    top = to;
    fireEvent.scroll(box);
};

beforeEach(() => {
    vi.useFakeTimers();
    [seen, length, top, live.current] = [600, 2000, 1400, true];
    document.body.innerHTML = '<div data-page-box><div><a href="#">link</a><form data-composer><textarea></textarea></form></div></div>';
    box = document.querySelector('[data-page-box]')!;
    vi.spyOn(box, 'clientHeight', 'get').mockImplementation(() => seen);
    vi.spyOn(box, 'scrollHeight', 'get').mockImplementation(() => length);
    vi.spyOn(box, 'scrollTop', 'get').mockImplementation(() => top);
    box.scrollTo = vi.fn((to: ScrollToOptions) => {
        top = to.top ?? 0;
        clamp(false);
        fireEvent.scroll(box);
    }) as unknown as typeof box.scrollTo;
    vi.stubGlobal(
        'ResizeObserver',
        class {
            constructor(callback: () => void) {
                observer = callback;
            }
            observe() {}
            disconnect() {}
        },
    );
    renderHook(() => useFootHeld(live));
});

afterEach(() => {
    cleanup();
    document.body.replaceChildren();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

test('a reader put further up by Back, as a message lands before the scroll is told of, is left there', () => {
    top = 700;
    fireEvent(box, new Event(PUT_BACK_EVENT));

    length = 2100;
    fireEvent.scroll(box);
    observer();
    expect(top).toBe(700);
});

test('a reader at the foot stays there as the keyboard comes and goes, time after time', () => {
    for (let time = 0; time < 3; time++) {
        change({ seen: 260 });
        expect(below()).toBe(0);
        change({ seen: 600 });
        expect(below()).toBe(0);
    }
});

test('and as what stands there grows and shrinks', () => {
    change({ length: 2060 });
    expect(below()).toBe(0);
    change({ length: 1990 });
    expect(below()).toBe(0);
});

test('one a little above it keeps that distance, and one further up their place', () => {
    scroll(1350);
    change({ seen: 260 });
    expect(below()).toBe(50);

    scroll(900);
    change({ seen: 600 });
    change({ length: 2100 });
    expect(top).toBe(900);
});

test('a scroll the browser makes as the heights change is no choice of the reader', () => {
    // Told of before the observer speaks, with the keyboard already up.
    top = 1390;
    [seen, length] = [260, 1990];
    fireEvent.scroll(box);
    expect(below()).toBe(0);
});

const link = () => document.querySelector('a')!;
const field = () => document.querySelector('textarea')!;

test.each([
    ['a turn of the wheel', () => void fireEvent.wheel(box)],
    ['a Tab to a link', () => link().focus()],
    ['a scroll key', () => void fireEvent.keyDown(document.body, { key: 'PageUp' })],
])('one the reader makes at that moment is: %s', (_, act) => {
    act();
    top = 1000;
    length = 2060;
    fireEvent.scroll(box);
    observer();
    expect(top).toBe(1000);
});

test('what is typed is no such key, and the field once turned to brings its keyboard', () => {
    link().focus();
    field().focus();
    fireEvent.keyDown(field(), { key: ' ' });
    [top, length, seen] = [1390, 1990, 260];
    fireEvent.scroll(box);
    expect(below()).toBe(0);
});

test('a foot that goes on moving after a move of the focus is followed all the way', () => {
    vi.mocked(box.scrollTo).mockImplementation(((to: ScrollToOptions) => {
        top = to.top ?? 0;
    }) as typeof box.scrollTo);
    link().focus();
    // Each frame, the scroll made in the last one is told of with the page grown again.
    for (let frame = 0; frame < 5; frame++) {
        length += 12;
        observer();
        length += 3;
        fireEvent.scroll(box);
    }
    expect(below()).toBe(0);
});

test('a place taken up before the observer first speaks is left alone', () => {
    top = 500;
    observer();
    fireEvent.scroll(box);
    expect(top).toBe(500);
});

test('nothing moves under a press until its click is made', () => {
    fireEvent.pointerDown(document.body);
    change({ length: 2060 });
    expect(box.scrollTo).not.toHaveBeenCalled();
    fireEvent.pointerUp(document.body);
    expect(box.scrollTo).not.toHaveBeenCalled();
    vi.advanceTimersByTime(100);
    expect(below()).toBe(0);
});

test('a press that becomes a swipe gives the page to the reader', () => {
    fireEvent.pointerDown(document.body);
    change({ length: 2060 });
    fireEvent.pointerCancel(document.body);
    scroll(1000);
    vi.advanceTimersByTime(100);
    expect(top).toBe(1000);
});

test('a page of newer messages does not run past its reader, though the keyboard still brings the foot up', () => {
    live.current = false;
    change({ length: 3000 });
    expect(top).toBe(1400);
    scroll(2400);
    change({ seen: 260 });
    expect(below()).toBe(0);
});

test('what the Tab key reaches stays where the browser brings it, though the bar above the tabs changes height then', () => {
    scroll(1346);
    const link = box.firstElementChild!.appendChild(document.createElement('button'));
    link.focus();
    top = 1390;
    length = 1999;
    fireEvent.scroll(box);
    observer();
    expect(top).toBe(1390);
});

test('while a field the Tab key reaches keeps the foot in sight above its keyboard', () => {
    box.firstElementChild!.appendChild(document.createElement('textarea')).focus();
    top = 1390;
    [seen, length] = [260, 1990];
    fireEvent.scroll(box);
    expect(below()).toBe(0);
});
