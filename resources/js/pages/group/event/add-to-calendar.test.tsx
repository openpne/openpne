import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { AddToCalendar } from './add-to-calendar';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

afterEach(cleanup);

test('the button opens the file and says that the calendar keeps a copy', () => {
    render(<AddToCalendar eventId={12} unsaved={false} />);

    const link = screen.getByRole('link', { name: 'Add to your own calendar app' });
    expect(link.getAttribute('href')).toBe('/events/12/calendar');
    expect(link.hasAttribute('download')).toBe(false);
    expect(document.getElementById(link.getAttribute('aria-describedby')!)?.textContent).toContain('If the event changes later, your calendar will not.');
});

test('with a half-written comment the file is saved, so that the page is not left', () => {
    render(<AddToCalendar eventId={12} unsaved />);

    expect(screen.getByRole('link', { name: 'Add to your own calendar app' }).hasAttribute('download')).toBe(true);
});
