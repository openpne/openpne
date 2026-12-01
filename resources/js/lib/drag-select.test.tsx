import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { REVEAL_BAR } from '@/components/row/reveal-bar';
import { DRAG_SELECTING, installDragSelect } from './drag-select';

let uninstall: () => void;
let collapsed = true;

beforeEach(() => {
    collapsed = true;
    vi.spyOn(document, 'getSelection').mockImplementation(() => ({ isCollapsed: collapsed }) as Selection);
    uninstall = installDragSelect(document);
});

afterEach(() => {
    uninstall();
    vi.restoreAllMocks();
});

const marked = () => document.documentElement.hasAttribute(DRAG_SELECTING);
const pointer = (type: string, init: PointerEventInit) => document.dispatchEvent(new PointerEvent(type, { bubbles: true, ...init }));
const select = () => {
    collapsed = false;
    document.dispatchEvent(new Event('selectionchange'));
};

test('a mouse sweep that selects text marks the page until the button comes up', () => {
    pointer('pointerdown', { pointerType: 'mouse', button: 0, buttons: 1 });
    document.dispatchEvent(new Event('selectionchange'));
    expect(marked()).toBe(false);

    select();
    expect(marked()).toBe(true);

    pointer('pointermove', { pointerType: 'mouse', buttons: 1 });
    expect(marked()).toBe(true);

    pointer('pointerup', { pointerType: 'mouse', button: 0, buttons: 0 });
    expect(marked()).toBe(false);

    select();
    expect(marked()).toBe(false);
});

test('a selection made without a held mouse button — keyboard, a finger, a script — marks nothing', () => {
    select();
    expect(marked()).toBe(false);

    pointer('pointerdown', { pointerType: 'touch', button: 0, buttons: 1 });
    select();
    expect(marked()).toBe(false);

    pointer('pointerdown', { pointerType: 'mouse', button: 2, buttons: 2 });
    select();
    expect(marked()).toBe(false);
});

test.each(['pointercancel', 'dragstart'])('the browser taking the press over (%s) ends the sweep', (type) => {
    pointer('pointerdown', { pointerType: 'mouse', button: 0, buttons: 1 });
    select();

    document.dispatchEvent(new Event(type, { bubbles: true }));
    expect(marked()).toBe(false);

    select();
    expect(marked()).toBe(false);
});

test('uninstalling clears a mark left by a sweep in progress', () => {
    pointer('pointerdown', { pointerType: 'mouse', button: 0, buttons: 1 });
    select();

    uninstall();
    expect(marked()).toBe(false);
    uninstall = installDragSelect(document);
});

test('a release the page never heard is caught by the next move with the button up', () => {
    pointer('pointerdown', { pointerType: 'mouse', button: 0, buttons: 1 });
    select();

    pointer('pointermove', { pointerType: 'mouse', buttons: 0 });
    expect(marked()).toBe(false);
});

test('an element losing focus mid-sweep does not end it; the window losing focus does', () => {
    pointer('pointerdown', { pointerType: 'mouse', button: 0, buttons: 1 });
    select();

    const input = document.createElement('input');
    document.body.append(input);
    input.focus();
    input.blur();
    expect(marked()).toBe(true);

    window.dispatchEvent(new Event('blur'));
    expect(marked()).toBe(false);
    input.remove();
});

/** Tailwind reads the bar's selector as a literal, so nothing else ties it to the constant. */
test('the reveal bar keys on the mark this module sets and keeps its emoji out of a copy', () => {
    expect(REVEAL_BAR).toContain(`[:root[${DRAG_SELECTING}]_&]:invisible`);
    expect(REVEAL_BAR.split(' ')).toContain('select-none');
});
