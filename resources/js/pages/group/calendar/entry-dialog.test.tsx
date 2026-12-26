import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { EntryDialog, type Shown } from './entry-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('./when', () => ({ useWhen: () => ({ rhythm: (repeats: string) => repeats }) }));

afterEach(cleanup);

const from = (quote: string, onSave: () => Promise<void>): Shown => ({
    kind: 'message',
    draft: { title: '', start: '2027-01-20', end: '2027-01-20', time: null, endTime: null, place: null, note: null, repeats: null, until: null },
    quote,
    onSave,
});

test('a save answered after its form was closed leaves the form open by then alone', async () => {
    let answer = () => {};
    const onClose = vi.fn();
    const dialog = (shown: Shown | null) => <EntryDialog shown={shown} groupName={() => 'Home'} canWrite={() => true} onClose={onClose} />;
    const { rerender } = renderWithProviders(dialog(from('One', () => new Promise((resolve) => (answer = resolve)))));
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    rerender(dialog(null));
    rerender(dialog(from('Two', () => Promise.resolve())));
    await act(async () => answer());

    expect(onClose).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Add' }));
    await act(async () => {});
    expect(onClose).toHaveBeenCalledOnce();
});
