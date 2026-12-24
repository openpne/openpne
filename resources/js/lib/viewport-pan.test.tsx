import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { cn } from './utils';
import { installViewportPan } from './viewport-pan';

let viewport: EventTarget & { offsetTop: number; scale: number };
let uninstall: () => void;

const settle = () => vi.advanceTimersByTime(1_000);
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

beforeEach(() => {
    vi.useFakeTimers();
    viewport = Object.assign(new EventTarget(), { offsetTop: 0, scale: 1 });
    vi.stubGlobal('visualViewport', viewport);
    uninstall = installViewportPan();
});

afterEach(() => {
    uninstall();
    document.body.replaceChildren();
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

test('one left over is followed as it changes, and through the focus of a button', () => {
    pan(240);
    settle();
    pan(100);
    expect(shown()).toBe('100px');
    add('button').focus();
    expect(shown()).toBe('100px');
    pan(0);
    expect(shown()).toBe('');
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

test('the utilities that count it in give way to a later edge, and take the place of an earlier one', () => {
    expect(cn('top-screen bottom-screen', 'top-auto bottom-0')).toBe('top-auto bottom-0');
    expect(cn('top-0', 'top-screen')).toBe('top-screen');
});
