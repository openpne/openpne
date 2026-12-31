import { router } from '@inertiajs/react';
import { act, cleanup, fireEvent, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { EntryDialog, type Shown } from './entry-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('./when', () => ({ useWhen: () => ({ rhythm: (repeats: string) => repeats, day: (day: string) => day, whole: () => '', hourNow: () => 14 }) }));

afterEach(cleanup);

const from = (quote: string, onSave: () => Promise<void>): Shown => ({
    kind: 'message',
    groupId: 7,
    draft: { title: '', start: '2027-01-20', end: '2027-01-20', time: null, endTime: null, place: null, note: null, repeats: null, until: null, color: null },
    quote,
    onSave,
});

test('a save answered after its form was closed leaves the form open by then alone', async () => {
    let answer = () => {};
    const onClose = vi.fn();
    const dialog = (shown: Shown | null) => <EntryDialog shown={shown} groupName={() => 'Home'} groupColor={() => 'blue'} canWrite={() => true} onClose={onClose} />;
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

const weekly = { id: 7, groupId: 3, title: 'Camp', start: '2027-01-05', end: '2027-01-06', time: null, endTime: null, place: null, note: null, repeats: 'week' as const, until: '2027-03-30', color: null, days: ['2027-01-12'], author: null, editor: null };

test('one day of a repeat is changed by its own form, which starts from that day', () => {
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} groupColor={() => 'blue'} canWrite={() => true} onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change this day' }));

    expect(screen.getByRole('heading', { name: 'Change 2027-01-12 only' })).toBeTruthy();
    expect(screen.getByLabelText<HTMLInputElement>(/^First day/).value).toBe('2027-01-12');
    expect(screen.getByLabelText<HTMLInputElement>(/^Last day/).value).toBe('2027-01-13');
    expect(screen.queryByLabelText('Repeats')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Repeats' })).toBeNull();
    const post = vi.spyOn(router, 'post').mockImplementation(() => {});
    fireEvent.change(screen.getByLabelText(/^What is planned/), { target: { value: 'Day trip' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    expect(post.mock.calls[0]![0]).toBe('/groups/3/calendar/7/change-day');
    expect(post.mock.calls[0]![1]).toMatchObject({ day: '2027-01-12', start: '2027-01-12', end: '2027-01-13', repeats: '' });
});

test('one day of a repeat that was not changed is not sent', () => {
    const post = vi.spyOn(router, 'post').mockClear().mockImplementation(() => {});
    const onClose = vi.fn();
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} groupColor={() => 'blue'} canWrite={() => true} onClose={onClose} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change this day' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(post).not.toHaveBeenCalled();
    expect(onClose).toHaveBeenCalledOnce();
});

test('every day of a repeat is changed by the form of its first time', () => {
    renderWithProviders(<EntryDialog shown={{ kind: 'entry', entry: weekly, day: '2027-01-12' }} groupName={() => 'Home'} groupColor={() => 'blue'} canWrite={() => true} onClose={vi.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Change every day' }));

    expect(screen.getByLabelText<HTMLInputElement>(/^First day/).value).toBe('2027-01-05');
    expect(screen.getByLabelText<HTMLSelectElement>('Repeats').value).toBe('week');
});

const added = () => {
    const draft = { title: 'Hike', start: '2027-01-20', end: '2027-01-20', time: null, endTime: null, place: null, note: null, repeats: null, until: null, color: null };
    renderWithProviders(<EntryDialog shown={{ kind: 'new', draft, groupId: 3, groupName: null, onAdded: vi.fn() }} groupName={() => 'Home'} groupColor={() => 'blue'} canWrite={() => true} onClose={vi.fn()} />);

    return vi.spyOn(router, 'post').mockClear().mockImplementation(() => {});
};
const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

test('unticked, "All day" gives way to an hour, whose end goes along with its start', () => {
    const post = added();
    expect(screen.queryByLabelText('Start time')).toBeNull();
    fireEvent.click(screen.getByLabelText('All day'));
    const time = (name: string) => screen.getByLabelText<HTMLInputElement>(name);
    expect([time('Start time').value, time('End time (optional)').value]).toEqual(['15:00', '16:00']);

    fireEvent.change(time('Start time'), { target: { value: '' } });
    press('Add');
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByRole('alert').textContent).toBe('Enter a start time, or tick "All day".');
    fireEvent.change(time('Start time'), { target: { value: '19:00' } });
    press('Add');
    expect(post.mock.calls[0]![1]).toMatchObject({ start: '2027-01-20', time: '19:00', end: '2027-01-20', endTime: '20:00' });

    fireEvent.click(screen.getByLabelText('All day'));
    press('Add');
    expect(post.mock.calls[1]![1]).toMatchObject({ start: '2027-01-20', time: '', end: '2027-01-20', endTime: '' });
});

test('the repeats, a place and a note are asked for once wanted, and what is taken off is not sent', () => {
    const post = added();
    expect(screen.queryByLabelText('Place')).toBeNull();
    press('Place');
    expect(document.activeElement).toBe(screen.getByLabelText('Place'));
    fireEvent.change(screen.getByLabelText('Place'), { target: { value: 'The hill' } });
    press('Repeats');
    press('Add');
    expect(post.mock.calls[0]![1]).toMatchObject({ place: 'The hill', repeats: 'week' });

    for (const part of ['Repeats', 'Place']) {
        press(`Remove ${part}`);
        expect(document.activeElement).toBe(screen.getByRole('button', { name: part }));
    }
    press('Add');
    expect(post.mock.calls[1]![1]).toMatchObject({ place: '', repeats: '', until: '' });
});

test('the color starts as that of the group and goes on following it until another is picked', () => {
    const post = added();
    const sent = () => {
        press('Add');

        return post.mock.calls.at(-1)![1];
    };
    press('Color');
    const checked = screen.getAllByRole<HTMLInputElement>('radio').find((one) => one.checked)!;
    expect(document.activeElement).toBe(checked);
    expect(sent()).toMatchObject({ color: '' });

    const other = checked.getAttribute('aria-label') === 'Green' ? 'Blue' : 'Green';
    fireEvent.click(screen.getByRole('radio', { name: other }));
    expect(sent()).toMatchObject({ color: other.toLowerCase() });
    fireEvent.click(checked);
    expect(sent()).toMatchObject({ color: '' });

    fireEvent.click(screen.getByRole('radio', { name: other }));
    press('Remove Color');
    expect(sent()).toMatchObject({ color: '' });
});

test('the end left without a time gives up the day it had for the night, and takes it back', () => {
    added();
    fireEvent.click(screen.getByLabelText('All day'));
    const field = (name: string) => screen.getByLabelText<HTMLInputElement>(name);
    fireEvent.change(field('Start time'), { target: { value: '23:30' } });
    expect(field('Last day').value).toBe('2027-01-21');
    const until = field('End time (optional)').value;
    fireEvent.change(field('End time (optional)'), { target: { value: '' } });
    expect(field('Last day').value).toBe('2027-01-20');
    fireEvent.change(field('End time (optional)'), { target: { value: until } });
    expect(field('Last day').value).toBe('2027-01-21');
});

test('days emptied while they are changed do not lose what is typed', () => {
    const post = added();
    const field = (name: string) => screen.getByLabelText<HTMLInputElement>(name);
    fireEvent.change(field('Last day'), { target: { value: '' } });
    fireEvent.change(field('First day'), { target: { value: '2027-01-25' } });
    fireEvent.change(field('First day'), { target: { value: '' } });
    fireEvent.click(screen.getByLabelText('All day'));
    fireEvent.change(field('First day'), { target: { value: '2027-01-26' } });
    fireEvent.change(field('Start time'), { target: { value: '19:00' } });
    fireEvent.change(field('Last day'), { target: { value: '2027-01-26' } });
    press('Add');
    expect(post.mock.calls[0]![1]).toMatchObject({ start: '2027-01-26', time: '19:00', end: '2027-01-26' });
});
