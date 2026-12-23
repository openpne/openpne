import { act, cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { ChatArrivals } from './chat-arrivals';
import { fakeT } from '@/lib/test-i18n';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const message = (id: number, body: string, more: object = {}) => ({
    id,
    createdAt: `2026-12-24T10:00:${String(id).padStart(2, '0')}+09:00`,
    cursor: `c${id}`,
    body,
    author: { name: 'Hana', isAi: false },
    isOwn: false,
    images: [],
    ...more,
});
const said = () => screen.getByRole('status').textContent;

beforeEach(() => {
    vi.useFakeTimers();
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

test('what others write is said once, and what was there or is the reader\'s own is not', () => {
    const first = message(5, 'Here before');
    const { rerender } = render(<ChatArrivals messages={[first]} atLatest generation={0} />);
    expect(said()).toBe('');

    const own = message(6, 'Mine', { isOwn: true });
    rerender(<ChatArrivals messages={[first, own]} atLatest generation={0} />);
    expect(said()).toBe('');

    const answers = [message(7, 'Hello'), message(8, '', { author: { name: 'Aide', isAi: true }, images: [{}] })];
    rerender(<ChatArrivals messages={[first, own, ...answers]} atLatest generation={0} />);
    expect(said()).toBe('Hana: Hello\nAide (AI): Image');

    act(() => vi.advanceTimersByTime(5_000));
    expect(said()).toBe('');
});

test('older pages, and a list that was replaced, are not arrivals', () => {
    const { rerender } = render(<ChatArrivals messages={[message(5, 'Newest')]} atLatest generation={0} />);

    rerender(<ChatArrivals messages={[message(4, 'Older'), message(5, 'Newest')]} atLatest generation={0} />);
    expect(said()).toBe('');

    rerender(<ChatArrivals messages={[message(1, 'Long ago')]} atLatest={false} generation={1} />);
    rerender(<ChatArrivals messages={[message(5, 'Newest'), message(9, 'Later')]} atLatest generation={2} />);
    expect(said()).toBe('');
});
