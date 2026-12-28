import { cleanup, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { itemsOf } from '@/pages/group/calendar/days';
import { WeekTable } from '@/pages/group/calendar/week-table';
import { fakeT } from '@/lib/test-i18n';
import { renderWithProviders } from '@/lib/test-render';
import { EntryRow } from './entry-row';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));
vi.mock('@/pages/group/calendar/when', () => ({ useWhen: () => ({ day: (day: string) => day }) }));
vi.mock('@/lib/use-date-format', () => ({ useDateFormat: () => ({ weekday: (day: number) => String(day) }) }));
afterEach(cleanup);

test('a list of events marks those the viewer is in or waits for, and no others', () => {
    const row = (content: string, part: 'in' | 'waiting' | null) => <EntryRow href="/events/1" author={null} content={content} part={part} />;
    renderWithProviders(<><ul>{row('Hike', 'in')}</ul><ul>{row('Dinner', 'waiting')}</ul><ul>{row('Talk', null)}</ul></>);

    expect(screen.getAllByText('Taking part')).toHaveLength(1);
    expect(screen.getAllByText('Waiting list')).toHaveLength(1);
});

test('a day of the table says in words which of its events the viewer is in', () => {
    const event = (id: number, title: string, part: 'in' | 'waiting' | null) => ({ id, groupId: 1, title, start: '2027-01-04', time: null, place: null, part });
    const week = ['2027-01-03', '2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08', '2027-01-09'];
    renderWithProviders(<WeekTable weeks={[week]} month={null} label="January" items={itemsOf([], [event(1, 'Hike', 'in'), event(2, 'Dinner', 'waiting'), event(3, 'Talk', null)], () => 'blue')} selected={week[0]!} today={week[0]!} onSelect={vi.fn()} />);

    expect(screen.getByRole('button', { name: '2027-01-04, Hike (taking part), Dinner (waiting list), Talk' })).toBeTruthy();
});
