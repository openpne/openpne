import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { installPlaceReturn, keepFromBeingPutBack, keyScroll, PUT_BACK_EVENT, scrollByKey, tellBoxPlace } from './page-box';

let box: HTMLElement;

beforeEach(() => {
    document.body.innerHTML = '<div data-page-box><button></button></div>';
    box = document.querySelector('[data-page-box]')!;
    vi.spyOn(box, 'clientHeight', 'get').mockReturnValue(800);
    vi.spyOn(box, 'scrollHeight', 'get').mockReturnValue(5000);
    box.scrollTop = 2000;
    box.scrollTo = vi.fn() as unknown as typeof box.scrollTo;
    document.addEventListener('keydown', scrollByKey);
});

afterEach(() => {
    document.removeEventListener('keydown', scrollByKey);
    document.body.replaceChildren();
});

const press = (key: string, on: Element = document.body, init: KeyboardEventInit = {}) =>
    on.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init }));

test('a scroll key moves the box by what it moves a window by', () => {
    expect(['PageDown', 'PageUp', ' ', 'ArrowDown', 'ArrowUp', 'a'].map((key) => keyScroll({ key, shiftKey: false }, 800))).toEqual([700, -700, 700, 40, -40, null]);
    expect(keyScroll({ key: ' ', shiftKey: true }, 800)).toBe(-700);

    press('PageUp');
    press('Home');
    press('End');
    expect(vi.mocked(box.scrollTo).mock.calls).toEqual([[{ top: 1300 }], [{ top: 0 }], [{ top: 5000 }]]);
});

test('the keys for either end of a page go there', () => {
    press('Home', document.body, { ctrlKey: true });
    press('End', document.body, { ctrlKey: true });
    press('ArrowUp', document.body, { metaKey: true });
    press('ArrowDown', document.body, { metaKey: true });
    press('ArrowDown', document.body, { ctrlKey: true });
    expect(vi.mocked(box.scrollTo).mock.calls).toEqual([[{ top: 0 }], [{ top: 5000 }], [{ top: 0 }], [{ top: 5000 }]]);
});

test('after a scroll of the window the box tells of its place, and only then', () => {
    const heard = vi.fn();
    box.addEventListener('scroll', heard);
    window.addEventListener('scroll', tellBoxPlace, true);
    document.dispatchEvent(new Event('scroll', { bubbles: true }));
    expect(heard).toHaveBeenCalledOnce();
    document.querySelector('button')!.dispatchEvent(new Event('scroll'));
    expect(heard).toHaveBeenCalledOnce();
    window.removeEventListener('scroll', tellBoxPlace, true);
});

test('not one with a modifier, nor one pressed on something', () => {
    press('ArrowUp', document.body, { altKey: true });
    const button = document.querySelector('button')!;
    button.focus();
    press(' ', button);
    expect(box.scrollTo).not.toHaveBeenCalled();
});

test('a control of the header over the box leaves the keys to the box, apart from the one that presses it', () => {
    document.body.insertAdjacentHTML('afterbegin', '<header><button></button></header>');
    const button = document.querySelector<HTMLElement>('header button')!;
    button.focus();
    press(' ', button);
    expect(box.scrollTo).not.toHaveBeenCalled();
    press('PageUp', button);
    expect(vi.mocked(box.scrollTo).mock.calls).toEqual([[{ top: 1300 }]]);
});

test('the box is put back to a place on a return in the history or a reload, and not after a visit or a read', () => {
    const frames: FrameRequestCallback[] = [];
    vi.stubGlobal('requestAnimationFrame', (frame: FrameRequestCallback) => frames.push(frame));
    let navigate: (type: string) => void = () => {};
    installPlaceReturn({
        on: (_name: string, listener: (event: { detail: { type: string } }) => void) => {
            navigate = (type) => listener({ detail: { type } });
        },
    } as unknown as Parameters<typeof installPlaceReturn>[0]);
    const scrollTo = vi.fn((left: ScrollToOptions | number, top?: number) => {
        box.scrollTop = typeof left === 'number' ? top! : left.top!;
    });
    box.scrollTo = scrollTo as unknown as typeof box.scrollTo;
    keepFromBeingPutBack(box);
    const told = vi.fn();
    box.addEventListener(PUT_BACK_EVENT, told);
    // As Inertia does it: the frame is asked for, and then the page is told of.
    const placed = (type?: string) => {
        scrollTo.mockClear();
        frames.push(() => box.scrollTo(0, 300));
        if (type !== undefined) {
            navigate(type);
        }
        frames.splice(0).forEach((frame) => frame(0));

        return scrollTo.mock.calls.length === 1;
    };

    expect(placed('history')).toBe(true);
    expect(placed()).toBe(false);
    expect(placed('initial')).toBe(true);
    expect(placed('visit')).toBe(false);

    // The second return found the box in its place already.
    expect(told).toHaveBeenCalledTimes(1);
    scrollTo.mockClear();
    for (const top of [300, 500]) {
        frames.push(() => box.scrollTo(0, top));
        navigate('history');
    }
    frames.splice(0).forEach((frame) => frame(0));
    expect(scrollTo).toHaveBeenLastCalledWith(0, 500);

    box.scrollTo({ top: 40 });
    expect(scrollTo).toHaveBeenLastCalledWith({ top: 40 });
    vi.unstubAllGlobals();
});
