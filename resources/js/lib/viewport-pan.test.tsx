import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cn } from './utils';
import { installViewportPan } from './viewport-pan';

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X)';

const SCREEN = 852;
const KEYBOARD = 390;
const COMPOSER = 60;
/** Where the last message ends for a reader at the foot of a long conversation. */
const FOOT = SCREEN - COMPOSER;

let viewport: EventTarget & { offsetTop: number; height: number; scale: number };
let uninstall: () => void;

const settle = () => vi.advanceTimersByTime(1_000);
const covered = () => document.documentElement.style.getPropertyValue('--viewport-keyboard');
const shown = () => document.documentElement.style.getPropertyValue('--viewport-pan');

function add(tag: 'button' | 'textarea'): HTMLElement {
    const element = document.createElement(tag);
    document.body.append(element);

    return element;
}

function pan(offset: number): void {
    viewport.offsetTop = offset;
    viewport.dispatchEvent(new Event('scroll'));
}

/** A conversation whose last message ends `end` px below the top of the screen, with its composer's natural place under it. */
function conversation(end: number) {
    const list = document.createElement('div');
    list.dataset.conversationEnd = '';
    const pill = document.createElement('div');
    pill.style.position = 'sticky';
    const form = document.createElement('form');
    form.dataset.composer = '';
    const field = document.createElement('textarea');
    const send = document.createElement('button');
    form.append(field, send);
    document.body.append(list, pill, form);
    let scrolled = 0;
    let raised = 0;
    const rect = (top: number, bottom: number) => ({ top, bottom }) as DOMRect;
    list.getBoundingClientRect = () => rect(0, end - scrolled);
    form.getBoundingClientRect = () => {
        const lowest = SCREEN - (Number.parseInt(covered()) || 0) - COMPOSER - raised;

        return rect(Math.min(end - scrolled, lowest), 0);
    };
    const scrollBy = vi.fn((to: ScrollToOptions) => {
        scrolled += to.top ?? 0;
    });
    vi.stubGlobal('scrollBy', scrollBy);

    /** The browser moves the composer up over the list. */
    const panFirst = (by: number) => {
        raised = by;
    };

    return { field, send, scrollBy, panFirst };
}

function keyboard(height: number, panned = 0): void {
    viewport.height = SCREEN - height;
    viewport.offsetTop = panned;
    viewport.dispatchEvent(new Event('resize'));
}

beforeEach(() => {
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(SCREEN);
    vi.useFakeTimers();
    viewport = Object.assign(new EventTarget(), { offsetTop: 0, height: SCREEN, scale: 1 });
    vi.stubGlobal('visualViewport', viewport);
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(IPHONE);
    uninstall = installViewportPan();
});

afterEach(() => {
    uninstall();
    document.body.replaceChildren();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

test('a pan counts only once the field it was made for is left', () => {
    const field = add('textarea');
    field.focus();
    pan(240);
    settle();
    expect(shown()).toBe('');

    field.blur();
    settle();
    expect(shown()).toBe('240px');

    field.focus();
    expect(shown()).toBe('');
});

test('a pan the browser takes back by itself never shows', () => {
    const field = add('textarea');
    field.focus();
    pan(240);
    field.blur();
    vi.advanceTimersByTime(200);
    expect(shown()).toBe('');
    pan(0);
    settle();
    expect(shown()).toBe('');
});

test('one left over is followed as it changes, and comes back with the scroll at once', () => {
    pan(240);
    settle();
    pan(100);
    expect(shown()).toBe('100px');
    pan(0);
    expect(shown()).toBe('');
    pan(90);
    expect(shown()).toBe('90px');
});

test('what takes the focus without a keyboard leaves it standing', () => {
    pan(240);
    settle();
    add('button').focus();
    expect(shown()).toBe('240px');
    const slider = document.createElement('input');
    slider.type = 'range';
    document.body.append(slider);
    slider.focus();
    expect(shown()).toBe('240px');
});

test('a pinched page and the bounce at the top are no such pan', () => {
    viewport.scale = 2;
    pan(240);
    settle();
    viewport.scale = 1;
    pan(-40);
    settle();
    expect(shown()).toBe('');
});

test('a pinch does not move what already stands by a pan', () => {
    pan(240);
    settle();
    viewport.scale = 2;
    pan(300);
    settle();
    expect(shown()).toBe('240px');
});

test('only iOS leaves a pan behind', () => {
    uninstall();
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Linux; Android 16)');
    uninstall = installViewportPan();
    pan(240);
    settle();
    expect(shown()).toBe('');
});

test('a composer the keyboard came up over stands above it, with what was said last', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    expect(covered()).toBe('');
    keyboard(KEYBOARD);
    expect(covered()).toBe('390px');
    settle();
    expect(scrollBy).toHaveBeenCalledExactlyOnceWith({ top: KEYBOARD });

    field.blur();
    settle();
    expect(covered()).toBe('');
});

test('a keyboard that grows, at once or later, takes the foot along', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    keyboard(200);
    keyboard(340);
    settle();
    keyboard(KEYBOARD);
    settle();
    expect(scrollBy.mock.calls).toEqual([[{ top: 340 }], [{ top: 50 }]]);
});

