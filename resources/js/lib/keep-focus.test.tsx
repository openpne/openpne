import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test } from 'vitest';
import { focusAfterSend, installKeepFocus } from './keep-focus';

let uninstall: () => void;

beforeEach(() => {
    uninstall = installKeepFocus(document);
});

afterEach(() => {
    uninstall();
    cleanup();
});

/** The browser drops the focus of a control that turns disabled; happy-dom leaves it. */
function disable(control: HTMLButtonElement | HTMLInputElement) {
    control.blur();
    control.disabled = true;
}
const settle = () => new Promise((done) => setTimeout(done));

test('a control that comes back from its own request has the focus again', async () => {
    render(<input type="checkbox" aria-label="Mail" />);
    const box = screen.getByRole<HTMLInputElement>('checkbox');
    box.focus();
    disable(box);
    expect(document.activeElement).toBe(document.body);

    box.disabled = false;
    await settle();
    expect(document.activeElement).toBe(box);
});

test('focus the reader has moved, or let go of with a press elsewhere, stays where it is', async () => {
    render(
        <>
            <button type="button">Save</button>
            <input aria-label="Name" />
            <p>Text</p>
        </>,
    );
    const save = screen.getByRole<HTMLButtonElement>('button');

    save.focus();
    disable(save);
    screen.getByRole('textbox').focus();
    save.disabled = false;
    await settle();
    expect(document.activeElement).toBe(screen.getByRole('textbox'));

    save.focus();
    disable(save);
    screen.getByText('Text').dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));
    save.disabled = false;
    await settle();
    expect(document.activeElement).toBe(document.body);
});

test('a send button left disabled hands the focus to the field, once pressed from the keyboard', () => {
    render(
        <>
            <textarea aria-label="Comment" />
            <button type="submit">Post</button>
        </>,
    );
    const post = screen.getByRole<HTMLButtonElement>('button');
    const field = screen.getByRole('textbox');
    const pressedFrom = (keyboard: boolean) => {
        post.disabled = false;
        post.focus();
        post.dispatchEvent(keyboard ? new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }) : new PointerEvent('pointerdown', { bubbles: true }));
        disable(post);
    };

    pressedFrom(false);
    focusAfterSend(field);
    expect(document.activeElement).toBe(document.body);

    pressedFrom(true);
    focusAfterSend(field);
    expect(document.activeElement).toBe(field);

    // The same Enter pressed again is the button's; the one after some writing is the field's.
    const typed = (key: string) => field.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    expect(typed('Enter')).toBe(false);
    expect(typed('a')).toBe(true);
    expect(typed('Enter')).toBe(true);
});
