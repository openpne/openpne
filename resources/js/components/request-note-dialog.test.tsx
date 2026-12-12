import { cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { RequestNoteDialog } from './request-note-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const form = vi.hoisted(() => ({ outcome: 'error' as 'error' | 'success', posted: [] as unknown[] }));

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
                post: (_url: string, options: { onSuccess?: () => void }) => {
                    form.posted.push(shape.current(data));
                    if (form.outcome === 'success') {
                        options.onSuccess?.();
                    }
                },
                processing: false,
                errors: form.outcome === 'error' ? { note: 'Too long' } : {},
                reset: () => setAll(initial),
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

    expect(form.posted).toEqual([{ member_id: 3, note: 'kept' }]);
    expect(onOpenChange).not.toHaveBeenCalled();
    expect((screen.getByRole('textbox') as HTMLTextAreaElement).value).toBe('kept');
});

test('a sent note closes the dialog', () => {
    form.outcome = 'success';
    const onOpenChange = vi.fn();
    renderWithProviders(<RequestNoteDialog open onOpenChange={onOpenChange} title="Ask" submitLabel="Send" url="/x" />);

    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    expect(onOpenChange).toHaveBeenCalledWith(false);
});
