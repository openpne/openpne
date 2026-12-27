import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { DayInWords } from './day-tile';

const format = vi.hoisted(() => ({ daysAgo: 0, zone: null as string | null }));

vi.mock('@/lib/use-date-format', () => ({
    useDateFormat: () => ({ civilDate: (value: string) => `the day ${value}`, civilDaysAgo: () => format.daysAgo, zoneName: () => format.zone }),
}));

afterEach(cleanup);

test.each([
    [0, true],
    [-90, true],
    [91, false],
    [-91, false],
])('a day %i days ago is written out only where the tile would leave its year open', (daysAgo, hidden) => {
    format.daysAgo = daysAgo;
    render(<DayInWords value="2027-01-03" />);

    expect(screen.getByText('the day 2027-01-03').classList.contains('sr-only')).toBe(hidden);
});

test('a start names the clock it is on for a reader whose device keeps another', () => {
    format.zone = 'JST';
    const { container } = render(<DayInWords value="2027-01-03" time="09:00" />);

    expect(container.textContent).toContain('09:00 (JST)');
});
