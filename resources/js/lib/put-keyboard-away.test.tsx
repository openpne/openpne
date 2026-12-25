import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { installPutKeyboardAway } from './put-keyboard-away';
import { stubCoarsePointer } from './test-pointer';

let uninstall = () => {};

afterEach(() => {
    uninstall();
    cleanup();
    vi.unstubAllGlobals();
});

function sendFrom(role: 'searchbox' | 'textbox'): HTMLElement {
    render(
        <form aria-label="Search" onSubmit={(event) => event.preventDefault()}>
            <input type="search" />
            <input type="text" />
        </form>,
    );
    uninstall = installPutKeyboardAway();
    const field = screen.getByRole(role);
    field.focus();
    fireEvent.submit(screen.getByRole('form'));

    return field;
}

test('under a finger a search leaves its field, and with it the keyboard over the results', () => {
    stubCoarsePointer();
    sendFrom('searchbox');
    expect(document.activeElement).toBe(document.body);
});

test('with a cursor the field keeps the focus', () => {
    stubCoarsePointer(false);
    const field = sendFrom('searchbox');
    expect(document.activeElement).toBe(field);
});

test('a field of another kind keeps it', () => {
    stubCoarsePointer();
    const field = sendFrom('textbox');
    expect(document.activeElement).toBe(field);
});
