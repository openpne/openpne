import { cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { RequestNoteDialog } from './request-note-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const form = vi.hoisted(() => ({ outcome: 'error' as 'error' | 'success' | 'flashed', posted: [] as unknown[] }));

vi.mock('@inertiajs/react', async () => {
    const { useRef, useState } = await import('react');

    return {
        useForm: (initial: { note: string }) => {
            const [data, setAll] = useState(initial);
            const shape = useRef((fields: { note: string }): object => fields);
            // As Inertia does, a success makes the sent data the defaults unless onSuccess set them.
            const defaults = useRef(initial);
            const defaultsSet = useRef(false);

            return {
                data,
                setData: (_key: 'note', value: string) => setAll({ note: value }),
                transform: (fn: (fields: { note: string }) => object) => {
                    shape.current = fn;
                },
                post: (_url: string, options: { preserveState?: boolean; onSuccess?: (page: object) => void }) => {
                    form.posted.push({ ...shape.current(data), preserveState: options.preserveState });
                    if (form.outcome !== 'error') {
                        defaultsSet.current = false;
                        options.onSuccess?.({ props: { flash: { status: null, error: form.outcome === 'flashed' ? 'Try again later.' : null } } });
                        if (!defaultsSet.current) {
                            defaults.current = data;
                        }
                    }
                },
                processing: false,
                errors: form.outcome === 'error' ? { note: 'Too long' } : {},
                reset: () => setAll(defaults.current),
                setDefaults: (next: { note: string }) => {
                    defaults.current = next;
                    defaultsSet.current = true;
                },
                clearErrors: () => {},
            };
        },
    };
});

afterEach(() => {
    cleanup();
    form.posted = [];
});

test('a refused note keeps the dialog open with what was written', () => {
    form.outcome = 'error';
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" data={{ member_id: 3 }} />);

    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'kept' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(form.posted).toEqual([{ member_id: 3, note: 'kept', preserveState: true }]);
    expect(onOpenChange).not.toHaveBeenCalled();
    expect((screen.getByRole('textbox') as HTMLTextAreaElement).value).toBe('kept');
});

test('a refusal flashed on the redirect back keeps the dialog open and says why', () => {
    form.outcome = 'flashed';
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" />);

    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'kept' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(screen.getByRole('alert').textContent).toBe('Try again later.');
    expect(onOpenChange).not.toHaveBeenCalled();
    expect((screen.getByRole('textbox') as HTMLTextAreaElement).value).toBe('kept');
});

test.each(['Cancel', 'Escape'])('a refusal is gone when the dialog is closed with %s and opened again', (how) => {
    form.outcome = 'flashed';
    const { rerender } = renderWithProviders(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));
    if (how === 'Cancel') {
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    } else {
        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    }

    rerender(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);

    expect(screen.queryByRole('alert')).toBeNull();
});

test('a draft that was refused does not come back after a later one is sent', () => {
    const { rerender } = renderWithProviders(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);
    form.outcome = 'flashed';
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'refused draft' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));
    form.outcome = 'success';
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'sent' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    rerender(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);

    expect((screen.getByRole('textbox') as HTMLTextAreaElement).value).toBe('');
});

test('a sent note closes the dialog', () => {
    form.outcome = 'success';
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" />);

    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(onOpenChange).toHaveBeenCalledWith(false);
});

test.each([
    ['a finger', true],
    ['a mouse', false],
])('opened with %s, the note is focused only where no soft keyboard would cover the buttons', (_, coarse) => {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: coarse && query === '(pointer: coarse)', addEventListener: () => {}, removeEventListener: () => {} }));
    try {
        renderWithProviders(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);
        expect(document.activeElement).toBe(screen.getByRole(coarse ? 'dialog' : 'textbox'));
    } finally {
        vi.unstubAllGlobals();
    }
});

test('Escape closes an empty note, and leaves one that is written', () => {
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" />);
    fireEvent.change(screen.getByRole('textbox'), { target: { value: 'kept' } });
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(onOpenChange).not.toHaveBeenCalled();

    fireEvent.change(screen.getByRole('textbox'), { target: { value: '' } });
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
    expect(onOpenChange).toHaveBeenCalledWith(false);
});
