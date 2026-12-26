import { router } from '@inertiajs/react';
import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { EntryDialog, type Shown } from './entry-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('./when', () => ({ useWhen: () => ({ rhythm: (repeats: string) => repeats, day: (day: string) => day, whole: () => '' }) }));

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

const weekly = { id: 7, groupId: 3, title: 'Camp', start: '2027-01-05', end: '2027-01-06', time: null, endTime: null, place: null, note: null, repeats: 'week' as const, until: '2027-03-30', days: ['2027-01-12'], author: null, editor: null };

test('one day of a repeat is changed by its own form, which starts from that day', () => {
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} canWrite={() => true} onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change this day' }));

    expect(screen.getByRole('heading', { name: 'Change 2027-01-12 only' })).toBeTruthy();
    expect(screen.getByLabelText<HTMLInputElement>(/^Date/).value).toBe('2027-01-12');
    expect(screen.getByLabelText<HTMLInputElement>(/^Last day/).value).toBe('2027-01-13');
    expect(screen.queryByLabelText('Repeats')).toBeNull();
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    fireEvent.change(screen.getByLabelText(/^What is planned/), { target: { value: 'Day trip' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    expect(post.mock.calls[0]![0]).toBe('/groups/3/calendar/7/change-day');
    expect(post.mock.calls[0]![1]).toMatchObject({ day: '2027-01-12', start: '2027-01-12', end: '2027-01-13', repeats: '' });
});

test('one day of a repeat that was not changed is not sent', () => {
    const post = vi.spyOn(router, 'post').mockClear().mockImplementation(() => {});
    const onClose = vi.fn();
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} canWrite={() => true} onClose={onClose} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change this day' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(post).not.toHaveBeenCalled();
    expect(onClose).toHaveBeenCalledOnce();
});

test('every day of a repeat is changed by the form of its first time', () => {
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} canWrite={() => true} onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change every day' }));

    expect(screen.getByLabelText<HTMLInputElement>(/^Date/).value).toBe('2027-01-05');
    expect(screen.getByLabelText<HTMLSelectElement>('Repeats').value).toBe('week');
});
