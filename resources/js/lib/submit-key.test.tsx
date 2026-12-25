import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { enterGoesOn } from './enter-goes-on';
import { installSubmitKey } from './submit-key';

let uninstall: () => void;
beforeEach(() => {
    uninstall = installSubmitKey();
});
afterEach(() => {
    cleanup();
    uninstall();
});

function form(disabled = false) {
    const sent = vi.fn((event: React.FormEvent) => event.preventDefault());
    render(
        <>
            <form id="post" onSubmit={sent}>
                <textarea aria-label="Body" />
                <button type="button">Other</button>
            </form>
            <button type="submit" form="post" disabled={disabled}>
                Send
            </button>
        </>,
    );

    return { sent, field: screen.getByLabelText('Body') };
}

test('Ctrl+Enter and ⌘Enter send the form, by a button outside it too', () => {
    const { sent, field } = form();
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true });
    fireEvent.keyDown(field, { key: 'Enter', metaKey: true });
    expect(sent).toHaveBeenCalledTimes(2);
});

test('nothing is sent by Enter alone, by a held key, while a conversion is settled, or with the button disabled', () => {
    const { sent, field } = form();
    fireEvent.keyDown(field, { key: 'Enter' });
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true, repeat: true });
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true, isComposing: true });
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true, keyCode: 229 });
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true, shiftKey: true });
    expect(sent).not.toHaveBeenCalled();
});

test('a disabled button keeps the form from being sent by the key', () => {
    const { sent, field } = form(true);
    expect(fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true })).toBe(false);
    expect(sent).not.toHaveBeenCalled();
});

test('Enter leaves a one-line field alone while a conversion is settled, and is a line break in the text', () => {
    render(
        <form onKeyDown={enterGoesOn}>
            <input aria-label="Title" />
            <textarea aria-label="Body" />
        </form>,
    );
    const title = screen.getByLabelText('Title');
    title.focus();
    expect(fireEvent.keyDown(title, { key: 'Enter', isComposing: true })).toBe(true);
    expect(fireEvent.keyDown(title, { key: 'Enter', keyCode: 229 })).toBe(true);
    expect(fireEvent.keyDown(title, { key: 'Enter' })).toBe(false);
    expect(fireEvent.keyDown(screen.getByLabelText('Body'), { key: 'Enter' })).toBe(true);
});
