import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { keyScroll, scrollByKey, tellBoxPlace } from './page-box';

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
