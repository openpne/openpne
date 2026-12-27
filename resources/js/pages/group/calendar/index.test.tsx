import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import GroupCalendar from './index';
import { ConfirmDialogHost } from '@/components/confirm-dialog';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import type { Entry } from './types';

const { post, get, page } = vi.hoisted(() => ({ post: vi.fn(), get: vi.fn(), page: { props: {} as Record<string, unknown> } }));

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', async (original) => ({
    ...(await original<typeof import('@inertiajs/react')>()),
    usePage: () => page,
    router: { post, get },
    Head: () => null,
    Link: ({ href, children, 'aria-label': label }: { href: string; children?: ReactNode; 'aria-label'?: string }) => <a href={href} aria-label={label}>{children}</a>,
}));

const entry = (id: number, rest: Partial<Entry>): Entry => ({ id, groupId: 7, title: 'Piano', start: '2026-12-30', end: '2026-12-30', time: null, endTime: null, place: null, note: null, repeats: null, until: null, color: null, days: [rest.start ?? '2026-12-30'], author: null, editor: null, ...rest });

const open = (props: Record<string, unknown> = {}) => {
    page.props = {
        locale: 'en',
        timezone: 'Asia/Tokyo',
        group: { id: 7, name: 'Home' },
        groups: [{ id: 7, name: 'Home', canWrite: true }],
        window: { from: '2026-12-20', to: '2027-01-23', month: null, day: null, today: '2026-12-26' },
        entries: [entry(1, { time: '17:30' }), entry(2, { title: 'Trip', end: '2027-01-02' })],
        events: [{ id: 5, groupId: 7, title: 'Hike', start: '2026-12-30', time: '09:00', place: 'Station' }],
        firstYear: 2024,
        cut: false,
        added: null,
        enabledFeatures: { groupEvent: true },
        ...props,
    };
    renderWithProviders(
        <>
            <GroupCalendar />
            <ConfirmDialogHost />
        </>,
    );
};

const dayButton = (day: string) => document.querySelector<HTMLButtonElement>(`[data-day="${day}"]`)!;

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-26T03:00:00Z') });
});

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
    vi.useRealTimers();
});

test('a day says all that stands on it, and a press lists it below', () => {
    open();
    expect(dayButton('2026-12-30').getAttribute('aria-label')).toMatch(/Trip, 09:00 Hike, 17:30 Piano$/);

    fireEvent.click(dayButton('2026-12-30'));

    const list = within(screen.getByRole('region')).getAllByRole('listitem');
    expect(list.map((row) => row.textContent)).toEqual([expect.stringContaining('Trip'), expect.stringContaining('Hike'), expect.stringContaining('Piano')]);
    expect(within(list[1]!).getByRole('link').getAttribute('href')).toBe('/events/5');
});

test('a line goes to the day that is open, or to the one it names', () => {
    open();
    fireEvent.click(dayButton('2027-01-07'));
    const line = screen.getByRole('textbox');

    fireEvent.change(line, { target: { value: '19:00 Practice' } });
    fireEvent.submit(line);
    expect(post).toHaveBeenLastCalledWith('/groups/7/calendar', expect.objectContaining({ title: 'Practice', start: '2027-01-07', end: '2027-01-07', time: '19:00' }), expect.anything());

    fireEvent.change(line, { target: { value: '1/20 16:00 Meeting' } });
    fireEvent.submit(line);
    expect(post).toHaveBeenLastCalledWith('/groups/7/calendar', expect.objectContaining({ title: 'Meeting', start: '2027-01-20' }), expect.anything());
});

test('a line with a time and nothing planned is not sent', () => {
    open();
    const line = screen.getByRole('textbox');
    fireEvent.change(line, { target: { value: '19:00' } });
    fireEvent.submit(line);

    expect(post).not.toHaveBeenCalled();
});

test('one who may only read is offered nothing to write', () => {
    open({ groups: [{ id: 7, name: 'Home', canWrite: false }] });
    expect(screen.queryByRole('textbox')).toBeNull();

    fireEvent.click(dayButton('2026-12-30'));
    fireEvent.click(screen.getByRole('button', { name: /^17:30/ }));

    expect(within(screen.getByRole('dialog')).queryByRole('button', { name: 'Edit' })).toBeNull();
});

test('from the weeks ahead, back is this month and on is the next', () => {
    open();
    fireEvent.click(screen.getByRole('button', { name: 'Previous month' }));
    expect(get).toHaveBeenLastCalledWith('/groups/7/calendar', { month: '2026-12' }, expect.anything());
    fireEvent.click(screen.getByRole('button', { name: 'Next month' }));
    expect(get).toHaveBeenLastCalledWith('/groups/7/calendar', { month: '2027-01' }, expect.anything());
});

