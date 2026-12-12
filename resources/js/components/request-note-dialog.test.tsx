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

            return {
                data,
                setData: (_key: 'note', value: string) => setAll({ note: value }),
                transform: (fn: (fields: { note: string }) => object) => {
                    shape.current = fn;
                },
                post: (_url: string, options: { preserveState?: boolean; onSuccess?: (page: object) => void }) => {
                    form.posted.push({ ...shape.current(data), preserveState: options.preserveState });
                    if (form.outcome !== 'error') {
                        options.onSuccess?.({ props: { flash: { status: null, error: form.outcome === 'flashed' ? 'Try again later.' : null } } });
                    }
                },
                processing: false,
                errors: form.outcome === 'error' ? { note: 'Too long' } : {},
                reset: () => setAll(initial),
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

test('a refusal is gone when the dialog is closed and opened again', () => {
    form.outcome = 'flashed';
    const { rerender } = renderWithProviders(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    rerender(<RequestNoteDialog open onOpenChange={() => {}} title="Ask" submitLabel="Send" url="/x" />);

    expect(screen.queryByRole('alert')).toBeNull();
});

test('a sent note closes the dialog', () => {
    form.outcome = 'success';
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" />);

    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(onOpenChange).toHaveBeenCalledWith(false);
});
