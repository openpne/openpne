import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { NewPosts } from './new-posts';
import { fakeT } from '@/lib/test-i18n';
import { answer, visibility, wire } from '@/lib/test-fetch';

vi.mock('@/lib/i18n', () => ({ useT: () => fakeT }));

const router = vi.hoisted(() => ({ reload: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router }));

const POLL_MS = 60_000;

const tick = () =>
    act(() => {
        vi.advanceTimersByTime(POLL_MS);
    });

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    router.reload.mockReset();
    Reflect.deleteProperty(document, 'visibilityState');
});

test('nothing is asked before a minute has passed, and the count arrives as a line and a status', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl="/timeline/rows?after=c1" />);

    act(() => {
        vi.advanceTimersByTime(POLL_MS - 1);
    });
    expect(net.fetch).not.toHaveBeenCalled();

    await tick();
    expect(net.url(0)).toBe('/timeline/rows?after=c1');
    expect(net.init(0)).toMatchObject({ credentials: 'same-origin', headers: { Accept: 'application/json' } });
    expect(screen.queryByRole('button')).toBeNull();

    await net.settle(0, answer({ count: 3, more: false }));
    expect(screen.getByRole('button').textContent).toBe('3 new posts');
    expect(screen.getByRole('status').textContent).toBe('3 new posts');
});

test('one post is said in the singular, and the cap as "or more"', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl="/p" />);

    await tick();
    await net.settle(0, answer({ count: 1, more: false }));
    expect(screen.getByRole('button').textContent).toBe('1 new post');

    await tick();
    await net.settle(1, answer({ count: 100, more: true }));
    expect(screen.getByRole('button').textContent).toBe('100+ new posts');
});

test('a hidden tab asks nothing, and coming back to it asks at once', async () => {
    vi.useFakeTimers();
    const net = wire();
    visibility('hidden');
    render(<NewPosts pollUrl="/p" />);

    await tick();
    expect(net.fetch).not.toHaveBeenCalled();

    visibility('visible');
    act(() => {
        document.dispatchEvent(new Event('visibilitychange'));
    });
    expect(net.fetch).toHaveBeenCalledTimes(1);
});

test('a tick while the last answer is still out asks nothing more', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl="/p" />);

    await tick();
    await tick();
    expect(net.fetch).toHaveBeenCalledTimes(1);

    await net.drop(0);
    await tick();
    expect(net.fetch).toHaveBeenCalledTimes(2);
});

test('a cursor page polls nothing', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl={null} />);

    await tick();
    expect(net.fetch).not.toHaveBeenCalled();
});

test('pressing the line reloads the feed from its head, and a new head starts the count again', async () => {
    vi.useFakeTimers();
    const net = wire();
    const { rerender } = render(<NewPosts pollUrl="/p?after=c1" />);

    await tick();
    await net.settle(0, answer({ count: 2, more: false }));
    fireEvent.click(screen.getByRole('button'));
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['posts', 'streamGeneration', 'pollUrl'], reset: ['posts'] }));

    rerender(<NewPosts pollUrl="/p?after=c9" />);
    expect(screen.queryByRole('button')).toBeNull();
    await tick();
    expect(net.url(1)).toBe('/p?after=c9');
});

test('a refusal stops the asking, and a server error does not', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl="/p" />);

    await tick();
    await net.settle(0, answer(null, 500));
    await tick();
    expect(net.fetch).toHaveBeenCalledTimes(2);

    await net.settle(1, answer(null, 404));
    await tick();
    fireEvent(document, new Event('visibilitychange'));
    expect(net.fetch).toHaveBeenCalledTimes(2);
});

test('an answer that was redirected (signed out) is not read as a count and stops the asking', async () => {
    vi.useFakeTimers();
    const net = wire();
    render(<NewPosts pollUrl="/p" />);

    await tick();
    await net.settle(0, { ...answer({ count: 5, more: false }), redirected: true } as Response);
    expect(screen.queryByRole('button')).toBeNull();

    await tick();
    expect(net.fetch).toHaveBeenCalledTimes(1);
});
