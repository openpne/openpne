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
    const { rerender } = render(<ChatArrivals messages={[first]} live generation={0} />);
    expect(said()).toBe('');

    const own = message(6, 'Mine', { isOwn: true });
    rerender(<ChatArrivals messages={[first, own]} live generation={0} />);
    expect(said()).toBe('');

    const answers = [message(7, 'Hello'), message(8, '', { author: { name: 'Aide', isAi: true }, images: [{}] })];
    rerender(<ChatArrivals messages={[first, own, ...answers]} live generation={0} />);
    expect(said()).toBe('Hana: Hello\nAide (AI): Image');

    act(() => void vi.advanceTimersByTime(5_000));
    expect(said()).toBe('');
});

test('older pages, and a list that was replaced, are not arrivals', () => {
    const { rerender } = render(<ChatArrivals messages={[message(5, 'Newest')]} live generation={0} />);

    rerender(<ChatArrivals messages={[message(4, 'Older'), message(5, 'Newest')]} live generation={0} />);
    expect(said()).toBe('');

    rerender(<ChatArrivals messages={[message(1, 'Long ago')]} live={false} generation={1} />);
    rerender(<ChatArrivals messages={[message(5, 'Newest'), message(9, 'Later')]} live generation={2} />);
    expect(said()).toBe('');
});

test('a message that lands above the reader\'s own is said, and many at once are counted', () => {
    const first = message(5, 'Here before');
    const own = message(8, 'Mine', { isOwn: true });
    const { rerender } = render(<ChatArrivals messages={[first, own]} live generation={0} />);

    rerender(<ChatArrivals messages={[first, message(7, 'Just before'), own]} live generation={0} />);
    expect(said()).toBe('Hana: Just before');

    const burst = [9, 10, 11, 12].map((id) => message(id, `m${id}`));
    rerender(<ChatArrivals messages={[first, message(7, 'Just before'), own, ...burst]} live generation={0} />);
    expect(said()).toBe('4 new messages');
});

test('what a restored page catches up on is not said', () => {
    const { rerender } = render(<ChatArrivals messages={[message(5, 'Held')]} live={false} generation={0} />);
    rerender(<ChatArrivals messages={[message(5, 'Held'), message(6, 'Read last time')]} live generation={0} />);
    expect(said()).toBe('');

    rerender(<ChatArrivals messages={[message(5, 'Held'), message(6, 'Read last time'), message(7, 'New')]} live generation={0} />);
    expect(said()).toBe('Hana: New');
});

test('a message sent from here is said to have gone out, also when the list is replaced with it', () => {
    const { rerender } = render(<ChatArrivals messages={[message(1, 'Long ago')]} live={false} generation={0} sent={0} />);
    rerender(<ChatArrivals messages={[message(5, 'Mine', { isOwn: true })]} live generation={1} sent={1} />);
    expect(said()).toBe('The message was sent successfully.');

    act(() => void vi.advanceTimersByTime(5_000));
    expect(said()).toBe('');
});