test('a line stays until its entry is made, and what is typed meanwhile stays too', () => {
    open();
    const line = screen.getByRole<HTMLInputElement>('textbox');
    fireEvent.change(line, { target: { value: '19:00 First' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add a place, a note, more days, repeats or a color' }));
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Close' }));
    expect(line.value).toBe('19:00 First');

    fireEvent.submit(line);
    const { onSuccess } = post.mock.calls[0]![2] as { onSuccess: () => void };
    fireEvent.change(line, { target: { value: '20:00 Second' } });
    act(onSuccess);
    expect(line.value).toBe('20:00 Second');
});

test('a dialog holding changes is not put away by Escape', () => {
    open();
    fireEvent.click(screen.getByRole('button', { name: 'Add a place, a note, more days, repeats or a color' }));
    const dialog = screen.getByRole('dialog');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Note' }));
    fireEvent.change(within(dialog).getByLabelText('Note'), { target: { value: 'Bring a mat.' } });
    fireEvent.keyDown(dialog, { key: 'Escape' });

    expect(screen.queryByRole('dialog')).not.toBeNull();
});

test('an entry that repeats stands on each of its days, and one of them is skipped by name', async () => {
    open({ entries: [entry(1, { start: '2026-12-02', end: '2026-12-02', repeats: 'week', until: '2027-02-03', color: null, days: ['2026-12-30', '2027-01-06'] })], events: [] });
    fireEvent.click(dayButton('2027-01-06'));
    fireEvent.click(within(screen.getByRole('list')).getByRole('button', { name: /Piano/ }));
    const dialog = screen.getByRole('dialog');
    expect(within(dialog).getByText('Wed, Jan 6, 2027')).toBeDefined();
    expect(within(dialog).getByText('Every week on Wednesday, until Wed, Feb 3, 2027')).toBeDefined();

    fireEvent.click(within(dialog).getByRole('button', { name: 'Skip this day' }));
    fireEvent.click(within(await screen.findByRole('alertdialog', { name: /Take Wed, Jan 6, 2027/ })).getByRole('button', { name: 'Skip this day' }));
    await vi.waitFor(() => expect(post).toHaveBeenCalledWith('/groups/7/calendar/1/skip', { day: '2027-01-06' }, expect.anything()));
});

test('of several groups none is taken for granted, and the one picked is sent to', () => {
    open({ group: null, groups: [{ id: 3, name: 'Club', canWrite: true }, { id: 7, name: 'Home', canWrite: true }] });
    const line = screen.getByRole('textbox');
    fireEvent.change(line, { target: { value: '10:00 Dentist' } });
    fireEvent.submit(line);
    expect(post).not.toHaveBeenCalled();
    expect(screen.getByRole('alert').textContent).toMatch(/^Choose the/);

    fireEvent.change(screen.getByRole('combobox'), { target: { value: '7' } });
    fireEvent.submit(line);
    expect(post).toHaveBeenLastCalledWith('/groups/7/calendar', expect.objectContaining({ title: 'Dentist' }), expect.anything());
});

test('the day an entry went to is opened once it is made', () => {
    open();
    const line = screen.getByRole('textbox');
    fireEvent.change(line, { target: { value: '1/20 16:00 Meeting' } });
    fireEvent.submit(line);
    act((post.mock.calls[0]![2] as { onSuccess: () => void }).onSuccess);

    expect(dayButton('2027-01-20').getAttribute('aria-pressed')).toBe('true');

    fireEvent.change(line, { target: { value: '3/14 Recital' } });
    fireEvent.submit(line);
    act((post.mock.calls[1]![2] as { onSuccess: () => void }).onSuccess);
    expect(get).toHaveBeenLastCalledWith('/groups/7/calendar', { month: '2027-03' }, expect.objectContaining({ only: expect.not.arrayContaining(['added']) }));

    // Its month is on its way: a day pressed or a line begun by then keeps the member where they are.
    const cancel = vi.fn();
    act(() => (get.mock.lastCall![2] as { onCancelToken: (token: { cancel: () => void }) => void }).onCancelToken({ cancel }));
    fireEvent.click(dayButton('2027-01-05'));
    expect(cancel).toHaveBeenCalledTimes(1);
    fireEvent.change(line, { target: { value: '9:00 Bins' } });
    expect(cancel).toHaveBeenCalledTimes(2);
});

test('a slow answer does not take the member from the day they went on to', () => {
    open();
    const line = screen.getByRole('textbox');
    fireEvent.click(dayButton('2026-12-30'));
    fireEvent.change(line, { target: { value: '10:00 Dentist' } });
    fireEvent.submit(line);
    fireEvent.click(dayButton('2027-01-01'));
    fireEvent.change(line, { target: { value: '11:00 Haircut' } });
    act((post.mock.calls[0]![2] as { onSuccess: () => void }).onSuccess);

    expect(dayButton('2027-01-01').getAttribute('aria-pressed')).toBe('true');
});

test('an event is begun on the day that is open, where the site has events', () => {
    open();
    fireEvent.click(dayButton('2027-01-07'));
    expect(screen.getByRole('link', { name: /^Create an event/ }).getAttribute('href')).toBe('/groups/7/events/new?open_date=2027-01-07');
    cleanup();

    open({ enabledFeatures: { groupEvent: false } });
    expect(screen.queryByRole('link', { name: /^Create an event/ })).toBeNull();
    cleanup();

    // The form refuses a day gone by.
    open();
    fireEvent.click(dayButton('2026-12-25'));
    expect(screen.queryByRole('link', { name: /^Create an event/ })).toBeNull();
});

test('the name of the month opens every month from the first thing planned to the end of next year', () => {
    open();
    expect(screen.queryByRole('link', { name: 'December 2026' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /Jump to a month/ }));

    expect(screen.getByRole('link', { name: 'December 2027' }).getAttribute('href')).toBe('/groups/7/calendar?month=2027-12');
    expect(screen.queryByRole('link', { name: 'January 2024' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Show earlier years' }));
    expect(screen.getByRole('link', { name: 'January 2024' }).getAttribute('href')).toBe('/groups/7/calendar?month=2024-01');
    expect(screen.queryByText('2023')).toBeNull();
});
