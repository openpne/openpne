import { act, cleanup, fireEvent, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import GroupCalendar from './index';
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
    Link: ({ href, children }: { href: string; children?: ReactNode }) => <a href={href}>{children}</a>,
}));

const entry = (id: number, rest: Partial<Entry>): Entry => ({ id, groupId: 7, title: 'Piano', start: '2026-12-30', end: '2026-12-30', time: null, endTime: null, place: null, note: null, author: null, editor: null, ...rest });

const open = (props: Record<string, unknown> = {}) => {
    page.props = {
        locale: 'en',
        timezone: 'Asia/Tokyo',
        group: { id: 7, name: 'Home' },
        groups: [{ id: 7, name: 'Home', canWrite: true }],
        window: { from: '2026-12-20', to: '2027-01-23', month: null, day: null, today: '2026-12-26' },
        entries: [entry(1, { time: '17:30' }), entry(2, { title: 'Trip', end: '2027-01-02' })],
        events: [{ id: 5, groupId: 7, title: 'Hike', start: '2026-12-30', time: '09:00', place: 'Station' }],
        cut: false,
        added: null,
        ...props,
    };
    renderWithProviders(<GroupCalendar />);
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
    fireEvent.click(screen.getByRole('button', { name: 'Add a place, a note or more days' }));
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
    fireEvent.click(screen.getByRole('button', { name: 'Add a place, a note or more days' }));
    const dialog = screen.getByRole('dialog');
    fireEvent.change(within(dialog).getByLabelText('Note (optional)'), { target: { value: 'Bring a mat.' } });
    fireEvent.keyDown(dialog, { key: 'Escape' });

    expect(screen.queryByRole('dialog')).not.toBeNull();
});
