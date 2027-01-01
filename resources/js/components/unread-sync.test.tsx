import { act, cleanup, render } from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { UnreadSync } from './unread-sync';
import { answer, visibility, wire } from '@/lib/test-fetch';
import { installReturnLanding, trackPageLanding } from '@/lib/page-landing';
import { UNREAD_REFRESH_EVENT } from '@/lib/unread-refresh';
import type { UnreadCounts } from '@/types';

const inertia = vi.hoisted(() => ({ page: { props: {} as Record<string, unknown> }, replace: vi.fn(), reload: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ usePage: () => inertia.page, router: { replace: inertia.replace, reload: inertia.reload } }));

const pushLib = vi.hoisted(() => ({
    setAppBadge: vi.fn(),
    clearAppBadge: vi.fn(),
    reconcileSubscription: vi.fn(() => Promise.resolve()),
    resumeRegistration: vi.fn(),
}));
vi.mock('@/lib/push', () => pushLib);

const INTERVAL_MS = 60_000;

const counts = (notifications: number): UnreadCounts => ({ friendRequests: 0, unreadMessages: 0, notifications, groupTalks: 0 });

function arrive({
    unread = counts(0),
    push = null,
    memberId = 1,
}: {
    unread?: UnreadCounts | null;
    push?: { vapidPublicKey: string; login: string } | null;
    memberId?: number | null;
} = {}) {
    inertia.page.props = { unread, push, auth: { user: memberId === null ? null : { id: memberId } } };
}

/** The props the i-th refresh leaves the page with. */
const written = (i: number) =>
    (inertia.replace.mock.calls[i]?.[0] as { props: (current: object) => Record<string, unknown> }).props(inertia.page.props);

const advance = (ms: number) =>
    act(() => {
        vi.advanceTimersByTime(ms);
    });

const ring = () =>
    act(() => {
        window.dispatchEvent(new CustomEvent(UNREAD_REFRESH_EVENT));
    });

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.clearAllMocks();
    Reflect.deleteProperty(document, 'visibilityState');
    Reflect.deleteProperty(navigator, 'serviceWorker');
});

test('the badge follows the shared count while signed in, and is left alone for a guest', () => {
    arrive({ unread: counts(5) });
    const { rerender } = render(<UnreadSync />);
    expect(pushLib.setAppBadge).toHaveBeenCalledWith(5);

    arrive({ unread: counts(0) });
    rerender(<UnreadSync />);
    expect(pushLib.clearAppBadge).toHaveBeenCalledTimes(1);

    cleanup();
    vi.clearAllMocks();
    arrive({ unread: null, memberId: null });
    render(<UnreadSync />);
    expect(pushLib.setAppBadge).not.toHaveBeenCalled();
    expect(pushLib.clearAppBadge).not.toHaveBeenCalled();
});

test('a push-configured page resumes registration and reconciles the subscription for the member', () => {
    arrive({ push: { vapidPublicKey: 'k', login: 'l' }, memberId: 42 });
    render(<UnreadSync />);
    expect(pushLib.resumeRegistration).toHaveBeenCalledTimes(1);
    expect(pushLib.reconcileSubscription).toHaveBeenCalledWith(42, 'l', 'k');

    cleanup();
    vi.clearAllMocks();
    arrive({ push: null });
    render(<UnreadSync />);
    expect(pushLib.resumeRegistration).not.toHaveBeenCalled();
    expect(pushLib.reconcileSubscription).not.toHaveBeenCalled();
});

test('every minute on a visible tab the counts are re-read into the shared props and the badge', async () => {
    vi.useFakeTimers();
    const net = wire();
    arrive({ unread: counts(1) });
    render(<UnreadSync />);

    await advance(INTERVAL_MS - 1);
    expect(net.fetch).not.toHaveBeenCalled();
    await advance(1);
    expect(net.url(0)).toBe('/unread-counts');
    expect(net.init(0)).toMatchObject({ credentials: 'same-origin', headers: { Accept: 'application/json' } });

    await net.settle(0, answer({ unread: counts(7), talkNavRooms: null }));
    expect(inertia.replace).toHaveBeenCalledTimes(1);
    expect(inertia.replace).toHaveBeenCalledWith(expect.objectContaining({ preserveScroll: true, preserveState: true }));
    expect(written(0)).toMatchObject({ unread: counts(7), talkNavRooms: null });
    expect(pushLib.setAppBadge).toHaveBeenLastCalledWith(7);

    await advance(INTERVAL_MS);
    expect(net.fetch).toHaveBeenCalledTimes(2);
});

