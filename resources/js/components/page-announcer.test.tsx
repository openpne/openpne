import { act, cleanup, render } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { PageAnnouncer } from './page-announcer';

let navigate: (event: object) => void;
vi.mock('@inertiajs/react', () => ({
    router: {
        on: (_: string, listener: (event: object) => void) => {
            navigate = listener;
            return () => {};
        },
    },
}));

beforeEach(() => {
    vi.useFakeTimers();
    window.history.replaceState(null, '', '/diary/list');
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

test('a page arrived at is named, without the unread count, and a page shown again is not', () => {
    const { container } = render(<PageAnnouncer />);
    const arrive = (path: string, title: string, flash?: { status: string }) => {
        window.history.replaceState(null, '', path);
        act(() => navigate({ detail: { page: { props: { flash, unread: { notifications: 3 } } } } }));
        document.title = title;
        act(() => void vi.advanceTimersByTime(100));
    };

    arrive('/diary/list', '(3) Diaries - SNS');
    expect(container.textContent).toBe('');

    arrive('/diary/4', '(3) A walk - SNS');
    expect(container.textContent).toBe('A walk - SNS');

    act(() => void vi.advanceTimersByTime(5_000));
    expect(container.textContent).toBe('');

    // A notice the page brings is spoken first.
    arrive('/diary/list', '(3) Diaries - SNS', { status: 'The diary was deleted.' });
    expect(container.textContent).toBe('');
    act(() => void vi.advanceTimersByTime(900));
    expect(container.textContent).toBe('Diaries - SNS');
});
