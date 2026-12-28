import { render } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useDropRepeatTap } from './drop-repeat-tap';

function Layer({ open }: { open: boolean }) {
    useDropRepeatTap(open);
    return null;
}

const beneath = vi.fn();
let button: HTMLButtonElement;

const outside = vi.fn();

const send = (type: 'pointerdown' | 'mousedown' | 'click', x: number, y: number, detail: number) => {
    const Kind = type === 'pointerdown' ? PointerEvent : MouseEvent;
    const event = new Kind(type, { bubbles: true, cancelable: true, clientX: x, clientY: y, detail });
    button.dispatchEvent(event);
    return event;
};
const tap = (x: number, y: number, held = 0) => {
    send('pointerdown', x, y, 0);
    vi.advanceTimersByTime(held);
    return [send('mousedown', x, y, 1), send('click', x, y, 1)].map((event) => event.defaultPrevented);
};

beforeEach(() => {
    vi.useFakeTimers();
    button = document.body.appendChild(document.createElement('button'));
    button.addEventListener('click', beneath);
    document.addEventListener('pointerdown', outside);
});

afterEach(() => {
    vi.runAllTimers();
    vi.useRealTimers();
    button.remove();
    document.removeEventListener('pointerdown', outside);
    beneath.mockClear();
    outside.mockClear();
});

const closedByTapAt = (x: number, y: number, after = 0) => {
    const { unmount } = render(<Layer open />);
    tap(x, y);
    vi.advanceTimersByTime(after);
    unmount();
    beneath.mockClear();
    outside.mockClear();
};

it('drops the repeat of the tap that closed the layer, from its press to its click', () => {
    closedByTapAt(100, 100);
    vi.advanceTimersByTime(700);
    // Held past the span, it is a repeat all the same.
    expect(tap(110, 95, 200)).toEqual([true, true]);
    expect(beneath).not.toHaveBeenCalled();
    expect(outside).not.toHaveBeenCalled();
});

it('lets a press elsewhere, a later one and a click without a pointer through', () => {
    closedByTapAt(100, 100);
    tap(100, 150);
    send('click', 100, 100, 0);
    vi.advanceTimersByTime(900);
    tap(100, 100);
    expect(beneath).toHaveBeenCalledTimes(3);
});

it('counts from the tap, not from a layer that closes long after it', () => {
    closedByTapAt(100, 100, 1500);
    tap(100, 100);
    expect(beneath).toHaveBeenCalledTimes(1);
});

it('drops nothing when a key closed the layer', () => {
    const { rerender } = render(<Layer open />);
    tap(100, 100);
    send('click', 0, 0, 0);
    rerender(<Layer open={false} />);
    beneath.mockClear();
    tap(100, 100);
    expect(beneath).toHaveBeenCalledTimes(1);
});