test('a hidden tab is not refreshed; coming back to it is, and so is a page ringing the bell', async () => {
    vi.useFakeTimers();
    const net = wire();
    visibility('hidden');
    arrive();
    render(<UnreadSync />);

    await advance(INTERVAL_MS);
    ring();
    expect(net.fetch).not.toHaveBeenCalled();

    visibility('visible');
    act(() => {
        document.dispatchEvent(new Event('visibilitychange'));
    });
    expect(net.fetch).toHaveBeenCalledTimes(1);

    ring();
    expect(net.fetch).toHaveBeenCalledTimes(2);
    expect(net.init(0).signal?.aborted).toBe(true);
    expect(net.init(1).signal?.aborted).toBe(false);
});

test('a refused or dropped read changes nothing', async () => {
    const net = wire();
    arrive({ unread: counts(1) });
    render(<UnreadSync />);
    vi.clearAllMocks();

    ring();
    await net.settle(0, answer({ unread: counts(9), talkNavRooms: null }, 500));
    ring();
    await net.drop(1);

    expect(inertia.replace).not.toHaveBeenCalled();
    expect(pushLib.setAppBadge).not.toHaveBeenCalled();
});

test('counts answered while another page is landing are not written but read again once it has', async () => {
    vi.useFakeTimers();
    const net = wire();
    arrive({ unread: counts(1) });
    render(<UnreadSync />);
    vi.clearAllMocks();
    let land = () => {};
    void trackPageLanding(new Promise<void>((resolve) => (land = resolve)));

    ring();
    await net.settle(0, answer({ unread: counts(5), talkNavRooms: null }));
    expect(inertia.replace).not.toHaveBeenCalled();
    expect(net.fetch).toHaveBeenCalledTimes(1);

    land();
    await act(() => vi.advanceTimersByTimeAsync(10));
    expect(net.fetch).toHaveBeenCalledTimes(2);
    await net.settle(1, answer({ unread: counts(0), talkNavRooms: null }));
    expect(inertia.replace).toHaveBeenCalledTimes(1);
    expect(written(0)).toMatchObject({ unread: counts(0) });
});

test('the page is read again when Back came while the counts were being written', async () => {
    installReturnLanding({ on: () => () => {}, reload: () => {} });
    const net = wire();
    arrive();
    render(<UnreadSync />);
    const finish = (i: number) => (inertia.replace.mock.calls[i]?.[0] as { onFinish: () => void }).onFinish();

    ring();
    await net.settle(0, answer({ unread: counts(5), talkNavRooms: null }));
    finish(0);
    expect(inertia.reload).not.toHaveBeenCalled();

    ring();
    await net.settle(1, answer({ unread: counts(5), talkNavRooms: null }));
    window.dispatchEvent(new PopStateEvent('popstate', { state: { page: {} } }));
    finish(1);
    expect(inertia.reload).toHaveBeenCalledTimes(1);
    // The page returned to has its module asked for, which ends the wait for it.
    void trackPageLanding(Promise.resolve());
});

test('the worker asking for a refresh is read for even on a hidden tab and answered on its port; other messages are not', () => {
    const net = wire();
    const listeners: Record<string, (event: MessageEvent) => void> = {};
    const removeEventListener = vi.fn();
    Object.defineProperty(navigator, 'serviceWorker', {
        configurable: true,
        value: {
            addEventListener: (type: string, listener: (event: MessageEvent) => void) => {
                listeners[type] = listener;
            },
            removeEventListener,
        },
    });
    visibility('hidden');
    arrive();
    const { unmount } = render(<UnreadSync />);
    const port = { postMessage: vi.fn() };

    act(() => {
        listeners.message?.({ data: { type: 'open', url: '/x' }, ports: [port] } as unknown as MessageEvent);
    });
    expect(net.fetch).not.toHaveBeenCalled();
    expect(port.postMessage).not.toHaveBeenCalled();

    act(() => {
        listeners.message?.({ data: { type: 'refresh-unread' }, ports: [port] } as unknown as MessageEvent);
    });
    expect(net.fetch).toHaveBeenCalledTimes(1);
    expect(port.postMessage).toHaveBeenCalledWith({ type: 'ack' });

    unmount();
    expect(removeEventListener).toHaveBeenCalledWith('message', listeners.message);
});

test('unmounting stops the clock and lets the read out go', async () => {
    vi.useFakeTimers();
    const net = wire();
    arrive();
    const { unmount } = render(<UnreadSync />);

    ring();
    unmount();
    expect(net.init(0).signal?.aborted).toBe(true);

    await advance(INTERVAL_MS);
    ring();
    expect(net.fetch).toHaveBeenCalledTimes(1);
});