test('a conversation that ends above the keyboard is not scrolled', () => {
    const { field, scrollBy } = conversation(200);
    field.focus();
    keyboard(KEYBOARD);
    settle();
    expect(scrollBy).not.toHaveBeenCalled();
});

test('a page panned before the keyboard is told of still counts as at its foot', () => {
    const { field, scrollBy, panFirst } = conversation(FOOT);
    field.focus();
    panFirst(200);
    keyboard(KEYBOARD, KEYBOARD);
    settle();
    expect(scrollBy).toHaveBeenCalledExactlyOnceWith({ top: 200 });
});

test('only what a partial pan leaves is added, and it is followed', () => {
    const { field } = conversation(FOOT + 400);
    field.focus();
    keyboard(KEYBOARD, KEYBOARD);
    expect(covered()).toBe('');
    pan(150);
    expect(covered()).toBe('240px');
    expect(shown()).toBe('');
});

test('a reader further up, or one who takes the page, keeps their place', () => {
    const up = conversation(FOOT + 400);
    up.field.focus();
    keyboard(KEYBOARD);
    settle();
    expect(covered()).toBe('390px');
    expect(up.scrollBy).not.toHaveBeenCalled();
    up.field.blur();
    settle();
    keyboard(0);
    document.body.replaceChildren();

    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    keyboard(KEYBOARD);
    window.dispatchEvent(new Event('pointerdown'));
    settle();
    expect(scrollBy).not.toHaveBeenCalled();
});

test('a reader who swipes away while the keyboard is still coming is not brought back', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    keyboard(200);
    window.dispatchEvent(new Event('pointerdown'));
    window.dispatchEvent(new Event('pointercancel'));
    window.dispatchEvent(new Event('scroll'));
    keyboard(KEYBOARD);
    settle();
    expect(scrollBy).not.toHaveBeenCalled();
});

test('a keyboard that shrinks moves nobody', () => {
    const { field, scrollBy } = conversation(FOOT + 60);
    field.focus();
    keyboard(KEYBOARD);
    settle();
    scrollBy.mockClear();
    pan(20);
    keyboard(340, 20);
    settle();
    expect(scrollBy).not.toHaveBeenCalled();
});

test('a keyboard no resize tells of, as its height was never taken back, brings the foot up too', () => {
    const { field, scrollBy } = conversation(FOOT);
    keyboard(KEYBOARD);
    settle();
    field.focus();
    settle();
    expect(covered()).toBe('390px');
    expect(scrollBy).toHaveBeenCalledExactlyOnceWith({ top: KEYBOARD });
});

test('a keyboard told of before its height can be read, and left with a height corrected in silence, brings the foot up each time', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    viewport.dispatchEvent(new Event('resize'));
    viewport.height = SCREEN - KEYBOARD;
    settle();
    expect(covered()).toBe('390px');
    expect(scrollBy).toHaveBeenCalledExactlyOnceWith({ top: KEYBOARD });

    field.blur();
    viewport.dispatchEvent(new Event('resize'));
    settle();
    viewport.height = SCREEN;
    document.body.replaceChildren();

    const next = conversation(FOOT);
    next.field.focus();
    keyboard(KEYBOARD);
    settle();
    expect(next.scrollBy).toHaveBeenCalledExactlyOnceWith({ top: KEYBOARD });
});

test('a page the browser scrolls back as its keyboard comes to rest is brought to its foot again', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    keyboard(KEYBOARD);
    settle();
    window.scrollBy({ top: -KEYBOARD });
    settle();
    expect(scrollBy.mock.calls.map(([to]) => (to as ScrollToOptions).top)).toEqual([KEYBOARD, -KEYBOARD, KEYBOARD]);
});

test('a scroll with no touch, long after the keyboard came, is not undone', () => {
    const { field, scrollBy } = conversation(FOOT);
    field.focus();
    keyboard(KEYBOARD, KEYBOARD);
    vi.advanceTimersByTime(3_000);
    scrollBy.mockClear();
    pan(0);
    settle();
    expect(covered()).toBe('390px');
    expect(scrollBy).not.toHaveBeenCalled();
});

test("the composer waits for the click of the press that takes its field's focus", () => {
    const { field, send } = conversation(FOOT + 400);
    field.focus();
    keyboard(KEYBOARD);
    window.dispatchEvent(new Event('pointerdown'));
    send.focus();
    settle();
    expect(covered()).toBe('390px');
    window.dispatchEvent(new Event('pointerup'));
    expect(covered()).toBe('390px');
    settle();
    expect(covered()).toBe('');
});

test('a field elsewhere on the page is left to the browser', () => {
    add('textarea').focus();
    keyboard(KEYBOARD);
    settle();
    expect(covered()).toBe('');
});

test('the utilities that count it in give way to a later edge, and take the place of an earlier one', () => {
    expect(cn('top-screen bottom-screen', 'top-auto bottom-0')).toBe('top-auto bottom-0');
    expect(cn('top-0', 'top-screen')).toBe('top-screen');
    expect(cn('inset-screen', 'inset-0')).toBe('inset-0');
});
