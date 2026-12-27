import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { ChatSeparators } from './chat-separators';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { locale: 'en', timezone: 'Asia/Tokyo' } }),
}));

afterEach(cleanup);

const AT = '2020-03-04T01:00:00+09:00';

test('the day stands above the unread line, and what comes with the line stays under it', () => {
    render(
        <div role="list">
            <ChatSeparators above={['day', 'unread']} at={AT}>
                <p>digest</p>
            </ChatSeparators>
        </div>,
    );

    expect(screen.getAllByRole('separator').map((separator) => separator.getAttribute('aria-label'))).toEqual(['Wed, March 4, 2020', 'Unread from here']);
    expect(screen.getByText('digest').closest('[role=listitem]')).toBe(screen.getAllByRole('listitem')[1]);
});

test('a row with no unread line draws nothing that was to come with it', () => {
    render(
        <div role="list">
            <ChatSeparators above={['day']} at={AT}>
                <p>digest</p>
            </ChatSeparators>
        </div>,
    );

    expect(screen.queryByText('digest')).toBeNull();
});
