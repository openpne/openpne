import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react';
import { useRef, useState } from 'react';
import { afterEach, expect, test, vi } from 'vitest';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from './dialog';
import { renderWithProviders } from '@/lib/test-render';

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

/** Opened by a press and mounted only while it is open, as most dialogs here are. */
function Page() {
    const [open, setOpen] = useState(false);
    const [answered, setAnswered] = useState(false);
    const after = useRef<HTMLButtonElement>(null);

    return (
        <>
            <textarea aria-label="Body" onKeyDown={() => setOpen(true)} />
            {answered ? <button ref={after}>Edit</button> : <button onClick={() => setOpen(true)}>Attach</button>}
            {open && (
                <Dialog open onOpenChange={setOpen}>
                    <DialogContent aria-describedby={undefined} focusAfter={after}>
                        <DialogTitle>Attach</DialogTitle>
                        <button
                            onClick={() => {
                                setAnswered(true);
                                setOpen(false);
                            }}
                        >
                            Answer
                        </button>
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

const underFinger = () => vi.stubGlobal('matchMedia', (query: string) => ({ matches: query === '(pointer: coarse)', addEventListener: () => {}, removeEventListener: () => {} }));

async function openFrom(control: HTMLElement): Promise<void> {
    control.focus();
    if (control.matches('textarea')) {
        fireEvent.keyDown(control);
    } else {
        fireEvent.click(control);
    }
    await waitFor(() => expect(screen.getByRole('dialog').contains(document.activeElement)).toBe(true));
}

test('a dialog without a trigger gives the focus back to what opened it', async () => {
    renderWithProviders(<Page />);
    const attach = screen.getByRole('button', { name: 'Attach' });
    await openFrom(attach);
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(document.activeElement).toBe(attach));
});

test('an answer that takes the opener away moves the focus on', async () => {
    renderWithProviders(<Page />);
    await openFrom(screen.getByRole('button', { name: 'Attach' }));
    fireEvent.click(screen.getByRole('button', { name: 'Answer' }));
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Edit' })));
});

test('a field gets the focus back from a keyboard, not under a finger', async () => {
    renderWithProviders(<Page />);
    const body = screen.getByLabelText('Body');
    await openFrom(body);
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(document.activeElement).toBe(body));

    underFinger();
    await openFrom(body);
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(document.activeElement).toBe(document.body);
});

test('opened by a press that took no focus, as in Safari, a trigger still gets it and an answer still moves it on', async () => {
    const { unmount } = renderWithProviders(
        <Dialog>
            <DialogTrigger>Change</DialogTrigger>
            <DialogContent aria-describedby={undefined}>
                <DialogTitle>Change</DialogTitle>
            </DialogContent>
        </Dialog>,
    );
    fireEvent.click(screen.getByRole('button', { name: 'Change' }));
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Change' })));
    unmount();

    renderWithProviders(<Page />);
    fireEvent.click(screen.getByRole('button', { name: 'Attach' }));
    fireEvent.click(screen.getByRole('button', { name: 'Answer' }));
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Edit' })));
});

function FieldAfter() {
    const [open, setOpen] = useState(false);
    const field = useRef<HTMLInputElement>(null);

    return (
        <>
            <input ref={field} aria-label="Address" onKeyDown={() => setOpen(true)} />
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent aria-describedby={undefined} focusAfter={field}>
                    <DialogTitle>Check</DialogTitle>
                </DialogContent>
            </Dialog>
        </>
    );
}

test('a field that is also the place to go next stays without the focus under a finger', async () => {
    underFinger();
    renderWithProviders(<FieldAfter />);
    const field = screen.getByLabelText('Address');
    field.focus();
    fireEvent.keyDown(field);
    await waitFor(() => expect(screen.getByRole('dialog').contains(document.activeElement)).toBe(true));
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(document.activeElement).toBe(document.body);
});
